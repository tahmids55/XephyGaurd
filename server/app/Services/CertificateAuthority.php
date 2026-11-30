<?php

namespace App\Services;

use RuntimeException;

/**
 * The CCC's internal CA. Created once by `php artisan xephyguard:ca:init` (called by install.sh).
 * The private key stays in ca_dir (0600) and is used to sign agent client certificates, the CCC
 * server certificate, the proxy's interception CA material and the signature bundles.
 */
class CertificateAuthority
{
    public function __construct(private readonly string $dir) {}

    public static function fromConfig(): self
    {
        return new self(config('xephyguard.ca_dir'));
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function certPath(): string
    {
        return $this->dir.'/ca.crt';
    }

    public function keyPath(): string
    {
        return $this->dir.'/ca.key';
    }

    public function exists(): bool
    {
        return is_file($this->certPath()) && is_file($this->keyPath());
    }

    public function certPem(): string
    {
        $pem = @file_get_contents($this->certPath());
        if ($pem === false) {
            throw new RuntimeException('CA certificate not found; run php artisan xephyguard:ca:init');
        }

        return $pem;
    }

    public function fingerprint(): string
    {
        return openssl_x509_fingerprint($this->certPem(), 'sha256');
    }

    /**
     * The proxy's own interception CA (ccc-deploy install.sh writes it; not signed by the lab CA, whose
     * pathlen:0 forbids intermediates). Only its certificate is here; the key stays with mitmproxy (I-CCC-3).
     */
    public function interceptionCertPath(): string
    {
        return $this->dir.'/interception-ca.crt';
    }

    /** The interception CA certificate, or null while there is none (or the file is not a CA certificate). */
    public function interceptionCertPem(): ?string
    {
        $pem = @file_get_contents($this->interceptionCertPath());
        if ($pem === false || ! str_contains($pem, 'BEGIN CERTIFICATE')) {
            return null;
        }
        $info = @openssl_x509_parse($pem);
        if (! is_array($info) || stripos((string) ($info['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') === false) {
            return null;
        }

        return $pem;
    }

    /** SHA-256 of the interception CA (same format as fingerprint()), or null while there is none. */
    public function interceptionFingerprint(): ?string
    {
        $pem = $this->interceptionCertPem();

        return $pem === null ? null : openssl_x509_fingerprint($pem, 'sha256');
    }

    /**
     * Native install (DECISIONS #33, #34): the PHP twin of ccc-deploy/bin/xg-interception-ca.sh. Gives mitmproxy its
     * own self-signed CA (P-256, pathlen:0, the $excluded `IP:a.b.c.d` / `DNS:name` as excluded name constraints), so
     * the lab root key never enters the proxy. Writes $mitmDir/mitmproxy-ca.pem (key + cert, 0600),
     * mitmproxy-ca-cert.pem and interception-ca.crt here (0644). Keeps a valid one ("unchanged"); replaces one that is
     * the lab root, not a CA, unreadable, within 30 days of expiry or excluding other names ("created").
     *
     * @param  list<string>  $excluded
     */
    public function ensureInterceptionCa(string $mitmDir, array $excluded): string
    {
        $want = [];
        foreach ($excluded as $n) {
            [$t, $v] = explode(':', $n, 2) + [1 => ''];
            $want[] = match (true) {
                $t === 'IP' && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => "IP:$v/255.255.255.255",
                $t === 'DNS' && preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D', $v) === 1 => "DNS:$v",
                default => throw new RuntimeException("expected IP:a.b.c.d or DNS:name, got: $n"),
            };
        }
        $want = array_values(array_unique($want));
        sort($want);
        $bundle = "$mitmDir/mitmproxy-ca.pem";
        $state = 'unchanged';
        if (! $this->interceptionBundleValid($bundle, $want)) {
            $conf = $this->opensslConfig();
            $nc = $want === [] ? '' : 'nameConstraints = critical,'.implode(',', array_map(fn ($w) => "excluded;$w", $want));
            file_put_contents($conf, "\n[ ica ]\nbasicConstraints = critical,CA:TRUE,pathlen:0\n"
                ."keyUsage = critical,keyCertSign,cRLSign\nsubjectKeyIdentifier = hash\n$nc\n", FILE_APPEND);
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $conf]);
            $csr = openssl_csr_new(['commonName' => 'XephyGuard Interception CA', 'organizationName' => 'XephyGuard'], $key,
                ['digest_alg' => 'sha256', 'config' => $conf]);
            $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 3650,
                ['digest_alg' => 'sha256', 'config' => $conf, 'x509_extensions' => 'ica'], random_int(1, PHP_INT_MAX));
            if ($cert === false) {
                @unlink($conf);
                throw new RuntimeException('interception CA creation failed: '.openssl_error_string());
            }
            openssl_x509_export($cert, $certPem);
            openssl_pkey_export($key, $keyPem, null, ['config' => $conf]);
            @unlink($conf);
            $this->writeSecret("$bundle.tmp", $keyPem.$certPem);
            rename("$bundle.tmp", $bundle);
            // Files mitmproxy may have made next to an old bundle; the .p12 would hold the old (lab root) key.
            foreach (['mitmproxy-ca.p12', 'mitmproxy-ca-cert.p12', 'mitmproxy-ca-cert.cer'] as $f) {
                @unlink("$mitmDir/$f");
            }
            $state = 'created';
        }
        chmod($bundle, 0600);
        openssl_x509_export((string) file_get_contents($bundle), $pem);
        foreach (["$mitmDir/mitmproxy-ca-cert.pem", $this->interceptionCertPath()] as $out) {
            file_put_contents($out, $pem);
            chmod($out, 0644);
        }

        return $state;
    }

