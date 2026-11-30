<?php

/**
 * Наглядное доказательство: сжатие улучшилось, а пиксели не изменились.
 *
 * Запуск: php tools/compression-proof.php
 *
 * Ничего не устанавливает, не требует Composer и редких расширений:
 * только GD и zlib, то есть любой PHP 7.0+. Печатает таблицу «до / после»
 * и рядом — вердикт по пикселям, чтобы слово «без потерь» было проверяемым.
 *
 * Если хоть один шаг, заявленный как lossless, изменит пиксели — скрипт
 * завершится с кодом 1. Автоматические проверки: tests/Unit/ImageOptimizerTest.php
 * и tests/Unit/LegacyTest.php (паритет двух движков байт в байт).
 *
 * Синтаксис PHP 7.0.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once dirname(__DIR__) . '/legacy.php';

if (!extension_loaded('gd')) {
    echo "Нужен GD.\n";
    exit(1);
}

$GLOBALS['cp_failed'] = 0;

function cp_pad($text, $width)
{
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $length = is_array($chars) ? count($chars) : strlen($text);

    return $text . str_repeat(' ', max(1, $width - $length));
}

function cp_bytes($bytes)
{
    return number_format($bytes, 0, '.', ' ');
}

/** Пиксели как массив: единственное честное сравнение «без потерь». */
function cp_pixels($bytes)
{
    $im = @imagecreatefromstring($bytes);
    if ($im === false) {
        return null;
    }
    $out = array();
    $w = imagesx($im);
    $h = imagesy($im);
    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $out[] = imagecolorat($im, $x, $y);
        }
    }
    imagedestroy($im);

    return $out;
}

function cp_encode($im, $format, $quality = null)
{
    ob_start();
    if ($format === 'png') {
        imagepng($im, null, $quality === null ? -1 : $quality);
    } elseif ($format === 'webp') {
        imagewebp($im, null, $quality === null ? 85 : $quality);
    } else {
        imagejpeg($im, null, $quality === null ? 82 : $quality);
    }

    return (string) ob_get_clean();
}

/** Строка таблицы: было → стало, выигрыш, вердикт по пикселям. */
function cp_row($label, $before, $after, $lossless = true)
{
    $same = cp_pixels($before) === cp_pixels($after);
    $delta = strlen($before) > 0 ? round((strlen($before) - strlen($after)) * 100 / strlen($before), 1) : 0.0;
    $verdict = $same ? 'пиксели те же' : 'ПИКСЕЛИ ИЗМЕНИЛИСЬ';
    if ($lossless && !$same) {
        $GLOBALS['cp_failed']++;
    }

    echo cp_pad($label, 34)
        . cp_pad(cp_bytes(strlen($before)) . ' Б', 14)
        . cp_pad(cp_bytes(strlen($after)) . ' Б', 14)
        . cp_pad(($delta > 0 ? '−' : ($delta < 0 ? '+' : '')) . abs($delta) . ' %', 10)
        . $verdict . "\n";

    return $same;
}

function cp_title($text)
{
    echo "\n" . $text . "\n" . str_repeat('-', 96) . "\n";
    echo cp_pad('Шаг', 34) . cp_pad('Было', 14) . cp_pad('Стало', 14) . cp_pad('Выигрыш', 10) . "Вердикт\n";
    echo str_repeat('-', 96) . "\n";
}

function cp_chunk($type, $body)
{
    return pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));
}

function cp_segment($marker, $payload)
{
    return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
}

/** Плоская графика: логотипы, схемы, скриншоты интерфейсов. */
function cp_graphics($w, $h)
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 250));
    imagefilledrectangle($im, 10, 10, (int) ($w * 0.6), (int) ($h * 0.5), imagecolorallocate($im, 30, 90, 200));
    imagefilledellipse($im, (int) ($w * 0.8), (int) ($h * 0.7), (int) ($w * 0.3), (int) ($h * 0.4), imagecolorallocate($im, 220, 60, 40));

    return $im;
}

