<?php

/**
 * Панель /health/: PHP 7.0 … 8.4, без Composer и PHPUnit.
 *
 * Запуск: php tests/health.php
 *
 * Проверяет три вещи, которые для панели критичны:
 *   1. вход только по паролю и ничего не раскрывает без него;
 *   2. порядок секций и агрегация веса кеша по родительским папкам;
 *   3. рекомендации соответствуют возможностям окружения.
 *
 * Код намеренно написан на синтаксисе PHP 7.0.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);

require_once $root . '/legacy.php';
require_once $root . '/health/auth.php';
require_once $root . '/health/capabilities.php';
require_once $root . '/health/config_report.php';
require_once $root . '/health/cache_tree.php';
require_once $root . '/health/view.php';

$GLOBALS['iarh_checks'] = 0;
$GLOBALS['iarh_failed'] = array();

function iarh_ok($condition, $label)
{
    $GLOBALS['iarh_checks']++;
    if (!$condition) {
        $GLOBALS['iarh_failed'][] = $label;
        echo 'FAIL: ' . $label . "\n";
    }
}

function iarh_same($expected, $actual, $label)
{
    iarh_ok($expected === $actual, $label . ' (ожидалось ' . var_export($expected, true) . ', получено ' . var_export($actual, true) . ')');
}

function iarh_rrmdir($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? iarh_rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

/** Небольшая картинка: плоская графика, на ней сжатие заметно. */
function iarh_paint($path, $w, $h, $format)
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 250));
    imagefilledrectangle($im, 2, 2, (int) ($w / 2), (int) ($h / 2), imagecolorallocate($im, 30, 90, 200));
    if ($format === 'png') {
        imagepng($im, $path, 6);
    } else {
        imagejpeg($im, $path, 85);
    }
    imagedestroy($im);
}

$site = sys_get_temp_dir() . '/iar_health_' . bin2hex(random_bytes(5));
mkdir($site . '/photos/deep', 0777, true);
mkdir($site . '/img', 0777, true);
mkdir($site . '/iar/cache', 0777, true);
mkdir($site . '/iar/log', 0777, true);

iarh_paint($site . '/photos/hero.jpg', 200, 150, 'jpg');
iarh_paint($site . '/photos/deep/shot.jpg', 120, 90, 'jpg');
iarh_paint($site . '/img/logo.png', 80, 60, 'png');

$configFile = $site . '/iar/config.php';
$writeConfig = function ($extra) use ($configFile, $site) {
    $raw = array_merge(array(
        'images_base_dir' => $site,
        'cache_dir' => $site . '/iar/cache',
        'log_dir' => $site . '/iar/log',
        'aliases_file' => $site . '/iar/aliases.json',
    ), $extra);
    file_put_contents($configFile, '<?php return ' . var_export($raw, true) . ';');

    return $configFile;
};

// ---------------------------------------------------------------------------
// 1. Пароль: пустой = панель выключена, неверный = вход закрыт
// ---------------------------------------------------------------------------

