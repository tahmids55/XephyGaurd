# F106. Internal eval results endpoint

- **Component:** server
- **Area:** 17. Admin: health, settings, audit
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **What:** red-team harness results for the evaluation page.
- **Trigger:** `GET /api/internal/eval/results` (internal token; the analysis token is refused, S-54).
- **Code:** `S/Http/Controllers/Internal/EvalController.php`.
  Besides `pc`, `alerts`, `net_events` and `server_time_ms` it returns `enrolled` (the PC has an unrevoked
  agent), `effective_mode` (the mode the agent is given now, from `PolicyService::effective`) and `session`
  (`id`, `title`, `mode`, `started_at`, or null), which the harness preflight checks (eval Step 3, I-EVAL-6).
  Allowlist Step 10 (F135): also `allowlist` (the template slugs of the PC's effective profile while it is on an
  allowlist in a session, else null) and `network_mode` (always `proxy_only`, DECISIONS #42); an optional `category` filters `net_events` and raises
  the limit from 500 to 20000 (the live-run tally reads a session's `allowlist` refusals).
- **Status:** working (`EvalResultsTest`, and `SessionNetworkTest::test_proxy_net_events_need_internal_token`).
- **Test:** 1. `curl -H "Authorization: Bearer $XG_INTERNAL_TOKEN" localhost:8000/api/internal/eval/results`.
