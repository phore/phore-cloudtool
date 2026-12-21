<?php

namespace Phore\CloudTool;

use RuntimeException;

/** @internal Local filesystem operations shared by outputs and the apply journal. */
final class AtomicFile
{
    public static function digest(string $path): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Cannot hash missing or unreadable file $path");
        }
        return $hash;
    }

    public static function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create directory $dir");
        }
    }

    public static function write(string $path, string $contents, int $mode = 0644): void
    {
        self::ensureDirectory(dirname($path));
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException("Refusing to replace symlink or special file $path");
        }

        // Im Zielverzeichnis bleiben, damit rename auf demselben Dateisystem erfolgt.
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
        $stream = @fopen($tmp, 'xb');
        if (!$stream) {
            throw new RuntimeException("Cannot create temporary file $tmp for $path");
        }
        try {
            $stat = file_exists($path) ? stat($path) : null;
            if ($stat === false || !chmod($tmp, 0600)
                || fwrite($stream, $contents) !== strlen($contents) || !fflush($stream)) {
                throw new RuntimeException("Cannot stage contents of $path in $tmp");
            }
            $mode &= ~umask();
            if ($stat !== null) {
                if ((fileowner($tmp) !== $stat['uid'] && !chown($tmp, $stat['uid']))
                    || (filegroup($tmp) !== $stat['gid'] && !chgrp($tmp, $stat['gid']))) {
                    throw new RuntimeException("Cannot preserve ownership of $path");
                }
                $mode = $stat['mode'] & 0777;
            }
            if (!chmod($tmp, $mode) || !rename($tmp, $path)) {
                throw new RuntimeException("Cannot install $tmp as $path");
            }
        } finally {
            fclose($stream);
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }
}
