<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\ImageOptimizer;
use PHPUnit\Framework\TestCase;

/**
 * Сжатие без потерь: пиксели обязаны совпадать побитово.
 *
 * Проверки двух видов:
 *   1. результат меньше исходного и декодируется в ТЕ ЖЕ пиксели;
 *   2. сомнительные данные возвращаются без изменений (оптимизация —
 *      улучшение, а не обязательный шаг, ломать файл нельзя).
 */
final class ImageOptimizerTest extends TestCase
{
    /** Плоская графика: на ней перепаковка zlib даёт большой выигрыш. */
    private function graphics(int $w = 300, int $h = 200): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 250));
        imagefilledrectangle($im, 10, 10, (int) ($w * 0.6), (int) ($h * 0.5), imagecolorallocate($im, 30, 90, 200));
        imagefilledellipse($im, (int) ($w * 0.8), (int) ($h * 0.7), (int) ($w * 0.3), (int) ($h * 0.4), imagecolorallocate($im, 220, 60, 40));

        return $im;
    }

    private function encode(\GdImage $im, string $format, int $level = -1): string
    {
        ob_start();
        if ($format === 'png') {
            imagepng($im, null, $level);
        } else {
            imagejpeg($im, null, 82);
        }

        return (string) ob_get_clean();
    }

    /** @return list<int> */
    private function pixels(string $bytes): array
    {
        $im = imagecreatefromstring($bytes);
        self::assertNotSame(false, $im);
        $out = [];
        for ($x = 0; $x < imagesx($im); $x++) {
            for ($y = 0; $y < imagesy($im); $y++) {
                $out[] = imagecolorat($im, $x, $y);
            }
        }
        imagedestroy($im);

        return $out;
    }

    private function chunk(string $type, string $body): string
    {
        return pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
    }

    /** Список типов чанков в порядке следования. @return list<string> */
    private function chunkTypes(string $png): array
    {
        $types = [];
        $pos = 8;
        $length = strlen($png);
        while ($pos + 8 <= $length) {
            $size = unpack('N', substr($png, $pos, 4))[1];
            $types[] = substr($png, $pos + 4, 4);
            $pos += 12 + $size;
        }

        return $types;
    }

    private function segment(int $marker, string $payload): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
    }

    // === PNG ============================================================

    public function testPngBecomesSmallerAndKeepsEveryPixel(): void
    {
        $im = $this->graphics();
        $png = $this->encode($im, 'png');
        imagedestroy($im);

        $optimized = ImageOptimizer::optimizePng($png);

        self::assertLessThan(strlen($png), strlen($optimized));
        self::assertSame($this->pixels($png), $this->pixels($optimized));
    }

    public function testPngDropsTextChunksButKeepsColourChunks(): void
    {
        $im = $this->graphics(60, 40);
        $png = $this->encode($im, 'png');
        imagedestroy($im);

        $withMeta = substr($png, 0, 33)
            . $this->chunk('tEXt', "Comment\0" . str_repeat('x', 2000))
            . $this->chunk('iTXt', "XML\0\0\0\0\0" . str_repeat('y', 1000))
            . $this->chunk('zTXt', "Zip\0\0" . str_repeat('z', 500))
            . $this->chunk('tIME', pack('nCCCCC', 2026, 11, 27, 10, 0, 0))
            . $this->chunk('gAMA', pack('N', 45455))
            . $this->chunk('sRGB', "\x00")
            . substr($png, 33);

        $optimized = ImageOptimizer::optimizePng($withMeta);
        $types = $this->chunkTypes($optimized);

        self::assertNotContains('tEXt', $types);
        self::assertNotContains('iTXt', $types);
        self::assertNotContains('zTXt', $types);
        self::assertNotContains('tIME', $types);
        self::assertContains('gAMA', $types, 'Цветовые чанки трогать нельзя: изменятся цвета.');
        self::assertContains('sRGB', $types);
        self::assertSame($this->pixels($withMeta), $this->pixels($optimized));
    }

    public function testPngMetadataCanBeKeptWhenDisabled(): void
    {
        $im = $this->graphics(40, 30);
        $png = $this->encode($im, 'png');
        imagedestroy($im);
        $withMeta = substr($png, 0, 33) . $this->chunk('tEXt', "Author\0someone") . substr($png, 33);

        $kept = ImageOptimizer::optimizePng($withMeta, false, false);

        self::assertContains('tEXt', $this->chunkTypes($kept));
        self::assertSame($withMeta, $kept);
    }

    public function testPngJoinsSplitIdatChunks(): void
    {
        $im = $this->graphics(80, 60);
        $png = $this->encode($im, 'png');
        imagedestroy($im);

        // Режем IDAT на три части: так пишут многие кодировщики.
        $types = $this->chunkTypes($png);
        $idatAt = array_search('IDAT', $types, true);
        self::assertNotSame(false, $idatAt);
        $pos = 8;
        for ($i = 0; $i < $idatAt; $i++) {
            $pos += 12 + unpack('N', substr($png, $pos, 4))[1];
        }
        $size = unpack('N', substr($png, $pos, 4))[1];
        $body = substr($png, $pos + 8, $size);
        $part = (int) floor($size / 3);
        $split = substr($png, 0, $pos)
            . $this->chunk('IDAT', substr($body, 0, $part))
            . $this->chunk('IDAT', substr($body, $part, $part))
            . $this->chunk('IDAT', substr($body, 2 * $part))
            . substr($png, $pos + 12 + $size);

        $optimized = ImageOptimizer::optimizePng($split);

        $types = $this->chunkTypes($optimized);
        self::assertCount(1, array_keys($types, 'IDAT', true), 'IDAT обязан стать одним чанком.');
        self::assertSame($this->pixels($png), $this->pixels($optimized));
    }

    public function testAlreadyOptimalPngIsReturnedUnchanged(): void
    {
        $im = $this->graphics(32, 24);
        $png = $this->encode($im, 'png');
        imagedestroy($im);

        // Собираем PNG, у которого IDAT уже упакован лучшим способом:
        // улучшать нечего, значит файл обязан остаться тот же.
        $pos = 8;
        $idat = '';
        $head = '';
        while ($pos + 8 <= strlen($png)) {
            $size = unpack('N', substr($png, $pos, 4))[1];
            $type = substr($png, $pos + 4, 4);
            if ($type === 'IDAT') {
                $idat .= substr($png, $pos + 8, $size);
            } elseif ($type === 'IHDR') {
                $head = substr($png, $pos, 12 + $size);
            }
            $pos += 12 + $size;
        }
        $best = ImageOptimizer::packIdat($idat);
        $tight = substr($png, 0, 8) . $head . $this->chunk('IDAT', $best) . $this->chunk('IEND', '');

        self::assertSame($tight, ImageOptimizer::optimizePng($tight));
    }

    public function testAnimatedPngIsNotTouched(): void
    {
        $im = $this->graphics(20, 20);
        $png = $this->encode($im, 'png');
        imagedestroy($im);
        $apng = substr($png, 0, 33) . $this->chunk('acTL', pack('NN', 2, 0)) . substr($png, 33);

        self::assertSame($apng, ImageOptimizer::optimizePng($apng));
    }

    public function testBrokenPngIsReturnedAsIs(): void
    {
        $im = $this->graphics(20, 20);
        $png = $this->encode($im, 'png');
        imagedestroy($im);

        $signature = substr($png, 0, 8);
        $cases = [
            'короткий' => 'x',
            'не PNG' => 'GIF89a and something else',
            'оборванная длина' => $signature . substr($png, 8, 5),
            'длина за границей' => $signature . pack('N', 0xFFFFFFF) . 'IDAT',
            'без IDAT' => $signature . $this->chunk('IEND', ''),
            'битый IDAT' => $signature . substr($png, 8, 25) . $this->chunk('IDAT', 'not zlib at all') . $this->chunk('IEND', ''),
        ];

        foreach ($cases as $label => $bytes) {
            self::assertSame($bytes, ImageOptimizer::optimizePng($bytes), 'Повреждён случай: ' . $label);
        }
    }

    public function testPackIdatFallsBackToSimpleEncoder(): void
    {
        $im = $this->graphics(64, 48);
        $png = $this->encode($im, 'png');
        imagedestroy($im);
        $idat = '';
        $pos = 8;
        while ($pos + 8 <= strlen($png)) {
            $size = unpack('N', substr($png, $pos, 4))[1];
            if (substr($png, $pos + 4, 4) === 'IDAT') {
                $idat .= substr($png, $pos + 8, $size);
            }
            $pos += 12 + $size;
        }

        $stream = ImageOptimizer::packIdat($idat, false);
        $incremental = ImageOptimizer::packIdat($idat, true);

        self::assertSame(gzuncompress($idat), gzuncompress($stream));
        self::assertSame(gzuncompress($idat), gzuncompress($incremental));
        self::assertLessThanOrEqual(strlen($idat), strlen($incremental));
    }

    public function testPackIdatReturnsInputOnUndecodableStream(): void
    {
        self::assertSame('garbage', ImageOptimizer::packIdat('garbage'));
        self::assertSame('', ImageOptimizer::packIdat(''));
    }

    // === JPEG ===========================================================

    public function testJpegDropsMetadataWithoutReencoding(): void
    {
        $im = $this->graphics();
        $jpeg = $this->encode($im, 'jpeg');
        imagedestroy($im);

        $exif = "Exif\0\0" . str_repeat('T', 20000);
        $xmp = str_repeat('<x:xmpmeta/>', 500);
        $withMeta = substr($jpeg, 0, 2)
            . $this->segment(0xE1, $exif)
            . $this->segment(0xE1, $xmp)
            . $this->segment(0xFE, str_repeat('C', 500))
            . substr($jpeg, 2);

        $stripped = ImageOptimizer::stripJpegMetadata($withMeta);

        self::assertLessThan(strlen($withMeta), strlen($stripped));
        self::assertStringNotContainsString('Exif', $stripped);
        self::assertStringNotContainsString('xmpmeta', $stripped);
        self::assertSame($this->pixels($withMeta), $this->pixels($stripped));
        // Сжатый поток не тронут: хвост от начала сканов совпадает побайтово.
        $scan = strpos($withMeta, "\xFF\xDA");
        self::assertSame(substr($withMeta, (int) $scan), substr($stripped, (int) strpos($stripped, "\xFF\xDA")));
    }

    public function testJpegKeepsJfifAndIccProfile(): void
    {
        $im = $this->graphics(40, 30);
        $jpeg = $this->encode($im, 'jpeg');
        imagedestroy($im);

        $icc = "ICC_PROFILE\0\x01\x01" . str_repeat('P', 800);
        $withMeta = substr($jpeg, 0, 2)
            . $this->segment(0xE0, "JFIF\0\x01\x01\x00\x00\x01\x00\x01\x00\x00")
            . $this->segment(0xE2, $icc)
            . $this->segment(0xE1, "Exif\0\0data")
            . substr($jpeg, 2);

        $stripped = ImageOptimizer::stripJpegMetadata($withMeta);

        self::assertStringContainsString('JFIF', $stripped);
        self::assertStringContainsString('ICC_PROFILE', $stripped, 'Профиль цвета обязан остаться.');
        self::assertStringNotContainsString("Exif\0\0data", $stripped);
        self::assertSame($this->pixels($withMeta), $this->pixels($stripped));
    }

    public function testJpegKeepsStandaloneMarkers(): void
    {
        $im = $this->graphics(20, 20);
        $jpeg = $this->encode($im, 'jpeg');
        imagedestroy($im);

        $withRestart = substr($jpeg, 0, 2) . "\xFF\xD0" . $this->segment(0xE1, 'Exif\0\0x') . substr($jpeg, 2);
        $stripped = ImageOptimizer::stripJpegMetadata($withRestart);

        self::assertStringContainsString("\xFF\xD0", $stripped);
        self::assertStringNotContainsString('Exif', $stripped);
    }

    public function testBrokenJpegIsReturnedAsIs(): void
    {
        $im = $this->graphics(20, 20);
        $jpeg = $this->encode($im, 'jpeg');
        imagedestroy($im);

        $cases = [
            'короткий' => "\xFF\xD8",
            'не JPEG' => 'not a jpeg at all',
            'мусор вместо маркера' => "\xFF\xD8" . 'ABCD',
            'нулевая длина сегмента' => "\xFF\xD8\xFF\xE1\x00\x00",
            'длина за границей' => "\xFF\xD8\xFF\xE1\xFF\xFF" . 'short',
            'без начала сканов' => "\xFF\xD8" . $this->segment(0xE0, "JFIF\0\x01\x01\x00\x00\x01\x00\x01\x00\x00"),
        ];

        foreach ($cases as $label => $bytes) {
            self::assertSame($bytes, ImageOptimizer::stripJpegMetadata($bytes), 'Повреждён случай: ' . $label);
        }
    }

    /** GD сам пишет комментарий CREATOR — он тоже метаданные. */
    public function testEncoderCommentIsRemoved(): void
    {
        $im = $this->graphics(24, 18);
        $jpeg = $this->encode($im, 'jpeg');
        imagedestroy($im);

        $stripped = ImageOptimizer::stripJpegMetadata($jpeg);

        self::assertStringContainsString('CREATOR', $jpeg);
        self::assertStringNotContainsString('CREATOR', $stripped);
        self::assertLessThan(strlen($jpeg), strlen($stripped));
        self::assertSame($this->pixels($jpeg), $this->pixels($stripped));
        self::assertSame($stripped, ImageOptimizer::stripJpegMetadata($stripped), 'Повторный проход ничего не меняет.');
    }
}
