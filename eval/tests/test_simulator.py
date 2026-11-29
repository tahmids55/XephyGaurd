import argparse
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "simulator"))
import fake_agents  # noqa: E402


class FakeServer:
    """EventIngestor's de-duplication: stores events with seq > last_seq, acks last_seq (DECISIONS #4)."""

    def __init__(self, last_seq: int = 0):
        self.last_seq = last_seq
        self.stored: list[int] = []

    def req(self, method, path, body=None, client=True):
        new = [e["seq"] for e in body["events"] if e["seq"] > self.last_seq]
        self.stored += new
        self.last_seq = max([self.last_seq, *new])
        return 200, {"ack_seq": self.last_seq}


def _pc(tmp_path, server):
    pc = fake_agents.VirtualPc(1, argparse.Namespace(), tmp_path)
    pc.req = server.req
    return pc


def _batch(pc, n=3):
    ev = [pc.event("key_stats", {}) for _ in range(n)]
    _st, r = pc.req("POST", "/events", {"events": ev})
    pc.record_ack([e["seq"] for e in ev], r.get("ack_seq"))


def test_seq_continues_across_runs_so_a_second_run_is_stored(tmp_path):
    srv = FakeServer()
    first = _pc(tmp_path, srv)
    for _ in range(4):
        _batch(first)
    assert (first.sent, first.stored, first.dropped) == (12, 12, 0)

    second = _pc(tmp_path, srv)   # same creds dir, new process: counter read from seq.json
    assert second.seq == 12
    for _ in range(2):
        _batch(second)
    assert (second.stored, second.dropped) == (6, 0)
    assert len(srv.stored) == 18


def test_a_lost_counter_is_reported_and_resynced(tmp_path):
    srv = FakeServer(last_seq=50)   # an earlier run with no saved counter (the old behaviour)
    pc = _pc(tmp_path, srv)
    _batch(pc)                      # seq 1..3: acknowledged but dropped
    assert (pc.stored, pc.dropped) == (0, 3)
    assert pc.seq == 50             # moved up to the server's last_seq
    _batch(pc)
    assert (pc.stored, pc.dropped) == (3, 3)
    assert srv.stored == [51, 52, 53]


def test_no_ack_counts_as_not_stored(tmp_path):
    pc = _pc(tmp_path, FakeServer())
    pc.record_ack([1, 2], None)
    assert (pc.sent, pc.stored, pc.dropped) == (2, 0, 2)


def test_loop_reads_back_every_batch(tmp_path, monkeypatch):
    srv = FakeServer()
    pc = _pc(tmp_path, srv)
    pc.pc_id = "1"
    monkeypatch.setattr(fake_agents.time, "sleep", lambda s: None)
    ticks = iter(range(10))
    monkeypatch.setattr(fake_agents.time, "time", lambda: 1_000_000 + next(ticks, 99) * 0.001)
    pc.loop(until=1_000_000 + 0.005)
    assert pc.sent > 0 and pc.sent == pc.stored == len(srv.stored) and pc.dropped == 0


# ---- pass/fail: error rate, drops, latency (plan Step 5, I-EVAL-3 part 1) --------------------------------------
def _res(requests=1000, errors=0, dropped=0, p95=200.0):
    total = requests + errors
    return {"requests": requests, "errors": errors, "error_rate": round(errors / total, 4) if total else None,
            "events_sent": 3000, "events_dropped": dropped, "p95_ms": p95 if requests else None}


def test_verdict_fails_on_more_than_one_percent_errors_even_when_fast():
    assert fake_agents.verdict(_res(errors=10)) == []                      # 10 / 1010 = 0.99 %
    why = fake_agents.verdict(_res(requests=500, errors=500, p95=50.0))    # the old code passed this
    assert len(why) == 1 and "500 of 1000 requests failed (50.0 % > 1 %)" in why[0]


def test_verdict_other_reasons():
    assert "acknowledged but not stored" in fake_agents.verdict(_res(dropped=4))[0]
    assert fake_agents.verdict(_res(p95=1000.0)) == ["p95 1000.0 ms >= 1000 ms"]
    assert "no successful request" in fake_agents.verdict(_res(requests=0, errors=7))
