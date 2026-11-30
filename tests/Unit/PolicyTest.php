<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Политика «проверка актуальности стоит один stat».
 *
 * Эти тесты — не про поведение, а про запрет: если кто-то однажды добавит
 * хеш содержимого оригинала или чтение файла в проверку версии, набор упадёт.
 * Поведение и цена измеряются отдельно: tools/io-probe.php guard и
 * tools/version-cost.php.
 */
final class PolicyTest extends TestCase
{
    /** Функции, которые читают или хешируют содержимое файла. */
    private const CONTENT_FUNCTIONS = [
        'md5_file', 'sha1_file', 'hash_file', 'getimagesize', 'getimagesizefromstring',
        'file_get_contents', 'fopen', 'readfile', 'fread', 'file',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return list<string> */
    private function runtimeFiles(): array
    {
        $root = $this->root();
        $files = [$root . '/index.php', $root . '/legacy.php'];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /** Вырезает тело функции/метода из исходника проекта. */
    private function body(string $relative, string $signature): string
    {
        $source = (string) file_get_contents($this->root() . '/' . $relative);
        $start = strpos($source, $signature);
        self::assertNotSame(false, $start, 'Не найдено объявление: ' . $signature);
        $end = strpos($source, "\n    }", (int) $start);
        self::assertNotSame(false, $end, 'Не найден конец тела: ' . $signature);

        return substr($source, (int) $start, (int) $end - (int) $start);
    }

    /**
     * Хеширование содержимого разрешено ровно в двух местах — там, где
     * его включает владелец сайта режимом cache_invalidation=md5.
     * Больше нигде в боевом коде его быть не должно.
     */
    public function testContentHashingIsConfinedToOptInMode(): void
    {
        $allowed = [
            'src/Application.php' => $this->body('src/Application.php', 'private function contentHash('),
            'legacy.php' => $this->body('legacy.php', 'function iar_legacy_content_hash('),
        ];

        foreach ($this->runtimeFiles() as $path) {
            $source = (string) file_get_contents($path);
            foreach ($allowed as $relative => $body) {
                if (str_ends_with(str_replace('\\', '/', $path), $relative)) {
                    $source = str_replace($body, '', $source);
                }
            }

            foreach (['md5_file', 'sha1_file', 'hash_file'] as $function) {
                self::assertStringNotContainsString(
                    $function . '(',
                    $source,
                    'Хеш содержимого допустим только в режиме md5: ' . basename($path),
                );
            }
        }
    }

    /** По умолчанию содержимое не читается: режим md5 надо включить руками. */
    public function testContentHashModeIsOptIn(): void
    {
        self::assertSame('ctime', \App\Config::fromArray(['images_base_dir' => $this->root()])->cacheInvalidation);

        $modern = $this->body('src/Application.php', 'private function resolveVersion(');
        self::assertMatchesRegularExpression('/md5.*contentHash/s', $modern);

        $legacy = $this->body('legacy.php', 'function iar_legacy_plan(');
        self::assertMatchesRegularExpression("/'md5'.*iar_legacy_content_hash/s", $legacy);
    }

    public function testModernVersionIsReadWithSingleStat(): void
    {
        $body = $this->body('src/Application.php', 'private function resolveVersion(');

        self::assertStringContainsString('@stat($source)', $body);
        self::assertStringContainsString("'mtime'", $body);
        self::assertStringContainsString("'size'", $body);
        self::assertStringContainsString("'ctime'", $body);

        foreach (self::CONTENT_FUNCTIONS as $function) {
            self::assertStringNotContainsString($function . '(', $body, 'Проверка версии не должна читать файл');
        }
        foreach (['filemtime(', 'filesize(', 'filectime('] as $function) {
            self::assertStringNotContainsString($function, $body, 'Все три поля берутся из одного stat');
        }
    }

    public function testLegacyVersionIsReadWithSingleStat(): void
    {
        $body = $this->body('legacy.php', 'function iar_legacy_stat(');

        self::assertStringContainsString('@stat($source)', $body);
        self::assertStringContainsString("'mtime'", $body);
        self::assertStringContainsString("'size'", $body);
        self::assertStringContainsString("'ctime'", $body);

        foreach (self::CONTENT_FUNCTIONS as $function) {
            self::assertStringNotContainsString($function . '(', $body, 'Проверка версии не должна читать файл');
        }
        foreach (['filemtime(', 'filesize(', 'filectime('] as $function) {
            self::assertStringNotContainsString($function, $body, 'Все три поля берутся из одного stat');
        }
    }

    public function testCacheKeyHashesPathNotContents(): void
    {
        $body = $this->body('src/Infrastructure/CacheKey.php', 'public static function build(');

        self::assertStringContainsString('md5($relative)', $body);
        foreach (self::CONTENT_FUNCTIONS as $function) {
            self::assertStringNotContainsString($function . '(', $body, 'Ключ не должен читать содержимое');
        }
    }
}
