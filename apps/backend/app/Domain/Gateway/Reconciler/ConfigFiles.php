<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use RuntimeException;

/**
 * The Envoy config directory (GATEWAY_CONTRACT §1, §13.3): `cds.json`, `rds.json` and the
 * ECDS document `jwt.json`, written atomically (§1.1) by the reconciler only.
 *
 * Procedure per file: build bytes in memory; open `.<name>.tmp-<tag>` with
 * O_CREAT|O_EXCL|O_WRONLY ("x" mode), mode 0644; write all bytes; fflush + fsync; close;
 * rename(2) over the target (atomic on the same filesystem; Envoy watches move events);
 * fsync the directory. Known limitation: PHP can only fsync a directory where the
 * platform lets fopen() open it read-only (Linux does); elsewhere the directory fsync is
 * skipped, which affects durability across a host crash, not atomicity.
 */
final class ConfigFiles
{
    public const NAMES = ['cds' => 'cds.json', 'rds' => 'rds.json', 'jwt' => 'jwt.json'];

    public function __construct(private readonly string $directory) {}

    public function directory(): string
    {
        return $this->directory;
    }

    public function read(string $resource): ?string
    {
        $path = $this->path($resource);

        if (! is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return $bytes === false ? null : $bytes;
    }

    /**
     * @throws ConfigWriteFailed
     */
    public function write(string $resource, string $bytes, string $tag): void
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $tag) !== 1) {
            throw new ConfigWriteFailed('Invalid temporary file tag.');
        }

        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0755, true) && ! is_dir($this->directory)) {
            throw new ConfigWriteFailed('The gateway config directory does not exist and cannot be created.');
        }

        $name = self::NAMES[$resource];
        $tmp = $this->directory.'/.'.$name.'.tmp-'.$tag;
        $handle = @fopen($tmp, 'x');

        if ($handle === false) {
            throw new ConfigWriteFailed("Could not create the temporary file for {$name}.");
        }

        try {
            @chmod($tmp, 0644);
            $written = 0;
            $length = strlen($bytes);

            while ($written < $length) {
                $n = fwrite($handle, substr($bytes, $written));

                if ($n === false || $n === 0) {
                    throw new ConfigWriteFailed("Could not write {$name}.");
                }

                $written += $n;
            }

            if (! fflush($handle) || ! fsync($handle)) {
                throw new ConfigWriteFailed("Could not flush {$name} to disk.");
            }
        } catch (RuntimeException $e) {
            fclose($handle);
            @unlink($tmp);

            throw $e instanceof ConfigWriteFailed ? $e : new ConfigWriteFailed($e->getMessage(), 0, $e);
        }

        fclose($handle);

        if (! @rename($tmp, $this->path($resource))) {
            @unlink($tmp);

            throw new ConfigWriteFailed("Could not move {$name} into place.");
        }

        $this->fsyncDirectory();
    }

    /**
     * Deletes leftover `.*.tmp-*` files (contract §8.3 step 1).
     */
    public function deleteTemporaryFiles(): int
    {
        $deleted = 0;

        foreach (glob($this->directory.'/.*.tmp-*') ?: [] as $file) {
            if (is_file($file) && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Cluster definitions on disk (name => cluster), or null when cds.json is missing or
     * unreadable.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function clustersOnDisk(): ?array
    {
        $bytes = $this->read('cds');
        $doc = $bytes === null ? null : json_decode($bytes, true);

        if (! is_array($doc) || ! is_array($doc['resources'] ?? null)) {
            return null;
        }

        $clusters = [];

        foreach ($doc['resources'] as $cluster) {
            if (is_array($cluster) && is_string($cluster['name'] ?? null)) {
                /** @var array<string, mixed> $cluster */
                $clusters[(string) $cluster['name']] = $cluster;
            }
        }

        ksort($clusters, SORT_STRING);

        return $clusters;
    }

    /**
     * JWT provider definitions in jwt.json (name => JwtProvider), or null when the file is
     * missing or unreadable.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function providersOnDisk(): ?array
    {
        $bytes = $this->read('jwt');
        $doc = $bytes === null ? null : json_decode($bytes, true);

        if (! is_array($doc) || ! is_array($doc['resources'] ?? null) || ! is_array($doc['resources'][0] ?? null)) {
            return null;
        }

        $config = $doc['resources'][0]['typed_config'] ?? null;

        if (! is_array($config)) {
            return null;
        }

        $providers = [];

        foreach (is_array($config['providers'] ?? null) ? $config['providers'] : [] as $name => $provider) {
            if (is_array($provider)) {
                /** @var array<string, mixed> $provider */
                $providers[(string) $name] = $provider;
            }
        }

        ksort($providers, SORT_STRING);

        return $providers;
    }

    private function path(string $resource): string
    {
        return $this->directory.'/'.self::NAMES[$resource];
    }

    private function fsyncDirectory(): void
    {
        $dir = @fopen($this->directory, 'r');

        if ($dir !== false) {
            @fsync($dir);
            fclose($dir);
        }
    }
}
