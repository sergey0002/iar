<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\ResizeParams;
use App\ImagePath;

/**
 * Построение кеш-ключа.
 *
 * Исправления аудита:
 *   B-03 — относительный путь вычисляется срезом префикса (substr),
 *          а не str_replace, который вырезал все вхождения и давал коллизии;
 *   B-19 — используется полный md5 (32 символа) вместо 10.
 */
final class CacheKey
{
    public static function build(
        string $filePath,
        string $baseDir,
        ResizeParams $params,
        int $mtime,
        string $qualityFingerprint = '',
        int $size = 0,
        int $ctime = 0,
        string $contentHash = '',
    ): string {
        $relative = self::relativePath($filePath, $baseDir);
        $hash = md5($relative);
        $filename = ImagePath::cacheStem($filePath);

        return $filename
            . '__' . $params->width . 'x' . $params->height
            . ($params->crop !== null ? $params->crop->suffix() : '')
            . $params->modeSuffix()
            . '__' . $hash
            . '_' . self::version($mtime, $size, $ctime, $contentHash)
            . $qualityFingerprint;
    }

    /**
     * Метка версии оригинала в имени кеш-файла: mtime-размер-ctime.
     *
     * Одного mtime недостаточно: cp -p, rsync --times и восстановление из
     * бэкапа сохраняют дату, и браузер получал бы старую картинку. Размер
     * в байтах ловит такую подмену, а ctime — даже подмену с тем же размером
     * (ctime меняется при любой записи и его нельзя выставить из userland).
     *
     * Все три числа приходят из ОДНОГО stat(), поэтому проверка бесплатна:
     * ни чтения содержимого, ни дополнительных системных вызовов.
     *
     * Режим 'md5' (по выбору владельца сайта) подменяет метку хешем содержимого:
     * абсолютная точность ценой чтения всего файла на каждом запросе.
     */
    public static function version(int $mtime, int $size = 0, int $ctime = 0, string $contentHash = ''): string
    {
        if ($contentHash !== '') {
            return $contentHash;
        }

        $version = (string) $mtime;
        if ($size > 0) {
            $version .= '-' . $size;
        }
        if ($ctime > 0) {
            $version .= '-' . $ctime;
        }

        return $version;
    }

    /** Префикс имени файла для поиска вариантов кеша. */
    public static function filenamePrefix(string $filePath): string
    {
        return ImagePath::cacheStem($filePath) . '__';
    }

    /** Маркер хеша исходного пути внутри имени кеш-файла. */
    public static function hashMarker(string $filePath, string $baseDir): string
    {
        return '__' . md5(self::relativePath($filePath, $baseDir)) . '_';
    }

    /** Нормализованный относительный путь (для стабильности хеша). */
    public static function relativePath(string $filePath, string $baseDir): string
    {
        $relative = str_starts_with($filePath, $baseDir)
            ? substr($filePath, strlen($baseDir))
            : $filePath;

        return DIRECTORY_SEPARATOR === '\\' || preg_match('~^[A-Za-z]:\\\\~', $baseDir) === 1
            ? str_replace('\\', '/', $relative)
            : $relative;
    }
}
