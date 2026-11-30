<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Возможности растеризации SVG в текущем окружении.
 *
 * Без ext-imagick подключается заглушка (tests/Support/imagick-stub.php),
 * которая умеет отдавать PNG. С реальным Imagick растеризация SVG требует
 * делегата (librsvg/Inkscape) — его может не быть, и тогда тесты, которым
 * нужен настоящий SVG-растр, должны честно пропускаться, а не падать.
 */
final class SvgSupport
{
    public static function imagickCanRasterize(): bool
    {
        if (!extension_loaded('imagick')) {
            return true; // используется заглушка, она работает на GD
        }

        return \Imagick::queryFormats('SVG') !== [];
    }
}
