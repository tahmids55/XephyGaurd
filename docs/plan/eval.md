# Plan: eval/ (red-team harness, load simulator, metrics export, overhead and live checks)

Sources: [audit/eval.md](../audit/eval.md) (I-EVAL-1..20), [features/eval/](../features/eval/README.md) (F119-F122).
Plan rewritten 2026-11-17 after the eval audit. Nothing run while planning. `eval/` tests the other components, so no step here changes the behaviour of what it measures; the one exception is screen benchmarking, which lives in the screen plan (Step 20) and is only wired into `eval/` here.

Rules for every step: one component, < 300 changed lines, one kind of change, test in the same step, then
`python3 -m pytest -q eval/tests` and `ruff check eval --select E,F,W --ignore E501,E731`. **[APPROVAL]** = needs your decision. **[CROSS]** = matching step in another plan.
Do not run the simulator or the red-team harness against a real lab or the production database without asking: both change state on the target (see I-EVAL-5, I-EVAL-10).

## Phase 1: Critical/High security and bugs
- [x] Step 1: Harness writes results after every scenario and runs `cleanup` in `finally`; `ccc_results` errors are retried 3 times then recorded as "error", not fatal (fixes I-EVAL-4; touches F119)
  Done 2026-11-29. `redteam.py`: new `fetch_results` (3 tries, 1 s apart, on `OSError` (URLError, HTTPError,
  timeouts) or `ValueError` (bad JSON); returns the last error text) and `run_cleanup` (never raises; prints a
  non-zero exit or the exception). In `run` each scenario's attack, rescan and polling sit in `try`/`finally:
  run_cleanup`, so the cleanup also runs on Ctrl-C or an unexpected exception (which still ends the run);
  `results.csv` is rewritten after every scenario, skipped ones included. A poll that fails 3 times ends that
  scenario's wait: outcome `error` (new; `blocked` still wins if `blocked_if` matched), evidence "CCC results
  unavailable (<error>)". `summary` leaves `error` out of the per-layer counts and bypass rate, like `skipped`,
  and adds `errors`; the markdown note says how many were not counted. `record` choices unchanged. F119,
  FEATURES.md updated. 4 new tests in `test_harness.py` with a fake `ssh` and fake `ccc_results` (CCC down: 3
  tries per scenario, all `error`, every cleanup run, n = 0; two transient errors then evidence: `detected`; a
  KeyboardInterrupt during scenario 2: its cleanup ran and scenario 1 is on disk; a raising cleanup: the run
  finishes); all 4 fail on the old code. Checked: `pytest -q eval/tests` 14 passed, ruff (CI rules) clean
  (pytest 9 / ruff 0.17.6 in a scratch venv; the system Python has neither). Not run against a real PC or CCC.
- [x] Step 2: Destructive scenarios (`date -s`, `/etc/hosts`, stop agent, tun device) get `destructive: true`, need `--allow-destructive`, and restore from a value saved before the change (fixes I-EVAL-5; touches F119)
  Done 2026-11-29. Scenario keys `destructive: true` and `save:` (a PC command whose last output line is the old
  state). `redteam.py run --allow-destructive`; without it a destructive scenario is `skipped` ("destructive: needs
  --allow-destructive") and nothing runs on the PC. With it, `save_state` runs `save` first (30 s), writes the value
  to `<out>/saved/<id>.txt` and, on a non-zero exit, timeout or SSH error, skips the attack ("save failed");
  `expand_saved` fills `@SAVED@` (only `[A-Za-z0-9._:/+-]*`, else the cleanup is not run and the operator is told
  to restore by hand from the saved file) and `@ELAPSED_S@` in the cleanup, which still runs in `finally`.
  linux.yaml: `bypass.hosts_file` copies `/etc/hosts` to `/var/tmp/xg-redteam-hosts` first and copies it back
  (was: `sed` delete of every chatgpt.com line); `bypass.vpn_tun` deletes tun9 only if it was absent before;
  `tamper.stop_agent` starts the agent only if it was active; `tamper.clock` saves `date +%s` and falls back from
  `chronyc makestep` to `date -s "@$((saved + elapsed))"` (was `+2 hours`, wrong after a partial step).
  windows.yaml `tamper.stop_agent` had no cleanup at all: now destructive, saves `(Get-Service).Status` and
  starts the service if it was Running. EVALUATION.md (outcomes incl. `error`, the flag), F119, FEATURES.md
  updated. 6 new tests (every destructive scenario has save + cleanup and the five are marked; the clock cleanup
  arithmetic; unsafe saved values refused; no flag: nothing runs; save → attack → filled cleanup and the saved
  file; failed save: no attack; unsafe saved value: no cleanup, hand-restore message); all 6 fail on the old code.
  Checked: pytest 20 passed, ruff clean; every save and filled-in cleanup passes `bash -n` (Git Bash) and the
  clock expression gives `@1700000007`. The `/var/tmp` backup path is per-PC, not per-run (Step 14). Not run on a
  real PC.
- [x] Step 3: Preflight in `run`: PC must be in an active Test session and enrolled; otherwise refuse unless `--force` (fixes I-EVAL-6; touches F119) [CROSS: server `/api/internal/eval/results` returns mode and session; F106]
  Done 2026-11-29, server side included (the CROSS endpoint change is 8 lines, so not a separate server step).
  `EvalController::results` adds `enrolled` (`$pc->agent()` = an unrevoked agent), `effective_mode` and `session`
  (`id`, `title`, `mode`, `started_at`) from `PolicyService::effective`, the resolver the agent's policy uses, so
  a PC left out of the lab's session is reported as not in it. `redteam.py`: `preflight()` (one
  `fetch_results`, 3 tries) lists the problems (CCC unreachable; no active PC at the IP; no enrolled agent;
  `effective_mode` missing, i.e. a server older than this step; mode other than `test`); `run` writes
  `<out>/preflight.json` (problems, `forced`, what the CCC said) and returns 2 with the reasons on stderr unless
  `--force`. F106 (now tested), F119, EVALUATION.md, FEATURES.md updated. Tests: server `EvalResultsTest` (2:
  enrolled PC with no session, then a Test session, then stopped; unknown IP and a PC without agent);
  `test_harness.py` +7 (five refusal reasons, nothing run on the PC, reason in stderr and preflight.json; CCC
  down; Test session passes and `--force` overrides, recorded); the earlier `run` tests pass `force=True` and the
  CCC-down count is now 3 + 9 tries. 8 harness tests fail on the old redteam.py. Checked: pytest 27 passed, ruff
  clean; server suite 214 of 215 (the Windows mode-0640 test, as on HEAD), pint clean on touched files,
  Larastan 0.
- [x] Step 4: Simulator `seq` starts from a persisted counter, and a read-back check confirms the events were stored (fixes I-EVAL-2; touches F120)
  Done 2026-11-29. `fake_agents.VirtualPc`: `seq` starts from `<pc dir>/seq.json` (0 if missing or unreadable)
  and is saved (tmp + replace) after every acked batch. Read-back without a new server endpoint: the batch
  response's `ack_seq` is the agent's `last_seq` after the batch (`EventIngestor` stores only `seq > last_seq`),
  so `record_ack` counts an event stored when previous ack < seq <= this ack, the rest dropped; with no earlier
  ack in this run, a batch whose max seq is below the ack is all dropped. A server ahead of the counter moves
  `seq` up to `ack_seq`, so only the first batch of a run with a lost counter is lost. A 200 without an integer
  `ack_seq` counts as dropped. The result JSON gains `events_sent`, `events_stored`, `events_dropped`; any drop
  prints a FAIL line and exits 1 (before the p95 check). F120, EVALUATION.md, FEATURES.md updated. New
  `eval/tests/test_simulator.py` (4 tests, fake server with the same de-duplication: a second run with the same
  creds dir continues at 12 and stores everything; a server at last_seq 50 drops the first batch, the counter
  resyncs and the next batch is stored as 51-53; no ack; `loop()` with patched time reads back every batch);
  all 4 fail on the old simulator. Checked: pytest 31 passed, ruff clean. Not run against a CCC.
- [x] Step 5: Simulator fails the run on error rate > 1 % and reports error count in the JSON (fixes I-EVAL-3 part 1; touches F120)
  Done 2026-11-29. `fake_agents.py`: `error_rate` = failed / (successful + failed) requests in the JSON (the
  `errors` count was already there); new pure `verdict(res)` lists every reason to fail: error rate over
  `MAX_ERROR_RATE` = 1 %, dropped events (Step 4), no successful request, p95 >= 1000 ms. The JSON gains `failed`
  (the reasons) and `passed`; each reason is printed as `FAIL: ...` and the exit code is 1 if any. The target text
  names the error limit. F120, EVALUATION.md, FEATURES.md updated. 2 new tests in `test_simulator.py` (0.99 %
  passes, 50 % failed requests at p95 50 ms now fails with one reason; dropped events, p95 = 1000 ms, no
  successful request). Checked: pytest 33 passed, ruff clean. Not run against a CCC.

## Phase 2: Tooling
- [x] Step 6: Ruff baseline clean for `eval/` (fixes none; touches F119-F122)
  Done 2026-11-29 with ruff 0.17.6. With CI's rules (`--select E,F,W --ignore E501,E731`) `eval/` was already
  clean; the wider rule set of the local ruff configuration found 16. Fixed, no behaviour change: explicit
  `check=False` on the four `subprocess.run` calls that read the return code themselves (PLW1510; redteam ssh,
  rescan, screen_bench); `mac()` as an f-string (UP031; same output checked for 0, 1, 255, 256, 65535, 70000,
  16777215); `check_hostname = not insecure_hostname` (SIM211); `_st` in a test (RUF059); the test imports added
  in Steps 1-3 moved to the top of `test_harness.py` (4 RUF100). Kept on purpose: `iso_ms` still replaces `Z`
  (FURB162, now with `noqa` and the reason: Laravel writes `...Z`, which `fromisoformat` reads only since Python
  3.11, and Ubuntu 22.04 has 3.10); the 4 `noqa: E402` after the `sys.path` lines (metrics.py and three test
  files) are needed under CI's E rules, which the local set does not enable (RUF100 there). Tried and dropped: an
  `eval/tests/conftest.py` to set `sys.path` instead; in CI's single pytest session it shadowed
  `analysis/tests/conftest.py` (`from conftest import SCHEMA` failed). Checked: CI's exact
  `python -m pytest -q proxy/tests analysis/tests eval/tests` 391 passed, 2 skipped; CI ruff on proxy, analysis,
  eval clean; local rule set: only the 4 E402 `noqa`s.
- [x] Step 7: Fake CCC (`http.server` fixture) and tests for the harness `run` path, empty results, unknown `record` id, and the cleanup guarantee (fixes I-EVAL-17, I-EVAL-18 part 1; touches F119)
  Done 2026-11-29. `redteam.py`: `write()` always writes every `Result` field as the header (was `id` only for an
  empty list); `record` exits 1 with the known ids when the id is unknown, and with a hint when there is no
  `results.csv`, without rewriting the file (was: silently nothing). New tests in `test_harness.py`: a
  `ThreadingHTTPServer` fake CCC on 127.0.0.1 serving `/api/internal/eval/results` like EvalController (401
  without the bearer token); `run` over real HTTP gives detected / missed and sends `pc_ip`, `since_ms` and the
  token; a 500 from it gives `error` (HTTPError) and the cleanup ran; an empty run (`--only` matching nothing)
  loads back as `[]` and both tables render zeros; `record` with no results, a typo'd id (file unchanged) and the
  right id. The cleanup guarantee itself was covered in Step 1. On the old code only the `record` test fails
  (an empty CSV with an `id` header did load back as empty). F119, FEATURES.md updated. Checked: pytest 37
  passed, ruff (CI rules) clean.
- [ ] Step 8: Tests for `metrics.detection` and `metrics.overhead` with an in-memory SQLite fixture (fixes I-EVAL-18 part 2; touches F121)
- [ ] Step 9: Test for `google_ai_overview` markers using a saved fixture page (fixes I-EVAL-16 part 1; touches F122)
- [x] Step 10: Screen benchmark entry point: `eval/harness/screen_bench.py` calls `xephyguard-screen/bench/stream_bench` and stores JSON in `eval/results/` (fixes I-EVAL-1 part 1; touches F122, F43) [CROSS: screen Step 20]
- [x] Step 11: Screen red-team scenarios (spoofed agent header, wrong `stream_id`, viewer message injection, expired lease, view of an idle PC, plaintext :8082 probe) in `scenarios/linux.yaml` (fixes I-EVAL-1 part 2; touches F119, F43) [CROSS: screen Step 23]

## Phase 3: Config and secrets
- [ ] Step 12: `--token` and `--key` read from env (`XG_INTERNAL_TOKEN`, `XG_ENROLL_KEY`) or a 0600 file; removed from the command line and from `ps` (fixes I-EVAL-8 part 1, I-EVAL-11 part 1; touches F119, F120)
- [ ] Step 13: Simulator work dir via `mkdtemp` mode 0700 (fixes I-EVAL-11 part 2; touches F120)
- [ ] Step 14: Scenario temp files use `mktemp -d` per run and are removed in cleanup (fixes I-EVAL-19; touches F119)
- [ ] Step 15: Google markers move to `data/` (shared with the server settings fallback selectors) (fixes I-EVAL-16 part 2; touches F122) [CROSS: data/, server Step 26, proxy Step 14]

## Phase 4: Structure (moves only)
No move-only items in the audit.

## Phase 5: Duplication and dead code
No separate items; `redteam.py` duplicate "any" matching is removed in Step 19.

## Phase 6: Errors, logging, validation
- [ ] Step 16: `ssh -- host`, validate `--target`/`--pc-ip` format; replace the shell-split `--rescan-cmd` default with a CCC API call (fixes I-EVAL-8 part 2; touches F119) [CROSS: server rescan endpoint, F37]
- [ ] Step 17: Store exit status and a hash of stdout, not the last 200 characters; redaction option (fixes I-EVAL-9; touches F119)
- [ ] Step 18: `agent_overhead.sh`: clear errors for a missing agent, `bc`, bad `DUR`; also sample `xephyguard-helper` PID, with an optional streaming phase (fixes I-EVAL-15, I-EVAL-1 part 3; touches F122)

## Phase 7: Medium/Low bugs
- [ ] Step 19: Remove `expect: any`; every scenario names a rule or net event; `since` uses CCC time; report skew instead of clamping TTD to 0 (fixes I-EVAL-7; touches F119) [CROSS: server time endpoint]
- [ ] Step 20: `metrics.detection` reports sessions with no score separately and takes the latest score per key (fixes I-EVAL-12; touches F121)
- [ ] Step 21: `metrics.overhead` marks estimates as estimates, uses a time series or the overhead script output, drops the 1.6 factor (fixes I-EVAL-13; touches F121, F122)
- [ ] Step 22: Metrics read the pseudonymised research export only (fixes I-EVAL-14; touches F121) [CROSS: server Step 13, analysis Step 13; APPROVAL: ETHICS.md]
- [ ] Step 23: Simulator reuses one connection per PC, enrolls in parallel, supports the one-time-token approval flow, and has `--cleanup` that retires the fake PCs; simulated PCs tagged (fixes I-EVAL-10, I-EVAL-11 part 3; touches F120) [CROSS: server Steps 8-10 change approval; do this when they land]
- [ ] Step 24: Simulator measures end-to-end latency (event time to Reverb broadcast received) (fixes I-EVAL-3 part 2; touches F120, F121)
- [ ] Step 25: Windows scenarios expanded after the Windows checklist has been run on real hardware (fixes I-EVAL-20; touches F119) [APPROVAL: needs a Windows test PC]

## Phase 8: Measured performance
- [ ] Step 26: Machine-readable (JSON) output from `agent_overhead.sh` so agent plan Step 39 and screen plan Step 22 can compare runs (fixes none; touches F122) [CROSS: agent, screen]
- [ ] Step 27: Run F120-F122 once on the dev machine at `--n 2 --minutes 1` against a local CCC and update their "unclear" status in docs/FEATURES.md with the real result or error (fixes none; touches F120, F121, F122) [APPROVAL: FEATURES.md status; ask before starting the stack on the 8 GB machine]

## Phase 9: Dependency updates
No dependency item in the audit (`eval/` reuses `analysis` packages: pandas, scikit-learn, PyYAML; bounds are tracked in the analysis plan, I-ANALYSIS-25).
