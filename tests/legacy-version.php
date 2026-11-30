<?php

/**
 * Актуальность версии оригинала: PHP 7.0 … 8.4, без Composer и PHPUnit.
 *
 * Запуск: php tests/legacy-version.php
 *
 * Проверяет главное обещание продукта: пользователь ВСЕГДА получает в браузер
 * текущую версию картинки, даже если оригинал подменили с сохранением даты
 * (cp -p, rsync --times, восстановление из бэкапа). Версия заложена в имя
 * кеш-файла: дата изменения + размер в байтах + ctime.
 *
 * Отдельный файл (а не часть legacy-compat.php) — чтобы один процесс оставался
 * лёгким и набор проходил в окружениях с ограниченной памятью.
 *
 * Код намеренно написан на синтаксисе PHP 7.0.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once dirname(__DIR__) . '/legacy.php';

$GLOBALS['iarv_checks'] = 0;
$GLOBALS['iarv_failed'] = array();

function iarv_ok($condition, $label)
{
    $GLOBALS['iarv_checks']++;
    if (!$condition) {
        $GLOBALS['iarv_failed'][] = $label;
        echo 'FAIL: ' . $label . "\n";
    }
}

function iarv_same($expected, $actual, $label)
{
    iarv_ok($expected === $actual, $label . ' (ожидалось ' . var_export($expected, true) . ', получено ' . var_export($actual, true) . ')');
}

function iarv_header($response, $name)
{
    foreach ($response['headers'] as $pair) {
        if (strcasecmp($pair[0], $name) === 0) {
            return $pair[1];
        }
    }

    return null;
}

function iarv_body($response)
{
    return $response['file'] !== null ? (string) file_get_contents($response['file']) : (string) $response['body'];
}

function iarv_size($bytes)
{
    $im = imagecreatefromstring($bytes);
    if ($im === false) {
        return array(0, 0);
    }
    $size = array(imagesx($im), imagesy($im));
    imagedestroy($im);

    return $size;
}

/** Одно небольшое изображение на вызов, ресурс сразу освобождается. */
function iarv_paint($path, $w, $h, $r, $g, $b)
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    imagejpeg($im, $path, 90);
    imagedestroy($im);
}

