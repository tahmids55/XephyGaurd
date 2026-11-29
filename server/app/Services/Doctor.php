<?php

namespace App\Services;

use App\Models\Pc;
use App\Models\Setting;
use App\Models\SignatureVersion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Health checks with plain-language explanations (dashboard "System health" and
 * `php artisan xephyguard:doctor`). Host-level checks (IP forwarding, nftables) are in
 * ccc-deploy/bin/xephyguard-ccc doctor, which also calls this.
 */
class Doctor
{
    /** Cache key the scheduler refreshes every minute (routes/console.php `xg-heartbeat`). */
    public const HEARTBEAT_KEY = 'xg:scheduler_heartbeat';

    /** @return list<array{check: string, ok: bool, level: string, detail: string, fix: string}> */
    public function run(): array
    {
        $r = [];
        $add = function (string $check, bool $ok, string $detail, string $fix = '', string $level = 'error') use (&$r) {
            $r[] = ['check' => $check, 'ok' => $ok, 'level' => $ok ? 'ok' : $level, 'detail' => $detail, 'fix' => $ok ? '' : $fix];
        };

        try {
            DB::select('select 1');
            $add('Database', true, 'Connected to '.DB::connection()->getDriverName());
        } catch (\Throwable $e) {
            $add('Database', false, 'Cannot reach the database: '.$e->getMessage(), $this->hint('mysql', 'Check the mysql container: docker compose ps mysql'));
        }

        $ca = CertificateAuthority::fromConfig();
        if (! $ca->exists()) {
            $add('Lab certificate authority', false, 'No CA found in '.$ca->dir(), 'Run: php artisan xephyguard:ca:init');
        } else {
            $days = (int) floor(($ca->expiresAt()->getTimestamp() - time()) / 86400);
            $add('Lab certificate authority', $days > 60, "CA valid for $days more days (fingerprint ".substr($ca->fingerprint(), 0, 16).'…)',
                'Plan a CA rotation and re-install the CA on lab PCs', 'warning');
            if (DIRECTORY_SEPARATOR === '/') {   // Windows ACLs are checked by the installer adapter
                clearstatcache(true, $ca->keyPath());
                $mode = fileperms($ca->keyPath()) & 0777;
                $add('CA key permissions', ($mode & 0077) === 0, sprintf('ca.key mode %04o', $mode),
                    'Run: chmod 600 '.$ca->keyPath().' (only the CCC service user may read it)');
            }
        }

        $sig = SignatureVersion::active();
        $add('Detection signatures', (bool) $sig, $sig ? "Active version {$sig->version}" : 'No signature bundle published',
            'Open Signatures and press "Publish", or run php artisan xephyguard:signatures:publish');

        $state = config('xephyguard.net_state_path');
        $fresh = is_file($state);
        $add('Network policy file', $fresh, $fresh ? 'Written '.date('Y-m-d H:i:s', filemtime($state)) : "Missing: $state",
            $this->hint('proxy', 'Run php artisan xephyguard:net:write and check the netpolicy container logs'));

        $proxyOk = $this->tcp(Setting::get('ccc_ip'), (int) config('xephyguard.proxy_port'));
        $add('Proxy reachable', $proxyOk, $proxyOk ? 'Transparent proxy is listening' : 'Nothing listens on the proxy port',
            $this->hint('proxy', 'docker compose logs proxy'), 'warning');

        // The native install has no lab DNS resolver (proxy_only, DECISIONS #33).
        if (! config('xephyguard.native')) {
            $dnsOk = $this->tcp(Setting::get('ccc_ip'), 53);
            $add('Lab DNS resolver', $dnsOk, $dnsOk ? 'Resolver answers on port 53' : 'Resolver not reachable on port 53',
                'docker compose logs dns; make sure systemd-resolved does not hold port 53 (install.sh disables its stub listener)', 'warning');
        }

        $free = @disk_free_space(storage_path());
        $gb = $free ? round($free / 1e9, 1) : 0;
        $add('Disk space', $gb > 5, "$gb GB free", 'Free disk space or shorten raw-event retention in Settings', 'warning');

        $add('Analysis service', app(AnalysisClient::class)->health(), 'Behavioral scoring service',
            $this->hint('analysis', 'docker compose logs analysis'), 'warning');

        $queueBacklog = DB::table('jobs')->count();
        $add('Background jobs', $queueBacklog < 100, "$queueBacklog queued jobs", $this->hint('queue', 'docker compose logs worker'), 'warning');

        $oldest = rescue(fn () => DB::table('jobs')->min('available_at'), null, false);
        $stuck = $oldest !== null && time() - (int) $oldest > 300;
        $add('Queue worker', ! $stuck, $stuck ? 'A job has waited more than 5 minutes: the worker is not running' : 'No job waiting more than 5 minutes',
            $this->hint('queue', 'Start the queue worker service (Docker: docker compose logs worker)'), 'warning');

        $beat = rescue(fn () => Cache::get(self::HEARTBEAT_KEY), null, false);
        $age = $beat === null ? null : time() - (int) $beat;
        $add('Scheduler', $age !== null && $age < 180, $age === null ? 'No scheduler heartbeat recorded' : "Last heartbeat $age s ago",
            $this->hint('scheduler', 'Start the scheduler service (Docker: docker compose logs scheduler)'), 'warning');

        $rHost = (string) config('reverb.servers.reverb.host');
        $rHost = in_array($rHost, ['', '0.0.0.0', '::'], true) ? '127.0.0.1' : $rHost;
        $rPort = (int) config('reverb.servers.reverb.port');
        $rOk = $this->tcp($rHost, $rPort);
        $add('Live updates (Reverb)', $rOk, $rOk ? "Listening on $rHost:$rPort" : "Nothing listens on $rHost:$rPort",
            $this->hint('reverb', 'Start the reverb service (Docker: docker compose logs reverb)'), 'warning');

        $ip = Setting::get('ccc_ip');
        if (Setting::get('network_mode', config('xephyguard.network_mode')) === 'proxy_only') {
            $pacOk = $ip && str_contains($this->httpBody("http://$ip/proxy.pac"), 'FindProxyForURL');
            $add('Proxy auto-config (PAC)', $pacOk, $pacOk ? "Served at http://$ip/proxy.pac" : "http://$ip/proxy.pac does not return a PAC file",
                User::query()->where('role', 'admin')->exists() ? 'Check nginx serves /proxy.pac on port 80 and the CCC IP in Settings'
                    : 'Create the admin account first (https://127.0.0.1/setup on the CCC); until then every page redirects there', 'warning');
        }

        if ($ca->exists()) {
            $port = (int) config('xephyguard.agent_port');
            $err = $this->tls13Handshake($ip, $port, $ca->certPath());
            $add('Agent endpoint (mTLS)', $err === null, $err === null ? "TLS 1.3 on $ip:$port, server certificate signed by the lab CA" : "$ip:$port: $err",
                'Check nginx listens on :'.$port.' with the server certificate issued by the lab CA', 'warning');
        }

        $silent = Pc::query()->active()->where('last_seen_at', '<', now()->subMinutes(10))->count();
        $add('Lab PCs reporting', $silent === 0, $silent ? "$silent PCs have not reported for 10+ minutes" : 'All enrolled PCs reporting',
            'Check those PCs are powered on and the agent service is running', 'warning');

        $outdated = Pc::query()->active()->with('agent')->get()->filter(fn ($p) => $p->agent && $p->agent->cert_expires_at?->lt(now()->addDays(30)))->count();
        $add('Agent certificates', $outdated === 0, $outdated ? "$outdated agent certificates expire within 30 days" : 'All agent certificates valid',
            'Re-enroll the affected PCs', 'warning');

        $clockSkew = Pc::query()->active()->with('agent')->get()->filter(fn ($p) => abs($p->agent?->clock_offset_ms ?? 0) > 60000)->count();
        $add('Time sync', $clockSkew === 0, $clockSkew ? "$clockSkew PCs have a clock more than 1 minute off" : 'PC clocks agree with the CCC',
            'Enable NTP on the lab PCs (the CCC still corrects event times)', 'warning');

        return $r;
    }

    /** The Docker fix text, or for a native install where that service logs. */
    private function hint(string $service, string $docker): string
    {
        if (! config('xephyguard.native')) {
            return $docker;
        }

        return PHP_OS_FAMILY === 'Windows' ? "Check the xephyguard-$service service and its log in the data folder"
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

    private function tcp(?string $host, int $port): bool
    {
        if (! $host) {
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
