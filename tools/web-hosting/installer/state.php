<?php

declare(strict_types=1);

namespace Stasis\Installer;

use RuntimeException;

final class State
{
    public const ENTRY = 'stasis-setup.php';
    public const CODE = 'stasis-setup/private/setup-code.txt';

    public static function domain(string $host): ?string
    {
        $host = strtolower($host);

        return strlen($host) <= 253 && preg_match(
            '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/D',
            $host,
        ) ? $host : null;
    }

    public static function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    public static function directory(string $path, int $mode = 0700): void
    {
        if (!self::exists($path)) {
            $mask = umask(0777 & ~$mode);
            try {
                @mkdir($path, $mode);
            } finally {
                umask($mask);
            }
        }
        if (!is_dir($path) || is_link($path)) {
            throw new RuntimeException('Invalid directory.');
        }
    }

    public static function lock(string $path): mixed
    {
        if (self::exists($path) && (!is_file($path) || is_link($path))) {
            throw new RuntimeException('Invalid lock.');
        }
        $file = @fopen($path, 'c+b');
        if (false === $file) {
            throw new RuntimeException('Lock could not be opened.');
        }
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);

            return false;
        }

        return $file;
    }

    public static function write(string $path, #[\SensitiveParameter] string $value): void
    {
        $temp = tempnam(dirname($path), '.setup-');
        if (false === $temp) {
            throw new RuntimeException('Temporary file could not be created.');
        }
        try {
            if (realpath(dirname($temp)) !== realpath(dirname($path)) || file_put_contents($temp, $value) !== strlen($value)) {
                throw new RuntimeException('Incomplete write.');
            }
            if (!rename($temp, $path)) {
                throw new RuntimeException('State could not be saved.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public static function publish(string $path, string $value): void
    {
        if (self::matches($path, $value)) {
            return;
        }
        // Exclusive creation never truncates an occupied name, including a symlink.
        $mask = umask(0022);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new RuntimeException('Publication conflict.');
        }
        try {
            if (fwrite($file, $value) !== strlen($value) || !fflush($file)) {
                $created = fstat($file);
                $current = @lstat($path);
                if ($created && $current && $created['dev'] === $current['dev'] && $created['ino'] === $current['ino']) {
                    @unlink($path);
                }
                throw new RuntimeException('Incomplete publication.');
            }
        } finally {
            fclose($file);
        }
    }

    public static function matches(string $path, string $value): bool
    {
        clearstatcache(true, $path);
        return !is_link($path) && is_file($path) && filesize($path) === strlen($value)
            && file_get_contents($path) === $value;
    }

    public static function privateFile(string $path): string
    {
        if (is_link($path) || !is_file($path) || (fileperms($path) & 0077) !== 0) {
            throw new RuntimeException('Invalid private file.');
        }

        return (string) file_get_contents($path);
    }
}
