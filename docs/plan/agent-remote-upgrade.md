# Remote Agent Upgrade Plan (BUG-08.1)

Goal: allow a lab administrator sitting at a lab's CCC server (dashboard or CLI) to upgrade all connected lab PCs in one step without needing AD/GPO, WinRM, or walking PC-to-PC—while preventing a compromised CCC web session from becoming arbitrary `SYSTEM` / `root` code execution.

## Architectural Decisions

1. **Signing trust boundary (offline release key, never on CCC):**
   - Releases are signed at build time (`scripts/release.sh`) using a dedicated **ECDSA P-256 release-signing key** stored offline (separate from the CCC's online lab CA key).
   - The corresponding public key PEM is compiled into the agent binary (and overridable only via root/SYSTEM-owned `agent.toml` for self-built university forks).
   - Because the private signing key never lives on the CCC server, even a compromised CCC dashboard/database cannot push a forged binary to lab PCs.
2. **Transport (mTLS `:8443` only):**
   - Agents download packages exclusively from `GET /api/agent/v1/releases/{file}` over their existing TLS 1.3 mutual-TLS connection on `:8443` (never arbitrary URLs, never plain HTTP).
3. **Exam safety & anti-downgrade:**
   - Agents refuse `upgrade` while `mode == "test"` (unless an explicit admin override is approved later) so an accidental click never interrupts an active graded exam.
   - Agents compare `version` strictly against `XG_VERSION` and reject equal or older versions (preventing downgrade attacks to vulnerable older releases).
   - `XephyGuard-Setup-<ver>.exe /S` already preserves `%ProgramData%\XephyGuard\agent.toml` and `agent.crt` and skips re-enrollment (Step 2 / BUG-08.2), so upgraded PCs reconnect automatically and report the new `agent_version` in their next heartbeat.
4. **Staggered rollout & observability:**
   - The CCC sends `upgrade` in small batches (default 10 PCs, configurable) or to a canary PC first, waits for `command_result` (`staged` / `failed`) and heartbeat `agent_version == target`, and halts further batches if failures exceed a threshold.

## Signed Release Manifest Format (`manifest.json` + `manifest.json.sig`)

Produced by `scripts/release.sh` (extending the existing `dist/<ver>/manifest.json`):
```json
{
  "version": "0.2.0",
  "built": "2026-12-02T00:00:00Z",
  "files": {
    "XephyGuard-Setup-0.2.0.exe": { "sha256": "<64-hex>", "size": 12345678, "platform": "windows", "arch": "x64" },
    "xephyguard-agent_0.2.0_amd64.deb": { "sha256": "<64-hex>", "size": 4567890, "platform": "linux", "arch": "amd64" }
  }
}
```
`manifest.json.sig`: base64-encoded ECDSA-SHA256 signature over the exact raw bytes of `manifest.json`, verified via existing `xg::crypto::verify_signature()`.

## Protocol Addition (`docs/PROTOCOL.md`)

- **Command (`CommandBus` → agent):**
  - `type`: `"upgrade"`
  - `args`:
    - `version`: semver string (`^[0-9]+\.[0-9]+\.[0-9]+$`)
    - `file`: filename allowlisted (`^XephyGuard-Setup-[0-9]+\.[0-9]+\.[0-9]+\.exe$` or `^xephyguard-agent_[0-9]+\.[0-9]+\.[0-9]+_[a-z0-9]+\.deb$`)
    - `sha256`: 64-char lowercase hex
    - `manifest`: raw `manifest.json` string (max 16 KB)
    - `manifest_sig`: base64 ECDSA-SHA256 signature over `manifest`
- **Agent response (`command_result`):**
  - `status`: `"ok"` (`detail.stage = "launching"`, `detail.version`) right before spawning the detached upgrader, or `"error"` with explicit `detail.reason` (`bad_signature`, `sha256_mismatch`, `downgrade_rejected`, `blocked_in_test_mode`, `download_failed`, `unsafe_staging_dir`, `launch_failed`).
- **Completion proof:** PC reconnects with `heartbeat.agent_version == version`.

---

## Implementation Steps (one component per commit)

- [x] 1. **Docs & protocol (`docs/`):** document `upgrade` command, `GET /api/agent/v1/releases/{file}`, and threat mitigations in `docs/PROTOCOL.md` *(note: `docs/THREAT_MODEL.md` and `docs/DECISIONS.md` had pre-existing dirty edits and were left untouched)*.
- [x] 2. **Release signing (`scripts/release.sh`):** include `size`/`platform`/`arch` in `manifest.json`, sign `manifest.json` with `--release-sign-key` (ECDSA P-256) producing `manifest.json.sig`, and publish both alongside installers.
- [x] 3. **Server endpoint & CommandBus (`server/`):**
  - Add `GET /api/agent/v1/releases/{file}` behind `middleware('agent')` in `server/routes/api.php` (strict filename regex, `storage/app/public/downloads`, streaming response).
  - Add `'upgrade'` to `CommandBus::TYPES` with strict validation rules (`admin` role only, never `instructor`).
  - Add `ReleaseService` to read/validate staged `manifest.json` + `manifest.json.sig` from downloads dir and `php artisan xephyguard:upgrade-agents [--release=] [--batch=10] [--delay=0] [--pc=] [--dry-run]`.
  - Add Laravel feature tests (`server/tests/Feature/AgentUpgradeTest.php`) and run Pint.
- [x] 4. **Agent verification & downloader (`agent/core/`):**
  - Add pinned release-signing public key + semver comparison + `verify_upgrade_manifest(manifest, sig, version, file, sha256)` in `agent/core/`.
  - Add streaming mTLS download helper in `HttpsClient` (capped size, e.g. 64 MB, streamed to disk while hashing SHA-256—never holding full installer in RAM).
  - Handle `cmd.type == "upgrade"` in `Agent::handle_command()` on a dedicated worker (never blocking core loop), rejecting `Mode::test`, downgrades, bad signatures, or hash mismatches, and emitting `command_result` before launch.
  - Unit tests in `agent/tests/test_upgrade.cpp` and `agent/tests/test_net.cpp`.
- [x] 5. **Platform upgrader adapters (`agent/platform/windows/` + `agent/platform/linux/`):**
  - **Windows:** verify `%ProgramData%\XephyGuard\updates` is not a reparse point with SYSTEM/Admins-only ACLs, write verified `.exe`, emit `command_result`, and spawn detached `XephyGuard-Setup-<ver>.exe /S` (`CREATE_BREAKAWAY_FROM_JOB | DETACHED_PROCESS`, zero user credentials needed because service runs as `LocalSystem`).
  - **Linux:** write verified `.deb` into `/var/lib/xephyguard/updates` (`0700` root), verify SHA-256, and launch detached `systemd-run --unit=xephyguard-upgrade dpkg -i <deb>` so stopping `xephyguard-agent.service` during `postinst` never kills the upgrade process.
  - Unit tests for staging validation and command construction.
- [x] 6. **CCC Dashboard UI (`server/`):** add admin-only **Upgrade PCs** action (canary single-PC + lab-wide staggered rollout) showing per-PC `agent_version` and live upgrade status.
  *(Lab → Agent upgrades at `/upgrades`: one batch per click; next batch refused while the last is in flight (< 30 min) or once failures exceed `XG_UPGRADE_MAX_FAILURES` (default 0) without an explicit override; failed/stalled PCs are retried via canary; status polled from `/upgrades.json` every 5 s.)*
- [ ] 7. **Real-Windows VM verification:** test upgrading a real enrolled Windows VM (`0.1.0` → `0.2.0`) triggered from the CCC server and verify zero credential loss, valid `manifest.sha256` regeneration, and automatic reconnect.