/** «Фотография»: шум плохо сжимается, зато честно показывает предел метода. */
function cp_photo($w, $h)
{
    $im = imagecreatetruecolor($w, $h);
    mt_srand(20261127);
    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $base = (int) (120 + 60 * sin($x / 37) + 40 * cos($y / 29));
            imagesetpixel($im, $x, $y, imagecolorallocate(
                $im,
                max(0, min(255, $base + mt_rand(-18, 18))),
                max(0, min(255, $base + mt_rand(-18, 18))),
                max(0, min(255, $base + mt_rand(-18, 18)))
            ));
        }
    }

    return $im;
}

echo 'IAR · сжатие без потерь. PHP ' . PHP_VERSION . ', GD ' . gd_info()['GD Version']
    . ', zlib ' . (extension_loaded('zlib') ? 'есть' : 'нет') . "\n";
echo 'Всё считается на этом сервере, без внешних утилит и без сети.' . "\n";

$cfg = iar_legacy_config(dirname(__DIR__) . '/config.php');

// ---------------------------------------------------------------------------
cp_title('1. PNG: уровень сжатия и перепаковка потока (графика 400x300)');

$im = cp_graphics(400, 300);
$default = cp_encode($im, 'png', -1);
$nine = cp_encode($im, 'png', 9);
cp_row('GD по умолчанию → уровень 9', $default, $nine);
$packed = iar_legacy_optimize_png($default, false, true);
cp_row('GD по умолчанию → + перепаковка', $default, $packed);
imagedestroy($im);

// ---------------------------------------------------------------------------
cp_title('2. PNG: то же на «фотографии» 300x200 — где выигрыша нет');

$im = cp_photo(300, 200);
$default = cp_encode($im, 'png', -1);
cp_row('уровень 9', $default, cp_encode($im, 'png', 9));
cp_row('перепаковка IDAT', $default, iar_legacy_optimize_png($default, false, true));
imagedestroy($im);
echo "Вывод: перепаковка полезна для графики; на шумном фото она около нуля.\n";
echo "Поэтому результат берётся только если он меньше исходного.\n";

// ---------------------------------------------------------------------------
cp_title('3. Метаданные: EXIF/XMP/комментарии (камера и редакторы)');

$im = cp_graphics(300, 200);
$jpeg = cp_encode($im, 'jpeg', 82);
$exif = "Exif\0\0" . str_repeat('T', 20000);
$xmp = str_repeat('<x:xmpmeta/>', 400);
$icc = "ICC_PROFILE\0\x01\x01" . str_repeat('P', 1200);
$jpegMeta = substr($jpeg, 0, 2)
    . cp_segment(0xE1, $exif)
    . cp_segment(0xE1, $xmp)
    . cp_segment(0xE2, $icc)
    . cp_segment(0xFE, str_repeat('C', 500))
    . substr($jpeg, 2);
$stripped = iar_legacy_strip_jpeg($jpegMeta);
cp_row('JPEG: EXIF + XMP + COM долой', $jpegMeta, $stripped);
echo 'Цветовой профиль ICC сохранён: ' . (strpos($stripped, 'ICC_PROFILE') !== false ? 'да' : 'НЕТ')
    . '; JFIF сохранён: ' . (strpos($stripped, 'JFIF') !== false ? 'да' : 'НЕТ') . "\n";

$png = cp_encode($im, 'png', -1);
$pngMeta = substr($png, 0, 33)
    . cp_chunk('tEXt', "Comment\0" . str_repeat('x', 4000))
    . cp_chunk('iTXt', "XML\0\0\0\0\0" . str_repeat('y', 2000))
    . cp_chunk('eXIf', "II*\0" . str_repeat('E', 8000))
    . substr($png, 33);
cp_row('PNG: tEXt + iTXt + eXIf долой', $pngMeta, iar_legacy_optimize_png($pngMeta, true, true));
imagedestroy($im);

