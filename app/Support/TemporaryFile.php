<?php

namespace App\Support;

/**
 * T-458 — the live server disables PHP's tmpfile(), and Livewire calls it at
 * the end of every upload (TemporaryUploadedFile::__construct), so every
 * upload there failed with «Call to undefined function tmpfile()» — the 500
 * behind «يتم الرفع 100%» that never finished.
 *
 * Livewire only takes the handle's path as a stand-in: the upload itself is
 * read from its disk. So where tmpfile() is missing or fails, an empty file is
 * opened under storage/framework/tmp, which the application already writes,
 * and removed when the request ends, as tmpfile() would have been.
 */
class TemporaryFile
{
    /** @var array<int, array{0: resource, 1: string}> */
    private static array $opened = [];

    private static bool $cleanupRegistered = false;

    /** @return resource|false */
    public static function open(bool $native = true)
    {
        if ($native && \function_exists('tmpfile')) {
            $handle = @\tmpfile();

            if ($handle !== false) {
                return $handle;
            }
        }

        $directory = storage_path('framework/tmp');

        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $path = $directory.'/lw'.bin2hex(random_bytes(8));
        $handle = @fopen($path, 'x+b');

        if ($handle === false) {
            return false;
        }

        self::$opened[] = [$handle, $path];

        if (! self::$cleanupRegistered) {
            self::$cleanupRegistered = true;
            register_shutdown_function([self::class, 'cleanup']);
        }

        return $handle;
    }

    /** Closes and removes every file this request opened. */
    public static function cleanup(): void
    {
        foreach (self::$opened as [$handle, $path]) {
            if (\is_resource($handle)) {
                @fclose($handle);
            }

            @unlink($path);
        }

        self::$opened = [];
    }
}
