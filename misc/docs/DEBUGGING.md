# Debugging the agent ↔ CCC link

Open **Lab → Diagnostics** in the dashboard (`/debug`, admin only), or **Agent diagnostics** in the Windows
Server Control Panel. JSON of the same page: `/debug.json` (for bug reports). Nothing new is collected: the page
reads heartbeat state, agent records and the command table the CCC already keeps.

## How a round trip works
```
Agent ──HTTPS mTLS :8443──▶ nginx ──▶ Laravel /api/agent/v1 ──▶ MySQL      (events + heartbeat, every 5 s)
Agent ◀──WSS :8443/app/──── nginx ◀── Reverb ◀── CommandBus                (commands: kill, message, screen…)
Agent ──command_result event (HTTPS)──▶ CCC marks the command ok/failed     (the ack)
```
Heartbeats and commands use **different paths**. A PC can look online while no command reaches it.

## The page
1. **Server chain** – the health checks grouped by hop. A red hop breaks every PC; fix it first.
2. **Per-PC link** – one verdict per PC; *Where* is the first hop that fails. **Ping** sends a harmless
   `ping` command (audited as `pc.debug.ping`). Its status turns `ok` within seconds when the command path works.
3. **Command log** – the last 100 commands. `stuck` = still `sent` after 30 s (never acknowledged).
   Staff message text is never shown, only its length.

## Verdicts and fixes
| Where | Meaning | Fix |
|---|---|---|
| Enrollment | no agent record, or certificate revoked | enroll the PC again (Add a PC) |
| mTLS :8443 | client certificate expired | enroll again |
| Agent → :8443 | no heartbeat (never, or longer than the timeout) | PC on? agent service running? CCC IP in the agent config? port 8443 open? agent log `uplink:` |
| Reverb WebSocket | heartbeats arrive, agent reports `realtime: false` | Reverb service running? nginx `/app/` on 8443 sets the Origin marker? agent log `realtime:` |
| Reverb → agent | commands stay `sent` | press Ping; same checks as above; agent log `realtime: channel auth failed` |
| Agent (command) | delivered but failed on the PC | read the *Agent result* column (e.g. `no_helper`) |
| Session helper | nobody signed in, or helper stopped | screen view and messages need a signed-in user |
| Clock | PC clock off by > 2 min | enable NTP (times are still corrected) |

## Logs
| Where | Linux | Windows | Look for |
|---|---|---|---|
| Agent | `/var/log/xephyguard/agent.log` | `C:\ProgramData\XephyGuard\logs\agent.log` | `uplink:`, `realtime:`, `policy:` |
| CCC app | `<data>/storage/logs/laravel.log` | `<data>\storage\logs\laravel.log` | errors on `/api/agent/v1/*` |
| CCC services | `journalctl -u 'xephyguard-*'` | `<data>\logs\<service>.*.log` (Control Panel → Logs) | nginx TLS / 4xx on `/app/`, reverb |

Agent log lines that pin the hop: `uplink: CCC rejected our credentials (401/403)` → re-enroll;
`realtime: no socket id from server` → Reverb refused the socket (Origin / `/app/` proxy);
`realtime: channel auth failed` → `/api/agent/v1/broadcasting/auth` refused the channel.

CLI check of the server chain: `xephyguard-ccc doctor` (Docker) or `xephyguard-server doctor` (native).
