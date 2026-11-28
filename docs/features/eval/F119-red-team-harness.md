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
- **Status:** working (`eval/tests/test_harness.py`, 16 tests: scenario files, matching, tables, and `run` with a
  fake SSH and fake CCC answers).
- **Test:** 1. `python3 -m pytest -q eval/tests`.
