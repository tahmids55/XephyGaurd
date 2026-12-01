<?php

declare(strict_types=1);

namespace App\Services;

use App\Lms\Services\PistonClient;
use App\Models\Pc;
use App\Models\Setting;
use App\Models\SignatureVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Health checks with plain-language explanations. The one source for the dashboard "System health"
 * page and `php artisan xephyguard:doctor`: both show these rows with the same fields. Host-level
 * checks (IP forwarding, nftables) are in ccc-deploy/bin/xephyguard-ccc doctor, which also calls this.
 */
class HealthChecks
{
    /** Cache key the scheduler refreshes every minute (routes/console.php `xg-heartbeat`). */
    public const HEARTBEAT_KEY = 'xg:scheduler_heartbeat';

    /** @var Collection<int, Pc>|null */
    private ?Collection $pcs = null;

    public function __construct(private ?string $osFamily = null) {}

    /**
     * Every check runs on its own: one that throws is reported as an error row and the rest still run.
     *
     * @return list<array{check: string, ok: bool, level: string, detail: string, fix: string}>
     */
    public function run(): array
    {
        $r = [];
        $add = function (string $check, string $fix, string $level, \Closure $probe) use (&$r): void {
            try {
                // probe returns [ok, detail] or [ok, detail, fix, level] to override the defaults
                $out = $probe();
                [$ok, $detail] = $out;
                $fix = $out[2] ?? $fix;
                $level = $out[3] ?? $level;
            } catch (\Throwable $e) {
                report($e);
                [$ok, $detail, $fix, $level] = [false, 'Check could not run: '.Str::limit($e->getMessage(), 200),
                    'See storage/logs/laravel.log', 'error'];
            }
            $r[] = ['check' => $check, 'ok' => $ok, 'level' => $ok ? 'ok' : $level, 'detail' => $detail, 'fix' => $ok ? '' : $fix];
        };

        $add('Database', $this->hint('mysql', 'Check the mysql container: docker compose ps mysql'), 'error', function () {
            DB::select('select 1');

            return [true, 'Connected to '.DB::connection()->getDriverName()];
        });

        $add('Lab certificate authority', 'Run: php artisan xephyguard:ca:init', 'error', function () {
            $ca = CertificateAuthority::fromConfig();
            if (! $ca->exists()) {
                return [false, 'No CA found in '.$ca->dir()];
            }
            $days = (int) floor(($ca->expiresAt()->getTimestamp() - now()->getTimestamp()) / 86400);

            return [$days > 60, "CA valid for $days more days (fingerprint ".substr($ca->fingerprint(), 0, 16).'…)',
                'Plan a CA rotation and re-install the CA on lab PCs', 'warning'];
        });

        if (DIRECTORY_SEPARATOR === '/') {   // Windows ACLs are checked by the installer adapter
            $add('CA key permissions', 'Run: chmod 600 <data folder>/ca/ca.key (only the CCC service user may read it)', 'error', function () {
                $ca = CertificateAuthority::fromConfig();
                if (! $ca->exists()) {
                    return [true, 'No CA yet'];
                }
                clearstatcache(true, $ca->keyPath());
                $mode = fileperms($ca->keyPath()) & 0777;

                return [($mode & 0077) === 0, sprintf('ca.key mode %04o', $mode),
                    'Run: chmod 600 '.$ca->keyPath().' (only the CCC service user may read it)'];
            });
        }

        // Docker: `xephyguard-ccc doctor` checks the proxy container's bundle. Native: the same data folder (DECISIONS #33).
        if (config('xephyguard.native')) {
            $add('Proxy interception CA', 'Run the setup again (sudo xephyguard-server setup); it gives the proxy its own CA', 'error', function () {
                $ca = CertificateAuthority::fromConfig();
                $mitm = dirname($ca->dir()).'/mitmproxy/mitmproxy-ca-cert.pem';
                if (! $ca->exists()) {
                    return [true, 'No CA yet'];
                }
                if ($ca->isLabRootCert($mitm)) {
                    return [false, 'The proxy holds the lab root CA key'];
                }
                $ok = $ca->interceptionCertPem() !== null && $ca->interceptionCertPem() === @file_get_contents($mitm);

                return [$ok, $ok ? 'Proxy signs with its own interception CA, not the lab root' : "Missing or not published: $mitm"];
            });
        }

        $add('Detection signatures', 'Open Signatures and press "Publish", or run php artisan xephyguard:signatures:publish', 'error', function () {
            $sig = SignatureVersion::active();

            return [(bool) $sig, $sig ? "Active version {$sig->version}" : 'No signature bundle published'];
        });

        $add('Network policy file', $this->hint('proxy', 'Run php artisan xephyguard:net:write and check the netpolicy container logs'), 'error', function () {
            $state = (string) config('xephyguard.net_state_path');
            $fresh = is_file($state);

            return [$fresh, $fresh ? 'Written '.date('Y-m-d H:i:s', (int) filemtime($state)) : "Missing: $state"];
        });

        $add('Proxy reachable', $this->hint('proxy', 'docker compose logs proxy'), 'warning', function () {
            $ok = $this->tcp(Setting::get('ccc_ip'), (int) config('xephyguard.proxy_port'));

            return [$ok, $ok ? 'Transparent proxy is listening' : 'Nothing listens on the proxy port'];
        });

        // The native install has no lab DNS resolver and no gateway firewall (proxy_only, DECISIONS #34).
        if (! config('xephyguard.native')) {
            $add('Lab DNS resolver', 'docker compose logs dns; make sure systemd-resolved does not hold port 53 (install.sh disables its stub listener)', 'warning', function () {
                $ok = $this->tcp(Setting::get('ccc_ip'), 53);

                return [$ok, $ok ? 'Resolver answers on port 53' : 'Resolver not reachable on port 53'];
            });

            $add('Gateway firewall sets', 'docker compose logs netpolicy; check the gateway ruleset with: nft list table inet xephyguard', 'error', function () {
                $h = $this->readJson($this->netHealthPath());
                if ($h === null) {
                    return [false, 'No health.json from netpolicy yet', 'docker compose logs netpolicy', 'warning'];
                }
                $at = is_string($h['nft_checked_at'] ?? null) ? ' (checked '.$h['nft_checked_at'].')' : '';
                if (($h['nft_ok'] ?? null) === false) {
                    $since = is_string($h['nft_failed_since'] ?? null) ? ' since '.$h['nft_failed_since'] : '';

                    return [false, "Loading the firewall sets fails{$since}: ".Str::limit((string) ($h['nft_error'] ?? 'no message'), 200)];
                }
                if (($h['nft_ok'] ?? null) === true) {
                    return [true, 'Firewall sets loaded'.$at];
                }

                return [true, 'Not used: '.Str::limit((string) ($h['nft_skipped'] ?? 'not loaded'), 100).$at];
            });
        }

        $add('Proxy event delivery', $this->hint('proxy', 'docker compose logs proxy; check the CCC answers on /api/internal/net-events'), 'warning', function () {
            $s = $this->readJson($this->proxyStatsPath());
            if ($s === null) {
                return [false, 'No proxy-stats.json from the proxy yet'];
            }
            $n = fn (string $k): int => is_int($s[$k] ?? null) ? $s[$k] : 0;
            $lost = $n('queue_full') + $n('spill_lost');
            $waiting = max(0, $n('spilled') - $n('replayed') - $n('purged'));
            $age = is_int($s['updated_at'] ?? null) ? now()->getTimestamp() - $s['updated_at'] : null;
            $detail = sprintf('%d queued, %d waiting for replay, %d replayed, %d refused, %d lost, %d repeats skipped',
                $n('queued'), $waiting, $n('replayed'), $n('rejected'), $lost,
                $n('deduped_allowed') + $n('deduped_observed') + $n('deduped_allowlist'));
            if ($n('capped_allowlist') > 0) {   // allowlist refusals over a PC's per-minute cap (F135 Step 9): counted only
                $detail .= sprintf(', %d allowlist refusals over the per-PC cap', $n('capped_allowlist'));
            }
            if ($n('quiet_allowlist') > 0) {   // allowlist refusals of known background hosts (F135 Step 10): counted only
                $detail .= sprintf(', %d background refusals not logged', $n('quiet_allowlist'));
            }
            if ($age === null || $age > 300) {
                return [false, 'Proxy counters not updated for '.($age === null ? 'an unknown time' : intdiv($age, 60).' minutes').": $detail"];
            }

            return [$lost === 0 && $n('rejected') === 0, $detail];   // counters since the proxy started
        });

        $add('Disk space', 'Free disk space or shorten raw-event retention in Settings', 'warning', function () {
            $gb = self::gb($this->disk()['free']);

            return [$gb > 5, "$gb GB free"];
        });

        $add('Analysis service', $this->hint('analysis', 'docker compose logs analysis'), 'warning', function () {
            $ok = app(AnalysisClient::class)->health();

            return [$ok, $ok ? 'Behavioral scoring service answers' : 'Behavioral scoring service does not answer'];
        });

        // Docker runs Piston; native Windows runs xephyguard-runner (DECISIONS #41). Native Linux .deb has no runner.
        $os = $this->osFamily ?? PHP_OS_FAMILY;
        if (! config('xephyguard.native') || $os === 'Windows') {
            $runnerFix = config('xephyguard.native')
                ? 'Check the xephyguard-runner service and its log in the data folder'
                : 'docker compose logs piston; install languages with sudo bash ccc-deploy/bin/xg-piston-packages.sh';
            $add('Code runner', $runnerFix, 'warning', function () {
                $runtimes = app(PistonClient::class)->runtimes();
                if ($runtimes === null) {
                    return [false, 'Code runner at '.config('xephyguard.piston_url').' does not answer'];
                }
                $have = $missing = [];
                foreach (PistonClient::REQUIRED_LANGUAGES as $key => [$lang, $label]) {
                    $versions = $runtimes[$lang] ?? [];
                    $want = (string) (config("xephyguard.piston_versions.{$key}") ?: '*');
                    $matched = $want === '*' ? ($versions[0] ?? null) : (in_array($want, $versions, true) ? $want : null);
                    if ($matched === null) {
                        $missing[] = $want === '*' ? $label : "$label ($want)";
                    } else {
                        $have[] = $matched !== '' ? "$label ($matched)" : $label;
                    }
                }
                if ($missing !== []) {
                    return [false, 'Missing languages: '.implode(', ', $missing).' (has: '.($have ? implode(', ', $have) : 'none').')'];
                }

                return [true, implode(', ', $have)];
            });
        }

        $add('Background jobs', $this->hint('queue', 'docker compose logs worker'), 'warning', function () {
            $backlog = DB::table('jobs')->count();

            return [$backlog < 100, "$backlog queued jobs"];
        });

        $add('Queue worker', $this->hint('queue', 'Start the queue worker service (Docker: docker compose logs worker)'), 'warning', function () {
            $oldest = DB::table('jobs')->min('available_at');
            $stuck = $oldest !== null && now()->getTimestamp() - (int) $oldest > 300;

            return [! $stuck, $stuck ? 'A job has waited more than 5 minutes: the worker is not running' : 'No job waiting more than 5 minutes'];
        });

        $add('Scheduler', $this->hint('scheduler', 'Start the scheduler service (Docker: docker compose logs scheduler)'), 'warning', function () {
            $beat = Cache::get(self::HEARTBEAT_KEY);
            $age = $beat === null ? null : now()->getTimestamp() - (int) $beat;

            return [$age !== null && $age < 180, $age === null ? 'No scheduler heartbeat recorded' : "Last heartbeat $age s ago"];
        });

        $add('Live updates (Reverb)', $this->hint('reverb', 'Start the reverb service (Docker: docker compose logs reverb)'), 'warning', function () {
            $host = (string) config('reverb.servers.reverb.host');
            $host = in_array($host, ['', '0.0.0.0', '::'], true) ? '127.0.0.1' : $host;
            $port = (int) config('reverb.servers.reverb.port');
            $ok = $this->tcp($host, $port);

            return [$ok, $ok ? "Listening on $host:$port" : "Nothing listens on $host:$port"];
        });

        if (Setting::get('network_mode', config('xephyguard.network_mode')) === 'proxy_only') {
            $add('Proxy auto-config (PAC)', 'Check nginx serves /proxy.pac on port 80 and the CCC IP in Settings', 'warning', function () {
                $ip = Setting::get('ccc_ip');
                $ok = is_string($ip) && $ip !== '' && str_contains($this->httpBody("http://$ip/proxy.pac"), 'FindProxyForURL');

                return [$ok, $ok ? "Served at http://$ip/proxy.pac" : "http://$ip/proxy.pac does not return a PAC file",
                    User::query()->where('role', 'admin')->exists() ? null
                        : 'Create the admin account first (https://127.0.0.1/setup on the CCC); until then every page redirects there'];
            });
        }

        $ca = CertificateAuthority::fromConfig();
        if ($ca->exists()) {   // without a CA the "Lab certificate authority" row already says so
            $add('Agent endpoint (mTLS)', 'Check nginx listens on the agent port with the server certificate issued by the lab CA', 'warning', function () use ($ca) {
                $ip = Setting::get('ccc_ip');
                $port = (int) config('xephyguard.agent_port');
                $err = $this->tls13Handshake(is_string($ip) ? $ip : null, $port, $ca->certPath());

                return [$err === null, $err === null ? "TLS 1.3 on $ip:$port, server certificate signed by the lab CA" : "$ip:$port: $err",
                    'Check nginx listens on :'.$port.' with the server certificate issued by the lab CA'];
            });
        }

        $add('Lab PCs reporting', 'Check those PCs are powered on and the agent service is running', 'warning', function () {
            $silent = Pc::query()->active()->where('last_seen_at', '<', now()->subMinutes(10))->count();

            return [$silent === 0, $silent ? "$silent PCs have not reported for 10+ minutes" : 'All enrolled PCs reporting'];
        });

        $add('Agent certificates', 'Re-enroll the affected PCs', 'warning', function () {
            $n = $this->activePcs()->filter(fn ($p) => $p->agent && $p->agent->cert_expires_at?->lt(now()->addDays(30)))->count();

            return [$n === 0, $n ? "$n agent certificates expire within 30 days" : 'All agent certificates valid'];
        });

        $add('Time sync', 'Enable NTP on the lab PCs (the CCC still corrects event times)', 'warning', function () {
            $n = $this->activePcs()->filter(fn ($p) => abs($p->agent?->clock_offset_ms ?? 0) > 60000)->count();

            return [$n === 0, $n ? "$n PCs have a clock more than 1 minute off" : 'PC clocks agree with the CCC'];
        });

        return $r;
    }