function iarv_rrmdir($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            iarv_rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$site = sys_get_temp_dir() . '/iar_version_' . getmypid();
iarv_rrmdir($site);
mkdir($site, 0777, true);

$configFile = $site . '/config.php';
$writeConfig = function ($overrides = array()) use ($site, $configFile) {
    $raw = array_merge(array(
        'images_base_dir' => $site,
        'cache_dir' => $site . '/cache',
        'log_dir' => $site . '/log',
        'redirect_to_cache' => false,
        'aliases_file' => $site . '/aliases.json',
    ), $overrides);
    file_put_contents($configFile, '<?php return ' . var_export($raw, true) . ';');

    return iar_legacy_config($configFile);
};

$server = array(
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME' => '/iar/index.php',
    'REQUEST_URI' => '/iar/index.php',
    'DOCUMENT_ROOT' => $site,
    'HTTP_ACCEPT' => '',
);
$plan = function ($get, $cfg, $extra = array()) use ($server) {
    return iar_legacy_plan($get, array_merge($server, $extra), $cfg);
};

echo 'PHP ' . PHP_VERSION . ' | GD ' . (extension_loaded('gd') ? 'yes' : 'no') . "\n";

// ---------------------------------------------------------------------------
// 1. Формат версии: дата-размер-ctime, паритет с основным движком не нужен —
//    здесь только движок без зависимостей, но формат обязан быть тем же.
// ---------------------------------------------------------------------------

$cfg = $writeConfig();
$file = $site . '/photo.jpg';
iarv_paint($file, 120, 80, 200, 30, 30);
$stamp = (int) filemtime($file);

iarv_same('100-2048-101', iar_legacy_version(100, 2048, 101), 'версия = дата-размер-ctime');
iarv_same('100-2048', iar_legacy_version(100, 2048), 'без ctime — дата-размер');
iarv_same('100', iar_legacy_version(100), 'без размера — только дата');
iarv_same('0', iar_legacy_version(0, 0, 0), 'инвалидация выключена — нулевая версия');

$stat = iar_legacy_stat($file);
iarv_same($stamp, $stat[0], 'дата оригинала прочитана');
iarv_ok($stat[1] > 0, 'размер оригинала в байтах прочитан');
iarv_same(array(0, 0, 0), iar_legacy_stat($site . '/absent.jpg'), 'нет файла — нулевая версия');

// ---------------------------------------------------------------------------
// 2. Подмена оригинала с сохранением даты: кеш пересобирается сразу.
// ---------------------------------------------------------------------------

$first = $plan(array('name' => 'photo.jpg', 'w' => '60'), $cfg);
iarv_same('miss', iarv_header($first, 'X-Iar-Cache'), 'первый запрос — miss');
iarv_same(array(60, 40), iarv_size(iarv_body($first)), 'вариант по пропорции 3:2');
iarv_ok(strpos(basename($first['file']), '-' . $stat[1] . '-') !== false, 'размер в байтах заложен в имя варианта');

iarv_paint($file, 120, 120, 30, 30, 200);
touch($file, $stamp);
clearstatcache();

$second = $plan(array('name' => 'photo.jpg', 'w' => '60'), $cfg);
iarv_same('miss', iarv_header($second, 'X-Iar-Cache'), 'подмена с той же датой пересобирает кеш');
iarv_same(array(60, 60), iarv_size(iarv_body($second)), 'отдан вариант нового оригинала');
iarv_ok(iarv_header($first, 'ETag') !== iarv_header($second, 'ETag'), 'ETag версии изменился');
iarv_same(1, count(glob($site . '/cache/photo__60x0*')), 'старый вариант удалён точечно');

// Разные размеры актуальной версии живут вместе (srcset не ломается).
$plan(array('name' => 'photo.jpg', 'w' => '30'), $cfg);
iarv_same(2, count(glob($site . '/cache/photo__*')), 'размеры актуальной версии сосуществуют');

// ---------------------------------------------------------------------------
// 3. Браузер: 304 на актуальный ETag, 200 с новым телом после подмены.
// ---------------------------------------------------------------------------

$etag = iarv_header($second, 'ETag');
$again = $plan(array('name' => 'photo.jpg', 'w' => '60'), $cfg, array('HTTP_IF_NONE_MATCH' => $etag));
iarv_same(304, $again['status'], 'актуальный ETag даёт 304');
iarv_same('no-cache', iarv_header($second, 'Cache-Control'), 'вариант через PHP требует перепроверки');

iarv_paint($file, 100, 100, 30, 200, 30);
touch($file, $stamp);
clearstatcache();
$fresh = $plan(array('name' => 'photo.jpg', 'w' => '60'), $cfg, array('HTTP_IF_NONE_MATCH' => $etag));
iarv_same(200, $fresh['status'], 'старый ETag после подмены даёт 200, а не 304');
iarv_ok(iarv_header($fresh, 'ETag') !== $etag, 'браузер получает новый ETag');
iarv_same(array(60, 60), iarv_size(iarv_body($fresh)), 'тело ответа — новая картинка');

// ---------------------------------------------------------------------------
// 4. Редирект на статику: URL версии меняется, immutable не подсунет старое.
// ---------------------------------------------------------------------------

$cfgRedirect = $writeConfig(array('redirect_to_cache' => true));
$beforeUrl = $plan(array('name' => 'photo.jpg', 'w' => '40'), $cfgRedirect);
iarv_paint($file, 90, 90, 90, 90, 90);
touch($file, $stamp);
clearstatcache();
$afterUrl = $plan(array('name' => 'photo.jpg', 'w' => '40'), $cfgRedirect);

iarv_same(302, $afterUrl['status'], 'редирект на статичный вариант');
iarv_same('no-cache', iarv_header($afterUrl, 'Cache-Control'), 'сам редирект не кешируется');
iarv_ok(iarv_header($beforeUrl, 'Location') !== iarv_header($afterUrl, 'Location'), 'URL версии в cache/ изменился');
iarv_ok(is_file($site . ltrim(iarv_header($afterUrl, 'Location'), '/')) || is_file($site . '/cache/' . basename(iarv_header($afterUrl, 'Location'))), 'новый вариант существует');

// ---------------------------------------------------------------------------
// 5. Осознанные режимы: static_mode и cache_invalidation=off версию не проверяют.
// ---------------------------------------------------------------------------

$cfgStatic = $writeConfig(array('static_mode' => true));
$staticFirst = $plan(array('name' => 'photo.jpg', 'w' => '50'), $cfgStatic);
iarv_paint($file, 80, 80, 10, 10, 10);
touch($file, $stamp);
clearstatcache();
$staticSecond = $plan(array('name' => 'photo.jpg', 'w' => '50'), $cfgStatic);
iarv_same('hit', iarv_header($staticSecond, 'X-Iar-Cache'), 'static_mode отдаёт вечный вариант');
iarv_same('public, max-age=31536000, immutable', iarv_header($staticFirst, 'Cache-Control'), 'static_mode помечен immutable');
iarv_ok(strpos(basename($staticSecond['file']), '_0_') !== false, 'в static_mode версия нулевая');

$cfgOff = $writeConfig(array('cache_invalidation' => 'off'));
$off = $plan(array('name' => 'photo.jpg', 'w' => '55'), $cfgOff);
iarv_ok(strpos(basename($off['file']), '_0_') !== false, 'invalidation=off — версия нулевая');

// ---------------------------------------------------------------------------
// 6. Переключатель режима проверки: size | ctime | md5 | off.
// ---------------------------------------------------------------------------

iarv_same('ctime', $cfg['cache_invalidation'], 'режим по умолчанию — дата + размер + ctime');
$cfgAlias = $writeConfig(array('cache_invalidation' => 'mtime'));
iarv_same('ctime', $cfgAlias['cache_invalidation'], 'прежнее значение mtime принято как ctime');
$cfgUnknown = $writeConfig(array('cache_invalidation' => 'sha256'));
iarv_same('ctime', $cfgUnknown['cache_invalidation'], 'неизвестный режим откатывается к ctime');

// size: дата + вес, поле ctime не используется.
$cfgSize = $writeConfig(array('cache_invalidation' => 'size'));
iarv_paint($file, 120, 80, 11, 22, 33);
touch($file, $stamp);
clearstatcache();
$sizeStat = iar_legacy_stat($file, 'size');
iarv_same(0, $sizeStat[2], 'в режиме size поле ctime нулевое');
$sizeMode = $plan(array('name' => 'photo.jpg', 'w' => '65'), $cfgSize);
iarv_ok(
    strpos(basename($sizeMode['file']), '_' . $sizeStat[0] . '-' . $sizeStat[1] . '_') !== false,
    'режим size: в имени дата и вес'
);

// md5: версия — хеш содержимого; ловит перезапись того же веса с той же датой.
$cfgMd5 = $writeConfig(array('cache_invalidation' => 'md5'));
$md5First = $plan(array('name' => 'photo.jpg', 'w' => '70'), $cfgMd5);
iarv_ok(
    strpos(basename($md5First['file']), '_' . md5_file($file) . '_') !== false,
    'режим md5: в имени хеш содержимого'
);
$md5Repeat = $plan(array('name' => 'photo.jpg', 'w' => '70'), $cfgMd5);
iarv_same('hit', iarv_header($md5Repeat, 'X-Iar-Cache'), 'режим md5: повтор того же содержимого — hit');

$bytes = (string) file_get_contents($file);
$sizeBefore = strlen($bytes);
// Меняем байт внутри COM-сегмента JPEG: декодер его игнорирует, поэтому
// картинка остаётся валидной, но содержимое (и md5) меняется. Середина
// файла — это сжатые данные, и правка там ломает декодирование.
$com = strpos($bytes, "\xFF\xFE");
$offset = $com === false ? (int) ($sizeBefore / 2) : $com + 4;
$bytes[$offset] = $bytes[$offset] === 'A' ? 'B' : 'A';
file_put_contents($file, $bytes);
touch($file, $stamp);
clearstatcache();
iarv_same($sizeBefore, (int) filesize($file), 'перезапись сохранила вес файла');
iarv_same($stamp, (int) filemtime($file), 'перезапись сохранила дату файла');

$md5After = $plan(array('name' => 'photo.jpg', 'w' => '70'), $cfgMd5);
iarv_same('miss', iarv_header($md5After, 'X-Iar-Cache'), 'режим md5 ловит смену содержимого при тех же дате и весе');
iarv_ok(iarv_header($md5First, 'ETag') !== iarv_header($md5After, 'ETag'), 'режим md5: ETag изменился');
iarv_same(1, count(glob($site . '/cache/photo__70x0*')), 'режим md5: старый вариант вытеснен');

// ---------------------------------------------------------------------------

iarv_rrmdir($site);

echo "\nPHP " . PHP_VERSION . ': проверок ' . $GLOBALS['iarv_checks'] . ', провалено ' . count($GLOBALS['iarv_failed']) . "\n";
if ($GLOBALS['iarv_failed'] !== array()) {
    echo "ПРОВАЛЕНО\n";
    exit(1);
}
echo "OK\n";
exit(0);