$server = array('REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '203.0.113.7', 'SCRIPT_NAME' => '/iar/health/index.php');

$cfg = iar_legacy_config($writeConfig(array()));
iarh_same('', $cfg['health_password'], 'по умолчанию пароль панели пуст');
$gate = iar_health_gate($cfg, $server, array());
iarh_same('disabled', $gate['state'], 'без пароля панель выключена');

$cfg = iar_legacy_config($writeConfig(array('health_password' => 'dlinnyi-parol-123')));
$gate = iar_health_gate($cfg, $server, array());
iarh_same('login', $gate['state'], 'с паролем показывается форма входа');

$token = iar_health_token();
iarh_ok(strlen($token) >= 32, 'в сессии есть CSRF-токен');

$gate = iar_health_gate($cfg, $server, array('password' => 'dlinnyi-parol-123'));
iarh_same('login', $gate['state'], 'без токена форма не принимается');

$gate = iar_health_gate($cfg, $server, array('password' => 'never', 'token' => $token));
iarh_same('login', $gate['state'], 'неверный пароль отклонён');
iarh_same('Неверный пароль.', $gate['message'], 'сообщение о неверном пароле');

$token = iar_health_token();
$gate = iar_health_gate($cfg, $server, array('password' => 'dlinnyi-parol-123', 'token' => $token));
iarh_same('ok', $gate['state'], 'верный пароль открывает панель');

$gate = iar_health_gate($cfg, $server, array());
iarh_same('ok', $gate['state'], 'сессия держит вход без повторного пароля');

// Смена пароля в конфиге немедленно закрывает открытые сессии.
$cfgChanged = iar_legacy_config($writeConfig(array('health_password' => 'drugoi-parol-456')));
$gate = iar_health_gate($cfgChanged, $server, array());
iarh_same('login', $gate['state'], 'смена пароля разлогинивает');

$gate = iar_health_gate($cfgChanged, $server, array('password' => 'drugoi-parol-456', 'token' => iar_health_token()));
iarh_same('ok', $gate['state'], 'новый пароль принимается');
$gate = iar_health_gate($cfgChanged, $server, array('action' => 'logout', 'token' => iar_health_token()));
iarh_same('login', $gate['state'], 'выход закрывает панель');
$gate = iar_health_gate($cfgChanged, $server, array());
iarh_same('login', $gate['state'], 'после выхода вход снова требуется');

// Перебор: пять ошибок подряд закрывают вход на минуту.
$cfgThrottle = iar_legacy_config($writeConfig(array('health_password' => 'parol-dlya-perebora')));
for ($i = 0; $i < 5; $i++) {
    iar_health_throttle_fail($cfgThrottle, '198.51.100.5');
}
$wait = iar_health_throttle_check($cfgThrottle, '198.51.100.5');
iarh_ok($wait > 0 && $wait <= 60, 'после пяти ошибок вход приостановлен');
iarh_same(0, iar_health_throttle_check($cfgThrottle, '192.0.2.1'), 'другой адрес не заблокирован');
iar_health_throttle_reset($cfgThrottle, '198.51.100.5');
iarh_same(0, iar_health_throttle_check($cfgThrottle, '198.51.100.5'), 'успешный вход снимает блокировку');

// ---------------------------------------------------------------------------
// 2. Секция 1: возможности и рекомендации
// ---------------------------------------------------------------------------

$cfg = iar_legacy_config($writeConfig(array('health_password' => 'x', 'png_optimize' => false)));
$caps = iar_health_capabilities($cfg);

iarh_same('Среда выполнения', $caps['groups'][0]['title'], 'первая группа — среда выполнения');
iarh_ok(count($caps['groups']) >= 4, 'групп возможностей не меньше четырёх');

$names = array();
foreach ($caps['formats'] as $format) {
    $names[] = $format['name'];
}
iarh_same(array('JPEG', 'PNG', 'GIF', 'WebP', 'AVIF', 'SVG → растр'), $names, 'список форматов полный');

$rec = array();
foreach ($caps['recommend'] as $row) {
    $rec[$row['key']] = $row;
}
iarh_ok(isset($rec['strip_metadata'], $rec['png_optimize'], $rec['jpeg_progressive'], $rec['lossless']), 'ключевые рекомендации на месте');
iarh_same("'strip_metadata' => true,", $rec['strip_metadata']['line'], 'рекомендация — готовая строка конфига');
iarh_same('ok', $rec['strip_metadata']['status'], 'уже включённый параметр помечен как ок');
iarh_same('warn', $rec['png_optimize']['status'], 'выключенная перепаковка помечена как внимание');
iarh_same(extension_loaded('zlib'), $rec['png_optimize']['value'], 'перепаковка рекомендуется только при наличии zlib');
iarh_same(false, $rec['lossless']['value'], 'lossless по умолчанию не рекомендуется: вес фото растёт');
iarh_ok(!isset($rec['avif_quality']) || function_exists('imageavif'), 'AVIF рекомендуется только при наличии энкодера');

// ---------------------------------------------------------------------------
// 3. Секция 2: конфиг
// ---------------------------------------------------------------------------

file_put_contents($site . '/iar/config.local.php', '<?php return array("jpeg_quality" => 61, "opечатка_ключа" => 1);');
$cfg = iar_legacy_config($configFile);
$raw = iar_health_raw_config($configFile);
$report = iar_health_config_report($cfg, $raw);

iarh_same(61, $cfg['jpeg_quality'], 'config.local.php учитывается');
$found = null;
foreach ($report['groups'] as $group) {
    foreach ($group['rows'] as $row) {
        if ($row['key'] === 'jpeg_quality') {
            $found = $row;
        }
    }
}
iarh_ok($found !== null && $found['overridden'] === true, 'явно заданный параметр помечен');
iarh_ok(count($report['unknown']) === 1, 'нераспознанный ключ показан отдельно');
iarh_ok($report['fingerprint'] !== '', 'отпечаток настроек показан');

$passwordShown = false;
foreach ($report['groups'] as $group) {
    foreach ($group['rows'] as $row) {
        if ($row['key'] === 'health_password' && strpos((string) $row['value'], 'x') === 0) {
            $passwordShown = true;
        }
    }
}
iarh_ok(!$passwordShown, 'значение пароля не показывается');
unlink($site . '/iar/config.local.php');

// ---------------------------------------------------------------------------
// 4. Секция 3: дерево кеша с агрегацией по папкам
// ---------------------------------------------------------------------------

$cfg = iar_legacy_config($writeConfig(array('health_password' => 'x')));
$fingerprint = iar_legacy_fingerprint($cfg);

/** Кладёт в кеш вариант так же, как это делает обработчик. */
function iarh_variant($site, $relative, $size, $fingerprint, $repeat = 1)
{
    $abs = $site . '/' . $relative;
    $stat = stat($abs);
    $name = pathinfo($abs, PATHINFO_FILENAME);
    $ext = pathinfo($abs, PATHINFO_EXTENSION);
    $key = $name . '__' . $size . '__' . md5($relative) . '_'
        . $stat['mtime'] . '-' . $stat['size'] . '-' . $stat['ctime'] . $fingerprint;
    $data = str_repeat((string) file_get_contents($abs), $repeat);
    file_put_contents($site . '/iar/cache/' . $key . '.' . $ext, $data);

    return strlen($data);
}

$heroBytes = iarh_variant($site, 'photos/hero.jpg', '800x600', $fingerprint, 3);
$heroBytes += iarh_variant($site, 'photos/hero.jpg', '320x240', $fingerprint, 1);
$deepBytes = iarh_variant($site, 'photos/deep/shot.jpg', '200x150', $fingerprint, 2);
$logoBytes = iarh_variant($site, 'img/logo.png', '64x64', $fingerprint, 1);
$orphanBytes = 4096;
file_put_contents($site . '/iar/cache/gone__100x100__' . md5('photos/gone.jpg') . '_1-2-3' . $fingerprint . '.jpg', str_repeat('x', $orphanBytes));
file_put_contents($site . '/iar/cache/.hidden', 'ignored');
file_put_contents($site . '/iar/cache/some.lock', 'ignored');

$data = iar_health_cache_tree($cfg);
$totals = $data['totals'];
$expected = $heroBytes + $deepBytes + $logoBytes + $orphanBytes;

iarh_same(5, $totals['files'], 'посчитаны только варианты кеша, без служебных файлов');
iarh_same($expected, $totals['bytes'], 'общий объём кеша');
iarh_same(1, $totals['orphan_files'], 'кеш без оригинала распознан');
iarh_same($orphanBytes, $totals['orphan_bytes'], 'объём кеша без оригинала');
iarh_same($expected, $data['tree']['bytes'], 'корень дерева равен всему кешу');
iarh_same(5, $data['tree']['files'], 'корень дерева считает все файлы');

$children = $data['tree']['children'];
$photos = $children['photos'];
iarh_same($heroBytes + $deepBytes, $photos['bytes'], 'папка агрегирует вес вложенных файлов');
iarh_same(3, $photos['files'], 'папка агрегирует число вариантов');
iarh_same($deepBytes, $photos['children']['deep']['bytes'], 'вложенная папка агрегирует свой вес');
iarh_same($deepBytes, $photos['children']['deep']['children']['shot.jpg']['bytes'], 'лист равен весу своих вариантов');
iarh_same($heroBytes, $photos['children']['hero.jpg']['bytes'], 'вес второго оригинала');
iarh_same($logoBytes, $children['img']['children']['logo.png']['bytes'], 'вес PNG-оригинала');
iarh_same($orphanBytes, $children['оригинал удалён']['bytes'], 'узел удалённых оригиналов');

$keys = array_keys($children);
iarh_same('photos', $keys[0], 'самая тяжёлая папка идёт первой');
iarh_ok($data['scan']['writable'], 'каталог кеша доступен на запись');
iarh_same(3, $data['scan']['originals'], 'обход нашёл ровно оригиналы: кеш и логи в список не попали');
iarh_same(false, $data['limits']['cache_truncated'], 'лимит файлов не достигнут');

// Лимит обхода: цифры обязаны быть помечены как неполные.
$limited = iar_health_cache_tree($cfg, 1, 2);
iarh_same(true, $limited['limits']['originals_truncated'], 'лимит оригиналов срабатывает');
iarh_same(true, $limited['limits']['cache_truncated'], 'лимит файлов кеша срабатывает');
iarh_same(2, $limited['totals']['files'], 'учтено не больше лимита файлов');

// Разбор имени кеш-файла.
iarh_same(md5('photos/hero.jpg'), iar_health_cache_hash('hero__800x600__' . md5('photos/hero.jpg') . '_1-2-3_fp.jpg'), 'хеш пути извлечён из имени');
iarh_same(null, iar_health_cache_hash('мусор.jpg'), 'имя без хеша не разобрано');
iarh_same(null, iar_health_cache_hash('a__b__не хеш.jpg'), 'невалидный хеш не принят');

// Форматирование веса.
iarh_same('512 Б', iar_health_bytes(512), 'байты');
iarh_same('1.00 КБ', iar_health_bytes(1024), 'килобайты');
iarh_same('1.50 МБ', iar_health_bytes(1572864), 'мегабайты');

// ---------------------------------------------------------------------------
// 5. Оформление: порядок секций, подпись, отсутствие скруглений
// ---------------------------------------------------------------------------

ob_start();
iar_health_open('IAR · диагностика', 'legacy', true);
iar_health_render_capabilities($caps);
iar_health_render_config(iar_health_config_report($cfg, iar_health_raw_config($configFile)));
iar_health_render_cache($data);
iar_health_close();
$html = (string) ob_get_clean();

$sections = array();
preg_match_all('/<span class="num">(\d)\.<\/span> ([^<]+)/u', $html, $sections, PREG_SET_ORDER);
$order = array();
foreach ($sections as $section) {
    $order[] = $section[1] . '. ' . $section[2];
}
iarh_same(array(
    '1. Библиотеки и режимы PHP',
    '2. Параметры конфигурации',
    '3. Объём кеша по оригинальным путям',
), $order, 'порядок секций задан продуктом');

iarh_ok(strpos($html, 'адаптивная система ресайза и конвертации изображений управления кешем браузера') !== false, 'подпись продукта дословно');
iarh_ok(strpos($html, 'aria-label="IAR"') !== false, 'логотип IAR на странице');
iarh_ok(strpos($html, 'border-radius: 0 !important') !== false, 'скругления запрещены в CSS');
iarh_ok(preg_match('/border-radius:\s*[1-9]/', $html) !== 1, 'нет ни одного ненулевого скругления');
iarh_ok(strpos($html, '<script') === false, 'на странице нет скриптов');
iarh_ok(strpos($html, 'http://') === false && strpos($html, 'https://') === false, 'нет внешних ресурсов');
iarh_ok(strpos($html, 'name="password"') === false, 'пароль не выводится в открытой панели');
iarh_ok(strpos($html, 'hero.jpg') !== false && strpos($html, 'deep/') !== false, 'дерево показывает оригинальные пути');

ob_start();
iar_health_render_login('Неверный пароль.');
$login = (string) ob_get_clean();
iarh_ok(strpos($login, 'type="password"') !== false, 'форма входа содержит поле пароля');
iarh_ok(strpos($login, 'name="login"') === false && strpos($login, 'name="user"') === false, 'логина в форме нет');
iarh_ok(strpos($login, 'Неверный пароль.') !== false, 'ошибка показана');

ob_start();
iar_health_render_disabled();
$disabled = (string) ob_get_clean();
iarh_ok(strpos($disabled, 'Панель выключена') !== false, 'выключенное состояние объяснено');
iarh_ok(strpos($disabled, 'health_password') !== false, 'показано, какой ключ задать');

// ---------------------------------------------------------------------------

iarh_rrmdir($site);

echo "\nPHP " . PHP_VERSION . ': проверок ' . $GLOBALS['iarh_checks'] . ', провалено ' . count($GLOBALS['iarh_failed']) . "\n";
if ($GLOBALS['iarh_failed'] !== array()) {
    echo "ПРОВАЛЕНО\n";
    exit(1);
}
echo "OK\n";
exit(0);
