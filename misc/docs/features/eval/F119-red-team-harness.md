# F119. Red-team harness

- **Component:** eval
- **Area:** 20. Evaluation tools
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **What:** runs scripted bypass attempts (`eval/scenarios/linux.yaml`, `windows.yaml`) against a PC
  and checks the CCC caught them.
- **Trigger:** `python eval/harness/redteam.py --scenarios … --api … --token …`.
  `run` writes `results.csv` after every scenario and runs the scenario's `cleanup` in `finally` (also on Ctrl-C
  or a crash; a failing cleanup is printed, not fatal). A CCC poll is tried 3 times; if it still fails the
  scenario is recorded as `error` with the reason and the run goes on; errors are not attempts, so they are left
  out of the bypass rate and counted under `errors` in the summary (eval Step 1, I-EVAL-4).
  Scenarios that change the PC (`destructive: true`: clock, `/etc/hosts`, agent service, tun device; Windows:
  stopping the agent) run only with `--allow-destructive`; their `save` command runs first and its value fills
  `@SAVED@` (plain tokens only) and `@ELAPSED_S@` in the cleanup; no saved value, no attack (eval Step 2, I-EVAL-5).
  Before any scenario a preflight asks the CCC about the PC: unknown, not enrolled, not in a Test session, an older
  server that does not report the mode, or no answer: `run` stops with exit 2 and says why, unless `--force`;
  either way `<out>/preflight.json` records what the CCC said (eval Step 3, I-EVAL-6).
  `record` with an unknown scenario id (a typo) or no `results.csv` exits 1 and changes nothing; `results.csv`
  always has the full header, so an empty run loads back empty (eval Step 7, I-EVAL-17).
  Allowlist red team (F135 Step 10, `eval/scenarios/allowlist.yaml`): a case's `modes.proxy_only` overrides
  `run` / `blocked_if` / `expect` / ... and is always applied (`--net-mode` removed, DECISIONS #42); the preflight
  records the mode the CCC reports in `preflight.json` and refuses a per-mode scenario file when it is not
  `proxy_only`, `@PROXY@` is filled from `--proxy HOST:PORT` (skipped without it), and a
  file with `session: allowlist` makes the preflight want a Test or Practice session in which the CCC reports the
  PC on an allowlist. `eval/harness/allowlist_tally.py` counts a live run's refusals (docs/plan/allowlist-redteam.md).
- **Status:** working (`eval/tests/test_harness.py`, 34 tests: scenario files, matching, tables, `record`, and `run`
  with a fake SSH and fake CCC answers, also over HTTP against a local fake CCC; the allowlist cases, the proxy_only variant
  and the allowlist preflight; `eval/tests/test_allowlist_tally.py`, 19 tests). Not run on a lab PC for allowlists.
- **Test:** 1. `python3 -m pytest -q eval/tests`.
