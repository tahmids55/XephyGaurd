<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Command;
use App\Models\Pc;
use App\Models\User;
use RuntimeException;

/**
 * Reads and validates staged signed agent releases (manifest.json + manifest.json.sig) in the
 * downloads directory, matches installers to each PC's OS, and dispatches `upgrade` commands.
 */
class ReleaseService
{
    public const VERSION_REGEX = '/^[0-9]+\.[0-9]+\.[0-9]+$/';

    public const FILE_REGEX = '/^(XephyGuard-Setup-[0-9]+\.[0-9]+\.[0-9]+\.exe|xephyguard-agent_[0-9]+\.[0-9]+\.[0-9]+_[a-z0-9]+\.deb)$/';

    public const MAX_MANIFEST_BYTES = 16384;

    public const MAX_SIG_BYTES = 512;

    /** A sent/launching upgrade older than this no longer blocks the next batch (shown as `stalled`). */
    public const IN_FLIGHT_MINUTES = 30;

    public function __construct(
        private readonly CommandBus $commands,
        private readonly PolicyService $policies,
    ) {}

    public function downloadsDir(): string
    {
        return rtrim((string) config('xephyguard.downloads_dir', storage_path('app/public/downloads')), '/\\');
    }

    /**
     * Resolves an allow-listed release installer inside downloadsDir(), guarding against symlinks
     * or path traversal outside that directory.
     */
    public function resolveReleaseFile(string $file): ?string
    {
        if (! preg_match(self::FILE_REGEX, $file)) {
            return null;
        }
        $dir = realpath($this->downloadsDir());
        if ($dir === false || ! is_dir($dir)) {
            return null;
        }
        $candidate = $dir.DIRECTORY_SEPARATOR.$file;
        if (! is_file($candidate)) {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }
        $prefix = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! str_starts_with($real, $prefix)) {
            return null;
        }

