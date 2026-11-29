import json
import os
import stat

import pytest

from xg_netpolicy import generate, launcher

PEM = "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----\n-----BEGIN CERTIFICATE-----\nfake\n"


@pytest.fixture
def data_dir(tmp_path, state_dict, monkeypatch):
    monkeypatch.delenv("XG_NET_STATE", raising=False)
    d = tmp_path / "data dir"
    (d / "net").mkdir(parents=True)
    (d / "mitmproxy").mkdir()
    (d / "mitmproxy" / "mitmproxy-ca.pem").write_text(PEM)
    (d / "net" / "state.json").write_text(json.dumps(state_dict))
    return d


def mode_of(path):
    return stat.S_IMODE(path.stat().st_mode)


def test_main_generates_policy_then_runs_regular_proxy(data_dir, monkeypatch):
    monkeypatch.setattr(generate.subprocess, "run", lambda *a, **k: pytest.fail(f"ran a command: {a}"))
    seen = []

    def fake_mitmdump(args):
        policy = data_dir / "net" / "proxy.json"
        assert policy.exists()
        if os.name != "nt":
            assert mode_of(policy) == 0o600  # holds events_token; only this service reads it
        seen.extend(args)

    assert launcher.main(["--data-dir", str(data_dir)], mitmdump=fake_mitmdump) == 0
    assert [seen[i + 1] for i, a in enumerate(seen) if a == "--mode"] == ["regular@0.0.0.0:8080"]
    assert not any("transparent" in a for a in seen)
    assert f"confdir={data_dir / 'mitmproxy'}" in seen
    assert f"xg_policy={data_dir / 'net' / 'proxy.json'}" in seen
    assert f"xg_events_fallback={data_dir / 'logs' / 'proxy-events.jsonl'}" in seen
    addon = seen[seen.index("-s") + 1]
    assert addon == str(launcher.ADDON) and launcher.ADDON.is_file()


def test_docker_sidecar_keeps_proxy_json_mode(state_file, tmp_path):
    assert generate.main(["--state", str(state_file), "--out", str(tmp_path / "net")]) == 0
    if os.name != "nt":
        assert mode_of(tmp_path / "net" / "proxy.json") == 0o644


@pytest.mark.parametrize("content", [None, "", "-----BEGIN CERTIFICATE-----\nfake\n",
                                     "-----BEGIN PRIVATE KEY-----\nfake\n"])
def test_refuses_to_start_without_lab_ca(data_dir, capsys, content):
    pem = data_dir / "mitmproxy" / "mitmproxy-ca.pem"
    pem.unlink()
    if content is not None:
        pem.write_text(content)
    assert launcher.main(["--data-dir", str(data_dir)],
                         mitmdump=lambda args: pytest.fail("proxy started")) == 1
    err = capsys.readouterr().err
    assert "lab CA" in err and "fake" not in err


def test_state_path_and_default_data_dir(tmp_path, monkeypatch):
    monkeypatch.delenv("XG_NET_STATE", raising=False)
    assert launcher.state_path(tmp_path) == tmp_path / "net" / "state.json"
    monkeypatch.setenv("XG_NET_STATE", str(tmp_path / "other" / "state.json"))
    assert launcher.state_path(tmp_path) == tmp_path / "other" / "state.json"
    monkeypatch.setattr(launcher.sys, "platform", "linux")
    assert launcher.default_data_dir().as_posix() == "/var/lib/xephyguard"
    monkeypatch.setattr(launcher.sys, "platform", "win32")
    monkeypatch.setenv("ProgramData", "D:/PD")
    assert launcher.default_data_dir().as_posix() == "D:/PD/XephyGuard"


def test_watcher_retries_after_errors_and_follows_changes(data_dir, state_dict, monkeypatch, caplog):
    state = data_dir / "net" / "state.json"
    policy = data_dir / "net" / "proxy.json"
    real = generate.generate
    attempts = []

    def flaky(*args, **kwargs):
        attempts.append(1)
        if len(attempts) <= 2:
            raise PermissionError("file in use")  # Windows: replace while the proxy reads it
        return real(*args, **kwargs)

    monkeypatch.setattr(generate, "generate", flaky)

    class Ticks:
        count = 0

        def wait(self, interval):
            self.count += 1
            if self.count == 4:
                assert json.loads(policy.read_text())["version"] == 5
                state.write_text(json.dumps({**state_dict, "version": 6}))
            return self.count > 5

    launcher.watch(state, None, Ticks())
    assert json.loads(policy.read_text())["version"] == 6
    assert len(attempts) == 4  # 2 failures, 1 success, 1 for the change; unchanged state is skipped
    assert len([r for r in caplog.records if "retrying" in r.getMessage()]) == 1
