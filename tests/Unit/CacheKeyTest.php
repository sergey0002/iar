<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\CropParam;
use App\Domain\Gravity;
use App\Domain\Mode;
use App\Domain\ResizeParams;
use App\Infrastructure\CacheKey;
use App\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

final class CacheKeyTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = Factory::tempDir() . '/';
    }

    protected function tearDown(): void
    {
        Factory::cleanup();
    }

    private function params(int $w = 100, int $h = 0, Mode $mode = Mode::Fit, ?CropParam $crop = null): ResizeParams
    {
        return new ResizeParams($w, $h, $mode, Gravity::Center, $crop);
    }

    public function testKeyContainsDimensionsHashAndMtime(): void
    {
        $key = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 12345);

        self::assertStringContainsString('photo__100x0__', $key);
        self::assertStringContainsString('_12345', $key);
        self::assertStringContainsString(md5('photo.jpg'), $key);
    }

    /** Аудит B-19: полный md5 (32 символа), а не 10. */
    public function testHashIsFullLength(): void
    {
        self::assertSame(32, strlen(md5('photo.jpg')));
        self::assertStringContainsString(md5('photo.jpg'), CacheKey::build(
            $this->base . 'photo.jpg',
            $this->base,
            $this->params(),
            1,
        ));
    }

    /**
     * Аудит B-03: вложенный путь, содержащий имя базовой директории,
     * больше не даёт тот же ключ (раньше str_replace вырезал все вхождения).
     */
    public function testNestedPathDoesNotCollideWithBasePath(): void
    {
        $base = '/www/';
        $rootFile = '/www/photo.jpg';
        $nestedFile = '/www/www/photo.jpg';

        $a = CacheKey::build($rootFile, $base, $this->params(), 1000);
        $b = CacheKey::build($nestedFile, $base, $this->params(), 1000);

        self::assertNotSame($a, $b);
        self::assertSame('photo.jpg', CacheKey::relativePath($rootFile, $base));
        self::assertSame('www/photo.jpg', CacheKey::relativePath($nestedFile, $base));
    }

    public function testRelativePathNormalizesSeparators(): void
    {
        self::assertSame('a/b.jpg', CacheKey::relativePath('C:\\site\\a\\b.jpg', 'C:\\site\\'));
    }

    public function testRelativePathOutsideBaseIsKept(): void
    {
        self::assertSame('/other/x.jpg', CacheKey::relativePath('/other/x.jpg', '/www/'));
    }

    public function testCropAndModeSuffixesAreIncluded(): void
    {
        $key = CacheKey::build(
            $this->base . 'photo.jpg',
            $this->base,
            $this->params(200, 100, Mode::Cover, CropParam::parse(\App\Domain\Side::Bottom, '15p')),
            5,
        );

        self::assertStringContainsString('__200x100_cb15p_m-cover__', $key);
    }

    public function testQualityFingerprintChangesKey(): void
    {
        $a = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 1, '_aaaa1111');
        $b = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 1, '_bbbb2222');

        self::assertNotSame($a, $b);
    }

    public function testMtimeChangesKey(): void
    {
        self::assertNotSame(
            CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 1),
            CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 2),
        );
    }

    public function testSameInputsProduceSameKey(): void
    {
        self::assertSame(
            CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 7),
            CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 7),
        );
    }

    public function testFilenamePrefixAndHashMarker(): void
    {
        $file = $this->base . 'photo.jpg';

        self::assertSame('photo__', CacheKey::filenamePrefix($file));
        self::assertSame('__' . md5('photo.jpg') . '_', CacheKey::hashMarker($file, $this->base));
    }

    public function testDifferentDirectoriesProduceDifferentKeys(): void
    {
        self::assertNotSame(
            CacheKey::build($this->base . 'a/photo.jpg', $this->base, $this->params(), 1),
            CacheKey::build($this->base . 'b/photo.jpg', $this->base, $this->params(), 1),
        );
    }

    // -----------------------------------------------------------------
    // Версия оригинала: mtime + размер в байтах + ctime
    // -----------------------------------------------------------------

    public function testVersionContainsMtimeSizeAndCtime(): void
    {
        self::assertSame('1700000000-20480-1700000001', CacheKey::version(1700000000, 20480, 1700000001));
    }

    public function testVersionOmitsUnknownParts(): void
    {
        self::assertSame('0', CacheKey::version(0, 0, 0));
        self::assertSame('1700000000', CacheKey::version(1700000000));
        self::assertSame('1700000000-512', CacheKey::version(1700000000, 512));
        self::assertSame('1700000000-1700000001', CacheKey::version(1700000000, 0, 1700000001));
    }

    public function testKeyContainsSizeAndCtime(): void
    {
        $key = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '_ff00ff00', 2048, 111);

        self::assertStringContainsString('_100-2048-111_ff00ff00', $key);
    }

    /** Подмена файла с сохранением даты: размер другой → ключ другой. */
    public function testSizeChangeInvalidatesKey(): void
    {
        $a = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '', 1000, 100);
        $b = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '', 2000, 100);

        self::assertNotSame($a, $b);
    }

    /** тот же размер и та же дата, но файл перезаписан → ctime другой. */
    public function testCtimeChangeInvalidatesKey(): void
    {
        $a = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '', 1000, 100);
        $b = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '', 1000, 101);

        self::assertNotSame($a, $b);
    }

    /** Одинаковая версия даёт одинаковый ключ (стабильность hit). */
    public function testSameVersionKeepsKey(): void
    {
        $a = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '_ff', 1000, 100);
        $b = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 100, '_ff', 1000, 100);

        self::assertSame($a, $b);
    }

    /** Режим md5: метка версии — хеш содержимого, поля stat не участвуют. */
    public function testContentHashReplacesStatVersion(): void
    {
        $hash = md5('image-bytes');

        self::assertSame($hash, CacheKey::version(100, 2048, 101, $hash));
        self::assertSame($hash, CacheKey::version(0, 0, 0, $hash));
        self::assertSame('100-2048-101', CacheKey::version(100, 2048, 101, ''));
    }

    public function testKeyWithContentHashMatchesAcrossCalls(): void
    {
        $hash = md5('image-bytes');
        $a = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 0, '_ff00ff00', 0, 0, $hash);
        $b = CacheKey::build($this->base . 'photo.jpg', $this->base, $this->params(), 999, '_ff00ff00', 123, 456, $hash);

        self::assertSame($a, $b);
        self::assertStringContainsString('_' . $hash . '_ff00ff00', $a);
    }
}
