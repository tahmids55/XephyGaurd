# F120. Load simulator (fake agents)

- **Component:** eval
- **Area:** 20. Evaluation tools
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **Trigger:** `python eval/simulator/fake_agents.py --ccc … --n 50 --minutes 5 --key … --ca …`.
  Each virtual PC keeps its event counter in `<workdir>/pcNNN/seq.json` next to `creds.json`, so a second run
  with the same enrolled PCs continues the sequence the server de-duplicates on; every batch ack is read back
  (`ack_seq`), the JSON reports `events_sent`, `events_stored`, `events_dropped`, and any dropped event fails
  the run (exit 1). A server that is ahead (lost counter) moves the counter up to it (eval Step 4, I-EVAL-2).
- **Status:** unclear (counter and read-back covered by `eval/tests/test_simulator.py` with a fake server;
  never run against a CCC). Heavy: do not run large `--n` on the 8 GB machine.
- **Test:** 1. `--n 2 --minutes 1` against a local CCC.