    /**
     * Active PCs with their agent, loaded once per instance (checks and the health page share it).
     *
     * @return Collection<int, Pc>
     */
    public function activePcs(): Collection
    {
        return $this->pcs ??= Pc::query()->active()->with('agent')->get();
    }

    /** @return array{free: float|null, total: float|null} bytes on the storage volume, null when unknown */
    public function disk(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());

        return ['free' => $free === false ? null : $free, 'total' => $total === false ? null : $total];
    }

    /** Bytes to GB (1024^3, like `df -BG` in xephyguard-ccc doctor), one decimal. */
    public static function gb(?float $bytes): float
    {
        return $bytes ? round($bytes / 1073741824, 1) : 0.0;
    }

    /** netpolicy's health.json (result of the last `nft -f`, proxy Step 23), next to state.json. */
    public function netHealthPath(): string
    {
        return (string) (config('xephyguard.net_health_path') ?: dirname((string) config('xephyguard.net_state_path')).'/health.json');
    }

    /** The proxy's proxy-stats.json (event shipper counters, proxy Step 26): counts only, no hosts or IPs. */
    public function proxyStatsPath(): string
    {
        return (string) config('xephyguard.proxy_stats_path');
    }

    /** The Docker fix text, or for a native install where that service logs. */
    private function hint(string $service, string $docker): string
    {
        if (! config('xephyguard.native')) {
            return $docker;
        }

        return ($this->osFamily ?? PHP_OS_FAMILY) === 'Windows' ? "Check the xephyguard-$service service and its log in the data folder"
            : "Check the service: sudo journalctl -u xephyguard-$service -n 50";
    }

    private function httpBody(string $url): string
    {
        try {
            $res = Http::timeout(3)->get($url);

            return $res->ok() ? $res->body() : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Server-auth handshake only (no client cert): TLS 1.3, chain to the lab CA, IP/name match. Null = ok. */
    private function tls13Handshake(?string $host, int $port, string $caFile): ?string
    {
        if (! $host) {
            return 'CCC IP is not set';
        }
        $ctx = stream_context_create(['ssl' => ['cafile' => $caFile, 'verify_peer' => true, 'verify_peer_name' => true,
            'peer_name' => $host, 'allow_self_signed' => false, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]]);
        $target = str_contains($host, ':') ? "[$host]" : $host;
        $s = @stream_socket_client("tls://$target:$port", $errno, $errstr, 3.0, STREAM_CLIENT_CONNECT, $ctx);
        if (! $s) {
            return $errstr !== '' ? $errstr : 'TLS handshake failed';
        }
        $proto = stream_get_meta_data($s)['crypto']['protocol'] ?? '';
        fclose($s);

        return $proto === 'TLSv1.3' ? null : "negotiated $proto, expected TLSv1.3";
    }

    /** @return array<string, mixed>|null the decoded JSON object, or null when missing, unreadable or not an object */
    private function readJson(string $path): ?array
    {
        if ($path === '' || ! is_file($path) || ($text = @file_get_contents($path)) === false) {
            return null;
        }
        $doc = json_decode($text, true);

        return is_array($doc) && ! array_is_list($doc) ? $doc : null;
    }

    private function tcp(mixed $host, int $port): bool
    {
        if (! is_string($host) || $host === '') {
            return false;
        }
        $s = @fsockopen($host, $port, $errno, $errstr, 1.0);
        if ($s) {
            fclose($s);

            return true;
        }

        return false;
    }
}
