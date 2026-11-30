<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Сжатие без потерь и без внешних зависимостей.
 *
 * Что здесь делается и почему это безопасно:
 *   - JPEG: удаляются сегменты метаданных (EXIF/XMP/COM и прочие APPn),
 *     кроме JFIF (APP0) и цветового профиля ICC (APP2). Сжатый поток не
 *     перекодируется вообще — пиксели те же по определению.
 *   - PNG: удаляются текстовые и служебные чанки (tEXt/zTXt/iTXt/eXIf/tIME),
 *     цветовые чанки (gAMA/cHRM/sRGB/iCCP) сохраняются. Поток IDAT
 *     перепаковывается zlib уровня 9 и берётся только если стал меньше.
 *     Распакованные строки сканлайнов не меняются — пиксели те же.
 *
 * Чего здесь нет намеренно: перекодирования картинок, внешних утилит
 * (jpegoptim/optipng), сети и редких расширений. Нужен только zlib;
 * без него шаг перепаковки пропускается, остальное работает.
 *
 * Анимация не трогается: APNG (чанк acTL) возвращается как есть.
 *
 * Любые сомнительные или битые данные возвращаются без изменений:
 * оптимизация — это улучшение, а не обязательный шаг.
 */
final class ImageOptimizer
{
    /** Сегменты JPEG без поля длины: разбирать их как обычные нельзя. */
    private const JPEG_STANDALONE = [0x01, 0xD0, 0xD1, 0xD2, 0xD3, 0xD4, 0xD5, 0xD6, 0xD7, 0xD8, 0xD9];

    /** Чанки PNG, которые несут только метаданные. */
    private const PNG_META_CHUNKS = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'];

    /** Настройки zlib: уровень 9, стратегия FILTERED — как у libpng. */
    private const DEFLATE = ['level' => 9, 'strategy' => ZLIB_FILTERED, 'window' => 15, 'memory' => 8];

    public static function stripJpegMetadata(string $bytes): string
    {
        $length = strlen($bytes);
        if ($length < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return $bytes;
        }

        $out = substr($bytes, 0, 2);
        $pos = 2;

        while ($pos + 4 <= $length) {
            if ($bytes[$pos] !== "\xFF") {
                return $bytes;
            }

            $marker = ord($bytes[$pos + 1]);
            if (in_array($marker, self::JPEG_STANDALONE, true)) {
                $out .= substr($bytes, $pos, 2);
                $pos += 2;
                continue;
            }

            $size = (ord($bytes[$pos + 2]) << 8) | ord($bytes[$pos + 3]);
            if ($size < 2 || $pos + 2 + $size > $length) {
                return $bytes;
            }

            // Начало сканов: дальше идёт сжатый поток, его не разбираем.
            if ($marker === 0xDA) {
                return $out . substr($bytes, $pos);
            }

            $payload = substr($bytes, $pos + 4, $size - 2);
            $isApp = $marker >= 0xE1 && $marker <= 0xEF;
            $isComment = $marker === 0xFE;
            $isIcc = $marker === 0xE2 && strncmp($payload, "ICC_PROFILE\0", 12) === 0;

            if (($isApp || $isComment) && !$isIcc) {
                $pos += 2 + $size;
                continue;
            }

            $out .= substr($bytes, $pos, 2 + $size);
            $pos += 2 + $size;
        }

        // Файл оборван или разобран не полностью — отдаём исходные байты.
        return $bytes;
    }

    public static function optimizePng(string $bytes, bool $stripMetadata = true, bool $recompress = true): string
    {
        $length = strlen($bytes);
        if ($length < 8 || substr($bytes, 0, 8) !== "\x89PNG\x0D\x0A\x1A\x0A") {
            return $bytes;
        }

        $chunks = [];
        $idat = '';
        $idatIndex = null;
        $pos = 8;

        while ($pos + 8 <= $length) {
            $size = (ord($bytes[$pos]) << 24) | (ord($bytes[$pos + 1]) << 16)
                | (ord($bytes[$pos + 2]) << 8) | ord($bytes[$pos + 3]);
            $type = substr($bytes, $pos + 4, 4);
            if ($size < 0 || $pos + 12 + $size > $length) {
                return $bytes;
            }

            $body = substr($bytes, $pos + 8, $size);
            $crc = substr($bytes, $pos + 8 + $size, 4);
            $pos += 12 + $size;

            // Анимированный PNG: порядок кадров критичен, не вмешиваемся.
            if ($type === 'acTL') {
                return $bytes;
            }

            if ($type === 'IDAT') {
                if ($idatIndex === null) {
                    $idatIndex = count($chunks);
                    $chunks[] = ['IDAT', '', ''];
                }
                $idat .= $body;
                continue;
            }

            if ($stripMetadata && in_array($type, self::PNG_META_CHUNKS, true)) {
                continue;
            }

            $chunks[] = [$type, $body, $crc];
            if ($type === 'IEND') {
                break;
            }
        }

        if ($idatIndex === null || $idat === '' || $chunks === []) {
            return $bytes;
        }

        $stripped = self::build($chunks, $idatIndex, $idat);
        if ($recompress && function_exists('gzuncompress')) {
            $packed = self::packIdat($idat);
            if (strlen($packed) < strlen($idat)) {
                $smaller = self::build($chunks, $idatIndex, $packed);
                if (strlen($smaller) < strlen($stripped)) {
                    $stripped = $smaller;
                }
            }
        }

        return strlen($stripped) < $length ? $stripped : $bytes;
    }

    /**
     * Перепаковка zlib-потока IDAT. Распакованные данные не меняются,
     * поэтому результат остаётся тем же изображением.
     *
     * $incremental — тестовый шов: позволяет проверить и потоковый
     * кодировщик (deflate_add, PHP 7+), и простой gzcompress.
     */
    public static function packIdat(string $idat, bool $incremental = true): string
    {
        $raw = @gzuncompress($idat);
        if ($raw === false || $raw === '') {
            return $idat;
        }

        if ($incremental && function_exists('deflate_init')) {
            $context = @deflate_init(ZLIB_ENCODING_DEFLATE, self::DEFLATE);
            $candidate = $context === false ? false : @deflate_add($context, $raw, ZLIB_FINISH);
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        $candidate = @gzcompress($raw, 9);

        return is_string($candidate) ? $candidate : $idat;
    }

    /** Сборка PNG: чанки в исходном порядке, весь IDAT одним куском. */
    private static function build(array $chunks, int $idatIndex, string $idat): string
    {
        $out = "\x89PNG\x0D\x0A\x1A\x0A";
        foreach ($chunks as $index => [$type, $body, $crc]) {
            if ($index === $idatIndex) {
                $body = $idat;
                $crc = pack('N', crc32($type . $body));
            }
            $out .= pack('N', strlen($body)) . $type . $body . $crc;
        }

        return $out;
    }
}