        return $real;
    }

    /**
     * Loads and validates staged `manifest.json` + `manifest.json.sig` from downloadsDir().
     *
     * @return array{
     *     version: string,
     *     built: ?string,
     *     manifest: string,
     *     manifest_sig: string,
     *     files: array<string, array{sha256: string, size: ?int, platform: string, arch: string, present: bool, hash_valid: bool}>
     * }
     */
    public function loadStagedManifest(): array
    {
        $dir = $this->downloadsDir();
        $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';
        $sigPath = $dir.DIRECTORY_SEPARATOR.'manifest.json.sig';

        if (! is_file($manifestPath)) {
            throw new RuntimeException("Staged release manifest not found at {$manifestPath}. Copy release artifacts (including manifest.json and manifest.json.sig) to the downloads directory.");
        }
        if (! is_file($sigPath)) {
            throw new RuntimeException("Signed release signature not found at {$sigPath}. Sign the release offline with scripts/release.sh --release-sign-key.");
        }

        $manifestRaw = file_get_contents($manifestPath);
        if ($manifestRaw === false || $manifestRaw === '') {
            throw new RuntimeException("Unable to read {$manifestPath}.");
        }
        if (strlen($manifestRaw) > self::MAX_MANIFEST_BYTES) {
            throw new RuntimeException('manifest.json exceeds the '.self::MAX_MANIFEST_BYTES.'-byte protocol limit.');
        }

        $sigRaw = file_get_contents($sigPath);
        if ($sigRaw === false) {
            throw new RuntimeException("Unable to read {$sigPath}.");
        }
        $sig = trim($sigRaw);
        if ($sig === '' || strlen($sig) > self::MAX_SIG_BYTES || base64_decode($sig, true) === false) {
            throw new RuntimeException('manifest.json.sig is empty or not valid base64.');
        }

        $decoded = json_decode($manifestRaw, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('manifest.json is not valid JSON.');
        }

        $version = $decoded['version'] ?? null;
        if (! is_string($version) || ! preg_match(self::VERSION_REGEX, $version)) {
            throw new RuntimeException('manifest.json has a missing or invalid semver "version" field.');
        }

        $rawFiles = $decoded['files'] ?? null;
        if (! is_array($rawFiles) || $rawFiles === []) {
            throw new RuntimeException('manifest.json has no entries in "files".');
        }

        $files = [];
        foreach ($rawFiles as $name => $meta) {
            if (! is_string($name) || ! preg_match(self::FILE_REGEX, $name) || ! is_array($meta)) {
                continue;
            }
            $sha = $meta['sha256'] ?? null;
            if (! is_string($sha) || ! preg_match('/^[0-9a-f]{64}$/', $sha)) {
                throw new RuntimeException("manifest.json has an invalid sha256 for {$name}.");
            }
            $platform = is_string($meta['platform'] ?? null)
                ? strtolower($meta['platform'])
                : (str_ends_with($name, '.exe') ? 'windows' : 'linux');
            $arch = is_string($meta['arch'] ?? null)
                ? strtolower($meta['arch'])
                : (str_ends_with($name, '.exe') ? 'x64' : 'amd64');
            $size = is_int($meta['size'] ?? null) ? $meta['size'] : null;

            $resolved = $this->resolveReleaseFile($name);
            $present = $resolved !== null;
            $hashValid = $present && hash_equals($sha, (string) hash_file('sha256', $resolved));

            $files[$name] = [
                'sha256' => $sha,
                'size' => $size,
                'platform' => $platform,
                'arch' => $arch,
                'present' => $present,
                'hash_valid' => $hashValid,
            ];
        }

        if ($files === []) {
            throw new RuntimeException('manifest.json contains no allow-listed installer files (.exe or .deb).');
        }

        return [
            'version' => $version,
            'built' => is_string($decoded['built'] ?? null) ? $decoded['built'] : null,
            'manifest' => $manifestRaw,
            'manifest_sig' => $sig,
            'files' => $files,
        ];
    }

    /**
     * Non-throwing inspection helper for UI/diagnostics.
     *
     * @return array{ready: bool, error: ?string, release: ?array}
     */
    public function inspectStagedRelease(): array
    {
        try {
            $release = $this->loadStagedManifest();
            $hasValidFile = collect($release['files'])->contains(fn (array $f) => $f['present'] && $f['hash_valid']);

            return [
                'ready' => $hasValidFile,
                'error' => $hasValidFile ? null : 'No installer file listed in manifest.json is present with a matching SHA-256.',
                'release' => $release,
            ];
        } catch (RuntimeException $e) {
            return ['ready' => false, 'error' => $e->getMessage(), 'release' => null];
        }
    }

    /** Strict X.Y.Z integer semver comparison (< 0, 0, > 0). */
    public static function compareSemver(string $a, string $b): int
    {
        if (! preg_match(self::VERSION_REGEX, $a) || ! preg_match(self::VERSION_REGEX, $b)) {
            throw new RuntimeException("Invalid semver string: '{$a}' vs '{$b}'.");
        }
        $pa = array_map('intval', explode('.', $a));
        $pb = array_map('intval', explode('.', $b));

        return $pa <=> $pb;
    }

    public static function platformForOs(?string $os): ?string
    {
        if ($os === null || trim($os) === '') {
            return null;
        }
        $lower = strtolower($os);
        if (str_contains($lower, 'win')) {
            return 'windows';
        }
        if (str_contains($lower, 'linux') || str_contains($lower, 'ubuntu') || str_contains($lower, 'debian')) {
            return 'linux';
        }

        return null;
    }

    /**
     * Selects the verified staged installer matching a PC's operating system.
     *
     * @param  array{version: string, manifest: string, manifest_sig: string, files: array<string, array{sha256: string, size: ?int, platform: string, arch: string, present: bool, hash_valid: bool}>}  $release
     * @return ?array{file: string, sha256: string, size: ?int, platform: string, arch: string}
     */
    public function selectFileForPc(Pc $pc, array $release): ?array
    {
        $platform = self::platformForOs($pc->os);
        if ($platform === null) {
            return null;
        }

        foreach ($release['files'] as $file => $meta) {
            if ($meta['platform'] === $platform && $meta['present'] && $meta['hash_valid']) {
                return [
                    'file' => $file,
                    'sha256' => $meta['sha256'],
                    'size' => $meta['size'],
                    'platform' => $meta['platform'],
                    'arch' => $meta['arch'],
                ];
            }
        }

        return null;
    }

    /**
     * Evaluates candidate PCs against the staged release without dispatching commands.
     *
     * @param  iterable<Pc>  $pcs
     * @param  ?array  $release  optional pre-loaded manifest
     * @return array{
     *     version: string,
     *     release: array,
     *     eligible: list<array{pc: Pc, file: string, args: array<string, string>, current_version: ?string}>,
     *     skipped: list<array{pc: Pc, reason: string, current_version: ?string}>
     * }
     */
    public function plan(iterable $pcs, ?string $expectedVersion = null, ?array $release = null): array
    {
        $release ??= $this->loadStagedManifest();
        if ($expectedVersion !== null && $expectedVersion !== '' && $release['version'] !== $expectedVersion) {
            throw new RuntimeException("Staged manifest version is {$release['version']}, expected {$expectedVersion}.");
        }

        $pcList = collect($pcs)->values();
        $effective = $pcList->isEmpty() ? [] : $this->policies->effectiveMany($pcList);

        $eligible = [];
        $skipped = [];
        $target = $release['version'];

        foreach ($pcList as $pc) {
            $currentVer = $pc->agent?->version;
            if ($pc->retired_at !== null) {
                $skipped[] = ['pc' => $pc, 'reason' => 'retired', 'current_version' => $currentVer];

                continue;
            }
            if (! $pc->online()) {
                $skipped[] = ['pc' => $pc, 'reason' => 'offline', 'current_version' => $currentVer];

                continue;
            }
            $effectiveMode = $effective[$pc->id]['profile']->mode ?? null;
            if ($pc->mode === 'test' || $effectiveMode === 'test') {
                $skipped[] = ['pc' => $pc, 'reason' => 'test_mode', 'current_version' => $currentVer];

                continue;
            }
            if (is_string($currentVer) && preg_match(self::VERSION_REGEX, $currentVer) && self::compareSemver($currentVer, $target) >= 0) {
                $skipped[] = ['pc' => $pc, 'reason' => 'up_to_date', 'current_version' => $currentVer];

                continue;
            }
            $pkg = $this->selectFileForPc($pc, $release);
            if ($pkg === null) {
                $skipped[] = ['pc' => $pc, 'reason' => 'no_matching_package', 'current_version' => $currentVer];

                continue;
            }

            $eligible[] = [
                'pc' => $pc,
                'file' => $pkg['file'],
                'current_version' => $currentVer,
                'args' => [
                    'version' => $target,
                    'file' => $pkg['file'],
                    'sha256' => $pkg['sha256'],
                    'manifest' => $release['manifest'],
                    'manifest_sig' => $release['manifest_sig'],
                ],
            ];
        }

        return [
            'version' => $target,
            'release' => $release,
            'eligible' => $eligible,
            'skipped' => $skipped,
        ];
    }

    /**
     * Per-PC rollout state for a target version, from the PC's latest `upgrade` command for that version and the
     * agent_version its heartbeat reports (docs/plan/agent-remote-upgrade.md Step 6).
     *
     * States: `done` (agent reports >= target), `failed` (agent refused, detail.reason kept), `sent` (no
     * command_result yet), `launching` (agent staged and launched the installer, waiting for the reconnect),
     * `stalled` (sent/launching for longer than IN_FLIGHT_MINUTES), `none` (no upgrade command for this version).
     *
     * @param  iterable<Pc>  $pcs
     * @return array<int, array{state: string, reason: ?string, command_id: ?int, at: ?string}>
     */
    public function rolloutStatus(iterable $pcs, string $version): array
    {
        $pcList = collect($pcs)->values();
        $latest = Command::query()
            ->whereIn('pc_id', $pcList->pluck('id'))
            ->where('type', 'upgrade')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Command $c) => ($c->args['version'] ?? null) === $version)
            ->unique('pc_id')
            ->keyBy('pc_id');

        $cutoff = now()->subMinutes(self::IN_FLIGHT_MINUTES);
        $out = [];
        foreach ($pcList as $pc) {
            $current = $pc->agent?->version;
            $cmd = $latest->get($pc->id);
            $row = ['state' => 'none', 'reason' => null, 'command_id' => $cmd?->id, 'at' => $cmd?->created_at?->toIso8601String()];

            if (is_string($current) && preg_match(self::VERSION_REGEX, $current) && self::compareSemver($current, $version) >= 0) {
                $row['state'] = 'done';
            } elseif ($cmd !== null) {
                $result = is_array($cmd->result) ? $cmd->result : [];
                $row['state'] = match ($cmd->status) {
                    'failed', 'ignored' => 'failed',
                    'ok' => 'launching',
                    default => 'sent',
                };
                if ($row['state'] === 'failed') {
                    $reason = $result['reason'] ?? $cmd->status;
                    $row['reason'] = is_string($reason) ? mb_substr($reason, 0, 64) : $cmd->status;
                } elseif ($cmd->created_at !== null && $cmd->created_at->lt($cutoff)) {
                    $row['state'] = 'stalled';
                }
            }
            $out[$pc->id] = $row;
        }

        return $out;
    }

    /**
     * Dispatches `upgrade` commands to eligible PCs and writes a single audit log entry.
     *
     * @param  iterable<Pc>  $pcs
     * @return array{
     *     version: string,
     *     sent: list<array{pc_id: int, pc_name: string, command_id: int, file: string, from_version: ?string}>,
     *     skipped: list<array{pc_id: int, pc_name: string, reason: string, current_version: ?string}>
     * }
     */
    public function dispatch(iterable $pcs, ?User $by = null, ?string $expectedVersion = null, int $batchSize = 10, int $delaySeconds = 0): array
    {
        if ($by !== null && $by->role !== 'admin') {
            abort(403, 'only admins may dispatch agent upgrades');
        }

        $plan = $this->plan($pcs, $expectedVersion);
        $sent = [];
        $chunks = $batchSize > 0 ? array_chunk($plan['eligible'], $batchSize) : [$plan['eligible']];

        foreach ($chunks as $idx => $chunk) {
            foreach ($chunk as $item) {
                $cmd = $this->commands->send($item['pc'], 'upgrade', $item['args'], $by);
                $sent[] = [
                    'pc_id' => $item['pc']->id,
                    'pc_name' => $item['pc']->name,
                    'command_id' => $cmd->id,
                    'file' => $item['file'],
                    'from_version' => $item['current_version'],
                ];
            }
            if ($delaySeconds > 0 && $idx < count($chunks) - 1) {
                sleep($delaySeconds);
            }
        }

        $skipped = array_map(fn (array $s) => [
            'pc_id' => $s['pc']->id,
            'pc_name' => $s['pc']->name,
            'reason' => $s['reason'],
            'current_version' => $s['current_version'],
        ], $plan['skipped']);

        if ($sent !== []) {
            Audit::log('agent.upgrade_dispatch', null, [
                'version' => $plan['version'],
                'sent_count' => count($sent),
                'skipped_count' => count($skipped),
                'pc_ids' => array_column($sent, 'pc_id'),
                'by' => $by?->email ?? 'cli',
            ]);
        }

        return [
            'version' => $plan['version'],
            'sent' => $sent,
            'skipped' => $skipped,
        ];
    }
}