    /** True when $pemFile holds a certificate whose public key is the lab root's (the old native and Docker setup). */
    public function isLabRootCert(string $pemFile): bool
    {
        // openssl_x509_read takes the first CERTIFICATE block, also after a private key (the mitmproxy bundle).
        $pub = fn (string $pem) => ($c = @openssl_x509_read($pem)) && ($k = openssl_pkey_get_public($c))
            ? openssl_pkey_get_details($k)['key'] : null;
        $mine = $pub((string) @file_get_contents($pemFile));

        return $mine !== null && $mine === $pub($this->certPem());
    }

    /** @param  list<string>  $want  sorted excluded names, `IP:a.b.c.d/255.255.255.255` or `DNS:name` */
    private function interceptionBundleValid(string $bundle, array $want): bool
    {
        $pem = @file_get_contents($bundle);
        $key = $pem === false ? false : @openssl_pkey_get_private($pem);
        $info = $key === false ? false : @openssl_x509_parse($pem);
        if (! is_array($info) || ! openssl_x509_check_private_key($pem, $key) || $this->isLabRootCert($bundle)) {
            return false;
        }
        preg_match_all('/^\s*((?:IP|DNS):\S+)/m', (string) ($info['extensions']['nameConstraints'] ?? ''), $m);
        $have = array_values(array_unique($m[1]));
        sort($have);

        return stripos((string) ($info['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') !== false
            && $info['validTo_time_t'] > time() + 30 * 86400 && $have === $want;
    }

    public function expiresAt(): ?\DateTimeImmutable
    {
        $info = openssl_x509_parse($this->certPem());

        return $info ? (new \DateTimeImmutable)->setTimestamp($info['validTo_time_t']) : null;
    }

    /** Creates the CA (EC P-256, 10 years). Refuses to overwrite an existing CA unless $force. */
    public function create(string $commonName, bool $force = false, int $days = 3650): void
    {
        if ($this->exists() && ! $force) {
            throw new RuntimeException('CA already exists');
        }
        @mkdir($this->dir, 0700, true);
        $conf = $this->opensslConfig();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $conf]);
        $dn = ['commonName' => $commonName, 'organizationName' => 'XephyGuard'];
        $csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $conf]);
        $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256', 'config' => $conf,
            'x509_extensions' => 'v3_ca'], random_int(1, PHP_INT_MAX));
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $conf]);
        $this->writeSecret($this->keyPath(), $keyPem);
        file_put_contents($this->certPath(), $certPem);
        @unlink($conf);
    }

    /**
     * Signs an agent CSR as a client certificate (extendedKeyUsage=clientAuth).
     *
     * @return array{pem: string, serial: string, fingerprint: string, expires_at: \DateTimeImmutable}
     */
    public function signClientCsr(string $csrPem, int $days): array
    {
        $pub = @openssl_csr_get_public_key($csrPem);
        if ($pub === false) {
            throw new RuntimeException('invalid CSR');
        }
        $details = openssl_pkey_get_details($pub);
        $okType = ($details['type'] === OPENSSL_KEYTYPE_EC) || ($details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048);
        if (! $okType) {
            throw new RuntimeException('CSR key must be EC or RSA >= 2048');
        }

        return $this->sign($csrPem, $days, 'agent_ext');
    }

    /** Issues the CCC's own TLS server certificate (SAN = IPs + DNS names). */
    public function issueServerCert(array $ips, array $dnsNames, string $certOut, string $keyOut, int $days = 825): void
    {
        $alt = [];
        foreach (array_values($ips) as $i => $ip) {
            $alt[] = 'IP.'.($i + 1).' = '.$ip;
        }
        foreach (array_values($dnsNames) as $i => $d) {
            $alt[] = 'DNS.'.($i + 1).' = '.$d;
        }
        $conf = $this->opensslConfig(implode("\n", $alt));
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $conf]);
        $csr = openssl_csr_new(['commonName' => $dnsNames[0] ?? $ips[0], 'organizationName' => 'XephyGuard CCC'], $key,
            ['digest_alg' => 'sha256', 'config' => $conf]);
        openssl_csr_export($csr, $csrPem);
        $signed = $this->sign($csrPem, $days, 'server_ext', $conf);
        openssl_pkey_export($key, $keyPem, null, ['config' => $conf]);
        $this->writeSecret($keyOut, $keyPem);
        file_put_contents($certOut, $signed['pem'].$this->certPem());   // chain
        @unlink($conf);
    }

    /** Detached signature (base64) used for signature bundles and other agent-verified data. */
    public function signData(string $data): string
    {
        $key = openssl_pkey_get_private(file_get_contents($this->keyPath()));
        if (! openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('signing failed');
        }

        return base64_encode($sig);
    }

    public function verifyData(string $data, string $sigB64): bool
    {
        return openssl_verify($data, base64_decode($sigB64), openssl_pkey_get_public($this->certPem()), OPENSSL_ALGO_SHA256) === 1;
    }

    /** @return array{pem: string, serial: string, fingerprint: string, expires_at: \DateTimeImmutable} */
    private function sign(string $csrPem, int $days, string $ext, ?string $conf = null): array
    {
        $own = $conf === null;
        $conf ??= $this->opensslConfig();
        $serial = random_int(1, PHP_INT_MAX);
        $cert = openssl_csr_sign($csrPem, $this->certPem(), file_get_contents($this->keyPath()), $days,
            ['digest_alg' => 'sha256', 'config' => $conf, 'x509_extensions' => $ext], $serial);
        if ($own) {
            @unlink($conf);
        }
        if ($cert === false) {
            throw new RuntimeException('certificate signing failed: '.openssl_error_string());
        }
        openssl_x509_export($cert, $pem);
        $info = openssl_x509_parse($pem);

        return [
            'pem' => $pem,
            'serial' => (string) $serial,
            'fingerprint' => openssl_x509_fingerprint($pem, 'sha256'),
            'expires_at' => (new \DateTimeImmutable)->setTimestamp($info['validTo_time_t']),
        ];
    }

    public function opensslConfig(string $altNames = 'DNS.1 = localhost'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xgssl');
        file_put_contents($path, <<<CONF
        [ req ]
        default_bits = 2048
        distinguished_name = req_dn
        [ req_dn ]
        [ v3_ca ]
        basicConstraints = critical,CA:true,pathlen:0
        keyUsage = critical,keyCertSign,cRLSign,digitalSignature
        subjectKeyIdentifier = hash
        [ agent_ext ]
        basicConstraints = critical,CA:false
        keyUsage = critical,digitalSignature,keyAgreement
        extendedKeyUsage = clientAuth
        subjectKeyIdentifier = hash
        authorityKeyIdentifier = keyid
        [ server_ext ]
        basicConstraints = critical,CA:false
        keyUsage = critical,digitalSignature,keyAgreement,keyEncipherment
        extendedKeyUsage = serverAuth
        subjectKeyIdentifier = hash
        authorityKeyIdentifier = keyid
        subjectAltName = @alt
        [ alt ]
        $altNames
        CONF);

        return $path;
    }

    private function writeSecret(string $path, string $content): void
    {
        $old = umask(0077);
        file_put_contents($path, $content);
        chmod($path, 0600);
        umask($old);
    }
}
