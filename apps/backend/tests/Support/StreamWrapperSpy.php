<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;

/**
 * Filesystem/network spy for OAS-03: replaces every registered PHP stream wrapper (file,
 * http, https, ftp, phar, data, …) with a recorder that refuses the operation. Any
 * fopen/file_get_contents/include/stat/opendir made while active is recorded. Classes the
 * code under test needs must be loaded before calling record().
 */
final class StreamWrapperSpy
{
    /** @var list<string> */
    public static array $calls = [];

    /** @var resource|null */
    public $context;

    /**
     * Runs $callback with every stream wrapper replaced; returns the recorded calls.
     *
     * @return list<string>
     */
    public static function record(Closure $callback): array
    {
        self::$calls = [];
        $wrappers = stream_get_wrappers();

        foreach ($wrappers as $wrapper) {
            stream_wrapper_unregister($wrapper);
            stream_wrapper_register($wrapper, self::class);
        }

        try {
            $callback();
        } finally {
            foreach ($wrappers as $wrapper) {
                stream_wrapper_restore($wrapper);
            }
        }

        return self::$calls;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$calls[] = "open {$path}";

        return false;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$calls[] = "stat {$path}";

        return false;
    }

    public function dir_opendir(string $path, int $options): bool
    {
        self::$calls[] = "opendir {$path}";

        return false;
    }

    public function unlink(string $path): bool
    {
        self::$calls[] = "unlink {$path}";

        return false;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        self::$calls[] = "mkdir {$path}";

        return false;
    }

    public function rename(string $from, string $to): bool
    {
        self::$calls[] = "rename {$from}";

        return false;
    }

    public function rmdir(string $path, int $options): bool
    {
        self::$calls[] = "rmdir {$path}";

        return false;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        self::$calls[] = "metadata {$path}";

        return false;
    }
}