// ---------------------------------------------------------------------------
cp_title('4. WebP: что на самом деле означает «без потерь»');

if (!function_exists('imagewebp')) {
    echo "GD собран без WebP — шаг пропущен (это не ошибка установки).\n";
} else {
    $im = cp_graphics(300, 200);
    $reference = cp_encode($im, 'png', 9);
    $q85 = cp_encode($im, 'webp', 85);
    $q100 = cp_encode($im, 'webp', 100);
    echo cp_pad('качество 85 (с потерями)', 34) . cp_pad(cp_bytes(strlen($q85)) . ' Б', 14)
        . (cp_pixels($q85) === cp_pixels($reference) ? 'пиксели те же' : 'пиксели изменены') . "\n";
    echo cp_pad('качество 100 (тоже с потерями!)', 34) . cp_pad(cp_bytes(strlen($q100)) . ' Б', 14)
        . (cp_pixels($q100) === cp_pixels($reference) ? 'пиксели те же' : 'пиксели изменены') . "\n";
    if (defined('IMG_WEBP_LOSSLESS')) {
        $lossless = cp_encode($im, 'webp', IMG_WEBP_LOSSLESS);
        echo cp_pad('IMG_WEBP_LOSSLESS (PHP 8.1+)', 34) . cp_pad(cp_bytes(strlen($lossless)) . ' Б', 14)
            . (cp_pixels($lossless) === cp_pixels($reference) ? 'пиксели те же' : 'ПИКСЕЛИ ИЗМЕНИЛИСЬ') . "\n";
        if (cp_pixels($lossless) !== cp_pixels($reference)) {
            $GLOBALS['cp_failed']++;
        }
        echo "Вывод: true-lossless есть только через IMG_WEBP_LOSSLESS. Качество 100 — не он.\n";
    } else {
        echo "IMG_WEBP_LOSSLESS недоступен (PHP < 8.1): режим lossless работает только для PNG.\n";
    }
    imagedestroy($im);
}

// ---------------------------------------------------------------------------
cp_title('5. Палитра PNG: большой выигрыш, но это потеря цветов');

$im = cp_graphics(120, 90);
$truecolor = cp_encode($im, 'png', 9);
imagetruecolortopalette($im, true, 255);
$palette = cp_encode($im, 'png', 9);
cp_row('truecolor → 256 цветов', $truecolor, $palette, false);
imagedestroy($im);
echo "Поэтому палитра включается только для мелкой графики (png_indexed_threshold).\n";

// ---------------------------------------------------------------------------
echo "\n6. Что поставить в config.php на этом сервере\n" . str_repeat('-', 96) . "\n";

$caps = array(
    'strip_metadata' => true,
    'png_optimize' => extension_loaded('zlib'),
    'jpeg_progressive' => function_exists('imageinterlace'),
    'auto_format' => function_exists('imagewebp') || function_exists('imageavif'),
    'webp_quality' => 85,
    'png_indexed' => true,
    'png_indexed_threshold' => 200,
    'lossless' => false,
);
if (function_exists('imageavif')) {
    $caps['avif_quality'] = 75;
}

foreach ($caps as $key => $value) {
    $export = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    $current = isset($cfg[$key]) ? $cfg[$key] : null;
    $mark = $current === $value ? 'уже так' : 'поменять';
    echo cp_pad("'" . $key . "' => " . $export . ',', 40) . cp_pad($mark, 12)
        . ($current === $value ? '' : 'сейчас: ' . var_export($current, true)) . "\n";
}

echo "\nПервые три строки не меняют пиксели. Остальные — компромисс качества и веса,\n";
echo "они меняют картинку и потому вынесены отдельно.\n";

echo "\nPHP " . PHP_VERSION . ': нарушений «без потерь» — ' . $GLOBALS['cp_failed'] . "\n";
if ($GLOBALS['cp_failed'] > 0) {
    echo "ПРОВАЛЕНО\n";
    exit(1);
}
echo "OK\n";
exit(0);
