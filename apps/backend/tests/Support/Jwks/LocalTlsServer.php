<?php

declare(strict_types=1);

namespace Tests\Support\Jwks;

use RuntimeException;

/**
 * A real HTTPS server on 127.0.0.1 (tls-server.php in a child PHP process) with
 * certificates generated in-test: a private CA, a leaf for {@see self::HOST} signed by it,
 * a leaf for another name signed by it, and a self-signed leaf for {@see self::HOST}.
 * Nothing is fetched from the network; key material lives in a temp directory that is
 * deleted by {@see self::cleanup()}.
 */
final class LocalTlsServer
{
    /** Never resolvable through DNS (.test is reserved), so only a pinned connection works. */
    public const HOST = 'jwks.apishield.test';

    public const OTHER_HOST = 'other.apishield.test';

    private static ?string $dir = null;

    /** @var resource */
    private $process;

    private function __construct(
        public readonly int $port,
        private readonly string $logFile,
        mixed $process,
    ) {
        /** @var resource $process */
        $this->process = $process;
    }

    /**
     * @param  'trusted'|'self-signed'|'wrong-name'  $certificate
     */
    public static function start(string $mode, string $certificate = 'trusted'): self
    {
        $dir = self::materials();
        $id = bin2hex(random_bytes(6));
        $ready = "{$dir}/{$id}.port";
        $log = "{$dir}/{$id}.log";
        touch($log);

        $process = proc_open(
            [PHP_BINARY, __DIR__.'/tls-server.php', $mode, "{$dir}/{$certificate}.pem", $ready, $log],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$dir}/{$id}.err", 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the local TLS server.');
        }

        $deadline = microtime(true) + 10;

        while (! is_file($ready)) {
            if (microtime(true) > $deadline || ! proc_get_status($process)['running']) {
                proc_terminate($process, 9);
                throw new RuntimeException('The local TLS server did not start: '.@file_get_contents("{$dir}/{$id}.err"));
            }

            usleep(10_000);
        }

        return new self((int) file_get_contents($ready), $log, $process);
    }

    public static function caFile(): string
    {
        return self::materials().'/ca.pem';
    }

    /**
     * @return list<array{host: string|null, path: string|null}> requests the server has read
     */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->logFile)));

        /** @var list<array{host: string|null, path: string|null}> */
        return array_values(array_map(static fn (string $line): array => (array) json_decode($line, true), $lines));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }

    public static function cleanup(): void
    {
        if (self::$dir !== null && is_dir(self::$dir)) {
            foreach (glob(self::$dir.'/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir(self::$dir);
        }

        self::$dir = null;
    }

    private static function materials(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }

        $dir = sys_get_temp_dir().'/apishield-tls-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $cnf = "{$dir}/openssl.cnf";
        $leaf = static fn (string $section, string $name): string => "[{$section}]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:{$name}\n";
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n"
            ."[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n"
            .$leaf('leaf_main', self::HOST).$leaf('leaf_other', self::OTHER_HOST));

        $options = ['config' => $cnf, 'digest_alg' => 'sha256'];
        $newKey = static function () use ($cnf): \OpenSSLAsymmetricKey {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $cnf]);

            if ($key === false) {
                throw new RuntimeException('openssl_pkey_new failed: '.openssl_error_string());
            }

            return $key;
        };
        $sign = static function (string $commonName, \OpenSSLAsymmetricKey $key, ?\OpenSSLCertificate $issuer, \OpenSSLAsymmetricKey $issuerKey, string $section) use ($options): \OpenSSLCertificate {
            $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);
            $cert = $csr === false || $csr === true ? false : openssl_csr_sign($csr, $issuer, $issuerKey, 1, $options + ['x509_extensions' => $section], random_int(1, PHP_INT_MAX));

            if ($cert === false) {
                throw new RuntimeException('openssl_csr_sign failed: '.openssl_error_string());
            }

            return $cert;
        };
        $pem = static function (\OpenSSLCertificate $cert, ?\OpenSSLAsymmetricKey $key = null): string {
            openssl_x509_export($cert, $out);
            $pem = (string) $out;

            if ($key !== null) {
                openssl_pkey_export($key, $keyPem);
                $pem .= (string) $keyPem;
            }

            return $pem;
        };

        $caKey = $newKey();
        $ca = $sign('APIShield test CA', $caKey, null, $caKey, 'ca');
        file_put_contents("{$dir}/ca.pem", $pem($ca));

        $trustedKey = $newKey();
        file_put_contents("{$dir}/trusted.pem", $pem($sign(self::HOST, $trustedKey, $ca, $caKey, 'leaf_main'), $trustedKey));

        $otherKey = $newKey();
        file_put_contents("{$dir}/wrong-name.pem", $pem($sign(self::OTHER_HOST, $otherKey, $ca, $caKey, 'leaf_other'), $otherKey));

        $selfKey = $newKey();
        file_put_contents("{$dir}/self-signed.pem", $pem($sign(self::HOST, $selfKey, null, $selfKey, 'leaf_main'), $selfKey));

        return self::$dir = $dir;
    }
}
