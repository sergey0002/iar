<?php

declare(strict_types=1);

namespace App;

use DomainException;

final class ImagePath
{
    /** @return string|null */
    public static function resolve(string $base, string $name)
    {
        $segments = explode('/', self::withUrlSeparators($name));
        $path = $base;

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' || strpos($segment, "\0") !== false
                || (DIRECTORY_SEPARATOR === '\\' && (strpos($segment, ':') !== false || rtrim($segment, ' .') !== $segment))) {
                throw new DomainException('Invalid image path.');
            }

            $prefix = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $candidate = $prefix . $segment;
            // Windows realpath() may preserve the casing supplied by the caller.
            if (DIRECTORY_SEPARATOR === '\\' || (!file_exists($candidate) && !is_link($candidate))) {
                $match = self::findEntry($path, $segment);
                if ($match === null) {
                    return null;
                }
                $candidate = $prefix . $match;
            }
            $resolved = realpath($candidate);
            if ($resolved === false) {
                return null;
            }
            if (self::relativeTo($base, $resolved) === null) {
                throw new DomainException('Image path is outside the configured directory.');
            }
            $path = $resolved;
        }

        return is_file($path) ? $path : null;
    }

    /** @return string|null */
    private static function findEntry(string $directory, string $segment)
    {
        $entries = is_dir($directory) && is_readable($directory) ? @scandir($directory) : false;
        if ($entries === false) {
            return null;
        }
        if (in_array($segment, $entries, true)) {
            return $segment;
        }

        $pattern = preg_match('//u', $segment) === 1 ? '~\A' . preg_quote($segment, '~') . '\z~iu' : null;
        $match = null;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (strcasecmp($entry, $segment) === 0 || ($pattern !== null && preg_match($pattern, $entry) === 1)) {
                if ($match !== null) {
                    return null;
                }
                $match = $entry;
            }
        }

        return $match;
    }

    /** @return string|null */
    public static function relativeTo(string $directory, string $path)
    {
        $prefix = rtrim(self::withUrlSeparators($directory), '/') . '/';
        $path = self::withUrlSeparators($path);
        // Keep canonical containment exact, including on case-sensitive Windows directories.
        return strpos($path, $prefix) === 0 ? substr($path, strlen($prefix)) : null;
    }

    public static function encodeUrlPath(string $relativePath): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $relativePath)));
    }

    public static function filename(string $path): string
    {
        return substr(strrchr('/' . self::withUrlSeparators($path), '/'), 1);
    }

    public static function cacheStem(string $path): string
    {
        $filename = self::filename($path);
        $dot = strrpos($filename, '.');
        $stem = $dot === false ? $filename : substr($filename, 0, $dot);

        // Leave room for resize parameters, the hash, and version suffixes.
        if (strlen($stem) > 120 || strpbrk($stem, '<>:"/\\|?*') !== false
            || preg_match('/[\x00-\x1f\x7f]/', $stem) === 1 || preg_match('//u', $stem) !== 1) {
            return 'image';
        }

        return $stem;
    }

    private static function withUrlSeparators(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }
}
