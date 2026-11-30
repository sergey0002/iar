<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Format;
use App\Domain\Gravity;
use App\Domain\Mode;
use App\Domain\ResizeParams;
use App\Domain\ResizeService;
use App\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

/**
 * Сжатие без потерь на выходе основного движка.
 *
 * Отдельный набор, а не часть ResizeServiceTest: здесь проверяется не
 * геометрия ресайза, а то, что байты энкодера дополнительно уменьшены
 * и пиксели при этом не изменились.
 */
final class LosslessOutputTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = Factory::site();
    }

    protected function tearDown(): void
    {
        Factory::cleanup();
    }

    /** @param array<string,mixed> $overrides */
    private function service(array $overrides = []): ResizeService
    {
        return new ResizeService(Factory::config($this->site, $overrides));
    }

    private function params(int $w): ResizeParams
    {
        return new ResizeParams($w, 0, Mode::Fit, Gravity::Center, null);
    }

    // === Сжатие без потерь на выходе энкодера ===========================

    /** @return list<int> */
    private function allPixels(string $bytes): array
    {
        $im = imagecreatefromstring($bytes);
        imagepalettetotruecolor($im);
        $out = [];
        for ($x = 0; $x < imagesx($im); $x++) {
            for ($y = 0; $y < imagesy($im); $y++) {
                $out[] = imagecolorat($im, $x, $y);
            }
        }
        imagedestroy($im);

        return $out;
    }

    public function testJpegOutputHasNoMetadata(): void
    {
        $bytes = $this->service()->render($this->site . '/exif.jpg', $this->params(8), Format::Jpg);

        self::assertStringNotContainsString('Exif', $bytes);
        self::assertStringNotContainsString('CREATOR', $bytes);
    }

    public function testMetadataStrippingCanBeDisabled(): void
    {
        $bytes = $this->service(['strip_metadata' => false])
            ->render($this->site . '/photo.jpg', $this->params(40), Format::Jpg);

        self::assertStringContainsString('CREATOR', $bytes, 'Флаг выключен — комментарий энкодера остаётся.');
    }

    public function testPngOutputIsRepackedWithoutPixelChange(): void
    {
        $plain = $this->service(['png_optimize' => false, 'png_indexed' => false])
            ->render($this->site . '/wide.png', $this->params(400), Format::Png);
        $optimized = $this->service(['png_optimize' => true, 'png_indexed' => false])
            ->render($this->site . '/wide.png', $this->params(400), Format::Png);

        self::assertLessThanOrEqual(strlen($plain), strlen($optimized));
        self::assertSame($this->allPixels($plain), $this->allPixels($optimized));
    }

    public function testPngMetadataIsRemovedFromOutput(): void
    {
        $bytes = $this->service()->render($this->site . '/wide.png', $this->params(120), Format::Png);

        self::assertStringNotContainsString('tEXt', $bytes);
        self::assertStringNotContainsString('iTXt', $bytes);
    }

    public function testGifOutputIsNotPostProcessed(): void
    {
        $bytes = $this->service()->render($this->site . '/static.gif', $this->params(4), Format::Gif);

        self::assertSame('GIF', substr($bytes, 0, 3));
    }
}
