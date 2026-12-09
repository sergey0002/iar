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
require_once $root . '/health/scanner.php';
require_once $root . '/health/batch.php';
require_once $root . '/api.php';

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
// 6. Пакетный движок: бюджеты, шарды, токен, CSP
// ---------------------------------------------------------------------------

iarh_same(64 * 1024 * 1024, iar_health_parse_size('64M'), 'разбор memory_limit с суффиксом M');
iarh_same(512 * 1024, iar_health_parse_size('512K'), 'разбор memory_limit с суффиксом K');
iarh_same(256 * 1024 * 1024, iar_health_parse_size('-1'), 'memory_limit=-1 даёт ориентир 256 МБ');

$bj = iar_health_batch_budgets(10, 128 * 1024 * 1024);
iarh_same(1.5, $bj['t_target'], 'целевой бюджет времени ограничен 1.5 с');
iarh_same(3.5, $bj['t_hard'], 'жёсткий бюджет времени ограничен 3.5 с');
iarh_same((int) (128 * 1024 * 1024 * 0.60), $bj['m_soft'], 'мягкий порог памяти — 60 %');
iarh_same((int) (128 * 1024 * 1024 * 0.75), $bj['m_hard'], 'жёсткий порог памяти — 75 %');

iarh_same(2, iar_health_shard_bits(32 * 1024 * 1024), 'меньше 64M — 64 бакета');
iarh_same(1, iar_health_shard_bits(128 * 1024 * 1024), '64M и больше — 16 бакетов');
iarh_same('a', iar_health_shard_key(str_repeat('ab', 16), 1), 'ключ бакета 16ш');
iarh_same('ab', iar_health_shard_key(str_repeat('ab', 16), 2), 'ключ бакета 64ш');

$csp = iar_health_csp('abc123');
iarh_ok(strpos($csp, "default-src 'none'") !== false, 'CSP: всё запрещено по умолчанию');
iarh_ok(strpos($csp, "script-src 'nonce-abc123'") !== false, 'CSP: скрипт только по nonce');
iarh_ok(strpos($csp, "connect-src 'self'") !== false, 'CSP: AJAX только на свой origin');
iarh_ok(strpos($csp, "frame-ancestors 'none'") !== false, 'CSP: запрет встраивания');

iarh_same(false, iar_health_token_ok(array()), 'без токена — отказ');
iarh_same(true, iar_health_token_ok(array('token' => iar_health_token())), 'верный токен принят');
iarh_same(false, iar_health_token_ok(array('token' => 'not-the-token')), 'чужой токен отклонён');

// ---------------------------------------------------------------------------
// 7. Пакетное сканирование: задача, чекпоинты, снимок, HTML секции 3
// ---------------------------------------------------------------------------

// Фикстура: один устаревший вариант hero (не совпадает версия) + уже
// существующие из блока 4: 4 актуальных, 1 сирота, служебные .hidden/.lock.
$staleName = 'stale__100x100__' . md5('photos/hero.jpg') . '_0-0-0' . $fingerprint . '.jpg';
file_put_contents($site . '/iar/cache/' . $staleName, str_repeat('y', 512));

$cfgBatch = iar_legacy_config($writeConfig(array('health_password' => 'x')));
$started = iar_health_job_start($cfgBatch, 'scan');
iarh_ok(isset($started['state']), 'scan: задача стартовала');
$jobId = $started['state']['job_id'];
$seen = array();
$prevPct = -1.0;
$mono = true;
$doneTick = null;
for ($i = 0; $i < 300; $i++) {
    $tick = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 3));
    if (isset($tick['error'])) {
        iarh_ok(false, 'scan: тик без ошибки (получено ' . $tick['error'] . ')');
        break;
    }
    $st = $tick['state'];
    $seen[$st['phase']] = true;
    $p = iar_health_job_progress($st);
    if ($p[0] + 0.001 < $prevPct) {
        $mono = false;
    }
    $prevPct = $p[0];
    if (!empty($st['done'])) {
        $doneTick = $tick;
        break;
    }
}
iarh_ok($doneTick !== null, 'scan: задача дошла до конца');
iarh_ok(isset($seen['scan_originals'], $seen['list_cache'], $seen['process_buckets'], $seen['finalize']),
    'scan: все четыре фазы пройдены поэтапно (пачка 3)');
iarh_ok($mono, 'scan: прогресс не убывает');

$t = $doneTick['state']['totals'];
iarh_same(6, $t['checked_files'], 'scan: проверены все 6 файлов кеша');
iarh_same(4, $t['valid_files'], 'scan: актуальных 4');
iarh_same(1, $t['orphan_files'], 'scan: сирота 1');
iarh_same(1, $t['stale_source_files'], 'scan: устаревший по версии 1');
iarh_same(0, $t['stale_config_files'], 'scan: устаревших по конфигу нет');
iarh_same(3, $t['originals'], 'scan: оригиналов 3');
iarh_same(0, $t['deleted_files'], 'scan ничего не удаляет');

$snap = iar_health_snapshot_load($cfgBatch);
iarh_ok($snap !== null, 'scan: снимок записан');
iarh_same(1, $snap['schema'], 'снимок: schema 1');
iarh_same(6, $snap['totals']['checked_files'], 'снимок: проверенные файлы');
iarh_same(1, $snap['totals']['orphan_files'], 'снимок: сироты');
iarh_same(1, $snap['totals']['stale_source_files'], 'снимок: устаревшие');
iarh_same(3, $snap['scan']['originals'], 'снимок: оригиналы');
iarh_ok(isset($snap['by_extension_cache']['jpg']), 'снимок: аналитика по форматам');
iarh_ok($snap['multipliers']['variants_per_original'] > 0, 'снимок: множитель вариантов');

$view = iar_health_snapshot_view($snap);
ob_start();
iar_health_render_cache($view);
$html = (string) ob_get_clean();

iarh_ok(strpos($html, 'Сканировать кеш') !== false, 'HTML: кнопка сканирования');
iarh_ok(strpos($html, 'data-init=') !== false, 'HTML: состояние выгружено для JS');
iarh_ok(strpos($html, 'Потенциал очистки') !== false, 'HTML: потенциал очистки');
iarh_ok(strpos($html, 'Возраст оригиналов') !== false, 'HTML: бакеты дат');
iarh_ok(strpos($html, 'Топ профилей размеров') !== false, 'HTML: профили размеров');
iarh_ok(strpos($html, 'Самые тяжёлые папки') !== false, 'HTML: топ раздутых папок');
iarh_ok(strpos($html, 'Рекомендации') !== false, 'HTML: рекомендации');
iarh_ok(strpos($html, '<details') !== false, 'HTML: папки дерева сворачиваются');
iarh_ok(strpos($html, 'hero.jpg') !== false, 'HTML: оригиналы в дереве');
iarh_ok(strpos($html, '<script') === false, 'HTML: без nonce скриптов нет');
iarh_ok(strpos($html, 'http://') === false && strpos($html, 'https://') === false,
    'HTML: без внешних ресурсов');

$inner = iar_health_section3_html($cfgBatch);
iarh_ok(strpos($inner, 'id="sec3"') === false, 'AJAX-фрагмент done без вложенной обёртки');
iarh_ok(strpos($inner, 'Дерево') !== false, 'AJAX-фрагмент содержит дерево');

// Скрипт выводится только с nonce и только для авторизованной страницы.
iar_health_set_nonce('TESTNONCE123');
ob_start();
iar_health_open('T', 'legacy', true);
iar_health_close();
$withNonce = (string) ob_get_clean();
iarh_ok(strpos($withNonce, '<script nonce="TESTNONCE123">') !== false, 'скрипт выводится с nonce');
ob_start();
iar_health_open('T', 'legacy', false);
iar_health_close();
$noAuth = (string) ob_get_clean();
iarh_ok(strpos($noAuth, '<script') === false, 'страница без авторизации без скриптов');
iar_health_set_nonce('');

// ---------------------------------------------------------------------------
// 8. Пауза, продолжение, отмена
// ---------------------------------------------------------------------------

$started = iar_health_job_start($cfgBatch, 'scan', true);
$jobId = $started['state']['job_id'];
iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));

$resp = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_pause', 'job_id' => $jobId, 'pause' => '1'));
iarh_ok($resp['status'] === 200 || $resp['status'] === 202, 'пауза принимается');

$tick = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));
iarh_same('pause', isset($tick['stopped']) ? $tick['stopped'] : null, 'тик видит паузу');
iarh_same('paused', $tick['state']['status'], 'статус задачи — paused');

$resp = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_pause', 'job_id' => $jobId, 'pause' => '0'));
iarh_same('running', $resp['body']['job']['status'], 'resume возвращает running');
$beforePhase = $tick['state']['phase'];
$beforeOffset = $tick['state']['cursor']['dirs_offset'];
$tick2 = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));
iarh_ok(isset($tick2['state']), 'после resume тик выполняется');
$moved = $tick2['state']['phase'] !== $beforePhase
    || $tick2['state']['cursor']['dirs_offset'] !== $beforeOffset
    || !empty($tick2['state']['done']);
iarh_ok($moved, 'работа продолжилась с места остановки');

touch(iar_health_flag_file($cfgBatch, 'cancel.flag'));
$tick3 = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));
iarh_same(true, isset($tick3['cancelled']) ? $tick3['cancelled'] : false, 'отмена по флагу');
iarh_same(false, is_file(iar_health_job_dir($cfgBatch) . '/state.json'),
    'папка задачи удалена после отмены');

// ---------------------------------------------------------------------------
// 9. AJAX-контракт диспетчера
// ---------------------------------------------------------------------------

$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'bogus'));
iarh_same(400, $r['status'], 'неизвестное действие — 400');
iarh_same('bad_action', $r['body']['error'], 'код ошибки bad_action');

$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_start', 'mode' => 'hack'));
iarh_same(400, $r['status'], 'неверный режим — 400');
iarh_same('bad_mode', $r['body']['error'], 'код ошибки bad_mode');

$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_tick', 'job_id' => 'deadbeef'));
iarh_same(409, $r['status'], 'тик без задачи — 409');
iarh_same('no_job', $r['body']['error'], 'код ошибки no_job');

$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_status'));
iarh_same(200, $r['status'], 'статус задачи — 200');
iarh_same(true, $r['body']['ok'], 'статус: ok');
iarh_same(null, $r['body']['job'], 'без задачи — job null');
iarh_same(true, $r['body']['snapshot']['has'], 'статус: снимок на месте');

$r1 = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_start', 'mode' => 'scan'));
iarh_same(200, $r1['status'], 'первый старт — 200');
$r2 = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_start', 'mode' => 'scan'));
iarh_same(409, $r2['status'], 'второй старт — busy');
iarh_same('busy', $r2['body']['error'], 'код ошибки busy');
$r3 = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_cancel', 'job_id' => $r1['body']['job']['id']));
iarh_same(200, $r3['status'], 'отмена через диспетчер — 200');

// ---------------------------------------------------------------------------
// 10. Очистка: только неактуальные, актуальные остаются
// ---------------------------------------------------------------------------

$started = iar_health_job_start($cfgBatch, 'clean_invalid', true);
$jobId = $started['state']['job_id'];
$cleanDone = null;
for ($i = 0; $i < 300; $i++) {
    $tick = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 3));
    if (isset($tick['error'])) {
        iarh_ok(false, 'clean: тик без ошибки');
        break;
    }
    if (!empty($tick['state']['done'])) {
        $cleanDone = $tick;
        break;
    }
}
iarh_ok($cleanDone !== null, 'clean_invalid: задача завершилась');
$t = $cleanDone['state']['totals'];
iarh_same(2, $t['deleted_files'], 'clean: удалены ровно сирота и устаревший');
iarh_same(0, $t['failed_deletes'], 'clean: без ошибок удаления');
iarh_same(4, $t['valid_files'], 'clean: актуальные не тронуты');
iarh_same(false, is_file($site . '/iar/cache/' . $staleName), 'устаревший файл удалён с диска');
$left = array_diff(scandir($site . '/iar/cache'), array('.', '..'));
$leftReal = array();
foreach ($left as $entry) {
    if ($entry !== '.hidden' && $entry !== 'some.lock') {
        $leftReal[] = $entry;
    }
}
iarh_same(4, count($leftReal), 'на диске остались 4 актуальных варианта');

// ---------------------------------------------------------------------------
// 11. Полная очистка: кеш пуст, служебные файлы целы, оригиналы в снимке
// ---------------------------------------------------------------------------

$started = iar_health_job_start($cfgBatch, 'wipe', true);
$jobId = $started['state']['job_id'];
$wipeDone = null;
for ($i = 0; $i < 300; $i++) {
    $tick = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 3));
    if (isset($tick['error'])) {
        iarh_ok(false, 'wipe: тик без ошибки');
        break;
    }
    if (!empty($tick['state']['done'])) {
        $wipeDone = $tick;
        break;
    }
}
iarh_ok($wipeDone !== null, 'wipe: задача завершилась');
$entries = array_values(array_diff(scandir($site . '/iar/cache'), array('.', '..')));
sort($entries);
iarh_same(array('.hidden', 'some.lock'), $entries, 'после wipe остались только служебные файлы');

$snap = iar_health_snapshot_load($cfgBatch);
iarh_same('wipe', $snap['mode'], 'снимок после wipe: режим wipe');
iarh_same(0, $snap['totals']['files'], 'снимок после wipe: дерево пусто');
iarh_same(3, $snap['scan']['originals'], 'снимок после wipe: учёт оригиналов сохранён');

// ---------------------------------------------------------------------------
// 12. §11.2–11.3: точная строка CSP и nonce-рендер
// ---------------------------------------------------------------------------

iarh_same(
    "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-XYZ';"
    . " connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    iar_health_csp('XYZ'),
    'CSP — точная строка протокола с подставленным nonce'
);

iar_health_set_nonce('testnonce');
ob_start();
iar_health_open('T', 'legacy', true);
iar_health_close();
$nonceHtml = (string) ob_get_clean();
iarh_same(1, substr_count($nonceHtml, '<script'), 'ровно один скрипт на странице');
iarh_ok(strpos($nonceHtml, '<script nonce="testnonce">') !== false, 'скрипт подписан nonce');
iarh_ok(strpos($nonceHtml, '<script src') === false, 'скрипта с внешним src нет');
$stripped = preg_replace('/<script.*?<\/script>/s', '', $nonceHtml);
iarh_ok(preg_match('/\son[a-z]+\s*=/i', $stripped) !== 1, 'инлайн-обработчиков событий нет');
iarh_ok(strpos($stripped, 'http://') === false && strpos($stripped, 'https://') === false,
    'в nonce-рендере нет внешних ресурсов');
iar_health_set_nonce('');
ob_start();
iar_health_open('T', 'legacy', true);
iar_health_close();
$afterReset = (string) ob_get_clean();
iarh_ok(strpos($afterReset, '<script') === false, 'после сброса nonce скриптов нет');

// ---------------------------------------------------------------------------
// 13. §11.4: парсер имён кеш-файлов
// ---------------------------------------------------------------------------

$p = iar_health_cache_parse('hero__800x600__' . md5('photos/hero.jpg') . '_1700000000-123-1700000100_4accfe70.jpg');
iarh_ok($p !== null, 'ctime-имя разобрано');
iarh_same(md5('photos/hero.jpg'), $p['hash'], 'хеш извлечён');
iarh_same('1700000000-123-1700000100', $p['version'], 'версия ctime');
iarh_same('_4accfe70', $p['fp'], 'fp с ведущим подчёркиванием');
iarh_same('800x600', $p['spec'], 'спека после последнего __');
iarh_same('jpg', $p['ext'], 'расширение');

$p = iar_health_cache_parse('hero__800x600__' . md5('photos/hero.jpg') . '_1700000000-123.jpg');
iarh_ok($p !== null && $p['fp'] === '', 'имя без fp разобрано');

$p = iar_health_cache_parse('hero__800x600__' . md5('photos/hero.jpg') . '_' . str_repeat('ab', 16) . '.jpg');
iarh_ok($p !== null && $p['version'] === str_repeat('ab', 16), 'версия md5 (32 hex)');

$p = iar_health_cache_parse('my__photo__800x600__' . md5('x') . '_1700000000-123.jpg');
iarh_ok($p !== null, '__ в basename не ломает парсер');
iarh_same('800x600', $p['spec'], 'спека взята после последнего __');

$p = iar_health_cache_parse('hero__100x100_m-cover-g-top__' . md5('x') . '_1700000000-123.jpg');
iarh_ok($p !== null && $p['spec'] === '100x100_m-cover-g-top', 'crop и режимы в спеке');
iarh_same('100x100', $p['profile'], 'профиль WxH из спеки');

iarh_same(null, iar_health_cache_parse('garbage.jpg'), 'мусор → null (malformed)');
iarh_same(null, iar_health_cache_parse('a__b__не хеш.jpg'), 'невалидный хеш → null');
iarh_ok(iar_health_is_temp_name('iar_ABC123') === true, 'temp-имя распознано');
iarh_ok(iar_health_is_temp_name('iar_AB') === false, 'короткое temp-имя отклонено');
iarh_ok(iar_health_is_temp_name('keep.jpg') === false, 'обычное имя — не temp');

// ---------------------------------------------------------------------------
// 14. §11.5–11.6: классификация категорий и раздельная очистка
// ---------------------------------------------------------------------------

$cls = sys_get_temp_dir() . '/iar_cls_' . bin2hex(random_bytes(4));
mkdir($cls . '/photos', 0777, true);
mkdir($cls . '/cache', 0777, true);
file_put_contents($cls . '/photos/a.jpg', 'AAA');
$clsCfgFile = $cls . '/config.php';
file_put_contents($clsCfgFile, '<?php return ' . var_export(array(
    'images_base_dir' => $cls,
    'cache_dir' => $cls . '/cache',
    'log_dir' => $cls . '/log',
    'health_password' => 'x',
), true) . ';');
$clsCfg = iar_legacy_config($clsCfgFile);
$clsFp = iar_legacy_fingerprint($clsCfg);
$aStat = stat($cls . '/photos/a.jpg');
$aVer = $aStat['mtime'] . '-' . $aStat['size'] . '-' . $aStat['ctime'];
$aHash = md5('photos/a.jpg');

// $clsFp уже содержит ведущее «_» — в имени файла дописываем его без «_».
file_put_contents($cls . '/cache/a__800x600__' . $aHash . '_' . $aVer . $clsFp . '.jpg', 'VALID');
file_put_contents($cls . '/cache/gone__800x600__' . md5('photos/gone.jpg') . '_' . $aVer . $clsFp . '.jpg', 'ORPH');
file_put_contents($cls . '/cache/a__800x600__' . $aHash . '_1700000000-0-0' . $clsFp . '.jpg', 'STALESRC');
file_put_contents($cls . '/cache/a__800x600__' . $aHash . '_' . $aVer . '_deadbeef.jpg', 'STALECFG');
file_put_contents($cls . '/cache/iar_ABC123', 'TMP');
touch($cls . '/cache/iar_ABC123', time() - 1800);
file_put_contents($cls . '/cache/iar_FRESH1', 'FRESH');
file_put_contents($cls . '/cache/garbage file.jpg', 'JUNK');
file_put_contents($cls . '/cache/.gitkeep', '');
file_put_contents($cls . '/cache/.deadbeefdeadbeefdeadbeefdeadbeef.lock', '');

$clsRun = function ($mode) use ($clsCfg) {
    $started = iar_health_job_start($clsCfg, $mode, true);
    if (!isset($started['state'])) {
        return null;
    }
    $id = $started['state']['job_id'];
    for ($i = 0; $i < 300; $i++) {
        $tick = iar_health_job_tick($clsCfg, $id, array('batch_size' => 3));
        if (isset($tick['error'])) {
            return null;
        }
        if (!empty($tick['state']['done'])) {
            return $tick['state'];
        }
    }

    return null;
};

$clsHas = function ($name) use ($cls) {
    return is_file($cls . '/cache/' . $name);
};

// Сначала полный scan — точные счётчики категорий.
$st = $clsRun('scan');
iarh_ok($st !== null, 'классификация: scan завершился');
$t = $st['totals'];
iarh_same(6, $t['checked_files'], 'классификация: свежий temp не считается (6 из 7)');
iarh_same(1, $t['valid_files'], 'классификация: valid 1');
iarh_same(1, $t['orphan_files'], 'классификация: orphan 1');
iarh_same(1, $t['stale_source_files'], 'классификация: stale_source 1');
iarh_same(1, $t['stale_config_files'], 'классификация: stale_config 1');
iarh_same(1, $t['stale_temp_files'], 'классификация: stale_temp 1');
iarh_same(1, $t['malformed_files'], 'классификация: malformed 1');
iarh_same(0, $t['deleted_files'], 'scan ничего не удаляет');

// Раздельная очистка: только сироты.
$st = $clsRun('clean_orphans');
iarh_ok($st !== null, 'clean_orphans завершился');
iarh_same(1, $st['totals']['deleted_files'], 'clean_orphans: удалена ровно сирота');
iarh_same(false, $clsHas('gone__800x600__' . md5('photos/gone.jpg') . '_' . $aVer . $clsFp . '.jpg'),
    'файл-сирота удалён');
iarh_same(true, $clsHas('a__800x600__' . $aHash . '_1700000000-0-0' . $clsFp . '.jpg'), 'stale_source остался');
iarh_same(true, $clsHas('a__800x600__' . $aHash . '_' . $aVer . '_deadbeef.jpg'), 'stale_config остался');
iarh_same(true, $clsHas('.gitkeep'), '.gitkeep не тронут');
iarh_same(true, $clsHas('.deadbeefdeadbeefdeadbeefdeadbeef.lock'), 'лок не тронут');

// Раздельная очистка: только устаревшие версии (оригинал/конфиг).
$st = $clsRun('clean_stale');
iarh_ok($st !== null, 'clean_stale завершился');
iarh_same(2, $st['totals']['deleted_files'], 'clean_stale: stale_source + stale_config');
iarh_same(false, $clsHas('a__800x600__' . $aHash . '_1700000000-0-0' . $clsFp . '.jpg'), 'stale_source удалён');
iarh_same(false, $clsHas('a__800x600__' . $aHash . '_' . $aVer . '_deadbeef.jpg'), 'stale_config удалён');
iarh_same(true, $clsHas('a__800x600__' . $aHash . '_' . $aVer . $clsFp . '.jpg'), 'valid остался');
iarh_same(true, $clsHas('iar_ABC123'), 'temp не входит в clean_stale');
iarh_same(true, $clsHas('garbage file.jpg'), 'malformed не входит в clean_stale');

// Остальное — только в clean_invalid.
$st = $clsRun('clean_invalid');
iarh_ok($st !== null, 'clean_invalid завершился');
iarh_same(2, $st['totals']['deleted_files'], 'clean_invalid: temp + malformed');
iarh_same(false, $clsHas('iar_ABC123'), 'stale_temp удалён');
iarh_same(false, $clsHas('garbage file.jpg'), 'malformed удалён');
iarh_same(true, $clsHas('a__800x600__' . $aHash . '_' . $aVer . $clsFp . '.jpg'), 'valid пережил очистку');
iarh_same(true, $clsHas('iar_FRESH1'), 'свежий temp не удалён');
iarh_same(true, $clsHas('.gitkeep'), '.gitkeep пережил очистку');
iarh_same(true, $clsHas('.deadbeefdeadbeefdeadbeefdeadbeef.lock'), 'лок пережил очистку');

// ---------------------------------------------------------------------------
// 15. §11.7: wipe на той же фикстуре
// ---------------------------------------------------------------------------

$st = $clsRun('wipe');
iarh_ok($st !== null, 'wipe завершился');
$clsLeft = array_values(array_diff(scandir($cls . '/cache'), array('.', '..')));
sort($clsLeft);
iarh_same(array('.deadbeefdeadbeefdeadbeefdeadbeef.lock', '.gitkeep'), $clsLeft,
    'wipe: только dot-файлы пережили очистку');
iarh_same(true, is_file($cls . '/photos/a.jpg'), 'оригинал не затронут');

// ---------------------------------------------------------------------------
// 16. §11.8: обрыв на середине тика → возобновление без дублей
// ---------------------------------------------------------------------------

// Восстанавливаем основную фикстуру кеша (после wipe в п. 11).
$heroBytes = iarh_variant($site, 'photos/hero.jpg', '800x600', $fingerprint, 3);
$heroBytes += iarh_variant($site, 'photos/hero.jpg', '320x240', $fingerprint, 1);
$deepBytes = iarh_variant($site, 'photos/deep/shot.jpg', '200x150', $fingerprint, 2);
$logoBytes = iarh_variant($site, 'img/logo.png', '64x64', $fingerprint, 1);
$orphanBytes = 4096;
file_put_contents($site . '/iar/cache/gone__100x100__' . md5('photos/gone.jpg') . '_1-2-3' . $fingerprint . '.jpg', str_repeat('x', $orphanBytes));
$staleName = 'stale__100x100__' . md5('photos/hero.jpg') . '_0-0-0' . $fingerprint . '.jpg';
file_put_contents($site . '/iar/cache/' . $staleName, str_repeat('y', 512));

$started = iar_health_job_start($cfgBatch, 'scan', true);
$jobId = $started['state']['job_id'];
iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));
iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 2));

// «Процесс убит»: в выходные файлы дописан недописанный хвост.
foreach (glob(iar_health_job_dir($cfgBatch) . '/*.jsonl') as $partial) {
    file_put_contents($partial, '{"h":"deadbe', FILE_APPEND);
}

$crashDone = null;
for ($i = 0; $i < 300; $i++) {
    $tick = iar_health_job_tick($cfgBatch, $jobId, array('batch_size' => 3));
    if (isset($tick['error'])) {
        iarh_ok(false, 'crash: тик без ошибки');
        break;
    }
    if (!empty($tick['state']['done'])) {
        $crashDone = $tick;
        break;
    }
}
iarh_ok($crashDone !== null, 'crash: возобновлённая задача завершилась');
$t = $crashDone['state']['totals'];
iarh_same(6, $t['checked_files'], 'crash: счётчики совпали с непрерывным прогрессом (без дублей)');
iarh_same(4, $t['valid_files'], 'crash: актуальных 4');
iarh_same(1, $t['orphan_files'], 'crash: сирота 1');
iarh_same(1, $t['stale_source_files'], 'crash: устаревший 1');
iarh_same(3, $t['originals'], 'crash: оригиналов 3 (очередь без повторов)');

// ---------------------------------------------------------------------------
// 17. §11.9: адаптация размера пачки (принудительные T/M-оверрайды)
// ---------------------------------------------------------------------------

$started = iar_health_job_start($cfgBatch, 'scan', true);
$jobId = $started['state']['job_id'];

$tick = iar_health_job_tick($cfgBatch, $jobId, array(
    'batch_size' => 4000, 't_hard' => 0, 'guard_every' => 1,
));
iarh_same('time', isset($tick['stopped']) ? $tick['stopped'] : null, 'T_hard=0 → останов time');
iarh_same('time', $tick['state']['reg']['stopped_by'], 'stopped_by=time записан');
$timeBatch = $tick['state']['reg']['batch_size'];
iarh_ok($timeBatch < 4000, 'после time-останова пачка уменьшилась');
iarh_ok($timeBatch >= 25, 'пачка не опустилась ниже минимума 25');

$tick = iar_health_job_tick($cfgBatch, $jobId, array(
    'batch_size' => 4000, 't_hard' => 9999, 'm_soft' => 1, 'guard_every' => 1,
));
iarh_same('memory', isset($tick['stopped']) ? $tick['stopped'] : null, 'M_soft=1 → останов memory');
$memBatch = $tick['state']['reg']['batch_size'];
iarh_ok($memBatch < 4000, 'после memory-останова пачка уменьшилась');

// Лёгкие тики: рост не быстрее 1.6× за тик.
$prevBatch = $memBatch;
$grewOk = true;
$adaptDone = false;
for ($i = 0; $i < 40; $i++) {
    $tick = iar_health_job_tick($cfgBatch, $jobId, array());
    if (isset($tick['error'])) {
        iarh_ok(false, 'адаптация: тик без ошибки');
        break;
    }
    if (!empty($tick['state']['done'])) {
        $adaptDone = true;
        break;
    }
    $nextBatch = $tick['state']['reg']['batch_size'];
    if ($nextBatch > $prevBatch * 1.6 + 0.001) {
        $grewOk = false;
    }
    $prevBatch = $nextBatch;
}
iarh_same(true, $adaptDone, 'адаптация: задача после остановов завершилась');
iarh_ok($grewOk, 'рост пачки не быстрее 1.6× за тик');

// ---------------------------------------------------------------------------
// 18. §11.10: полный цикл через диспетчер (start → tick → done)
// ---------------------------------------------------------------------------

$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_start', 'mode' => 'scan'));
iarh_same(200, $r['status'], 'диспетчер: старт — 200');
$jobId = $r['body']['job']['id'];
$dispatcherHtml = null;
$dispatcherError = null;
for ($i = 0; $i < 300; $i++) {
    $r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_tick', 'job_id' => $jobId));
    if (!isset($r['body']['ok']) || !$r['body']['ok']) {
        $dispatcherError = isset($r['body']['error']) ? $r['body']['error'] : 'unknown';
        break;
    }
    if (!empty($r['body']['job']['done'])) {
        $dispatcherHtml = isset($r['body']['html']) ? $r['body']['html'] : null;
        break;
    }
}
iarh_same(null, $dispatcherError, 'диспетчер: тики без ошибок');
iarh_ok($dispatcherHtml !== null && strpos($dispatcherHtml, 'Дерево') !== false,
    'диспетчер: done-ответ содержит html секции 3');
$r = iar_health_ajax($cfgBatch, array('ajax_action' => 'job_status'));
iarh_same(null, $r['body']['job'], 'диспетчер: после done задача закрыта');

// ---------------------------------------------------------------------------
// 19. §5.2/этап 2: свёрнутое дерево — топ-50 листьев + агрегат «…и ещё N»
// ---------------------------------------------------------------------------

$aggState = array('dir_stats' => array(), 'top_used' => 0);
for ($i = 0; $i < 55; $i++) {
    iar_health_tree_accumulate($aggState, array('p' => 'big/f' . $i . '.jpg', 'n' => 1, 'b' => $i + 1, 'st' => 0));
}
$moreTree = iar_health_tree_from_stats($aggState);
iarh_ok(isset($moreTree['children']['big']), 'папка big в дереве');
$leafCount = 0;
$moreNode = null;
foreach ($moreTree['children']['big']['children'] as $node) {
    if (strpos($node['name'], '…и ещё') === 0) {
        $moreNode = $node;
    } else {
        $leafCount++;
    }
}
iarh_same(50, $leafCount, 'в папке не больше 50 листьев');
iarh_ok($moreNode !== null, 'агрегат «…и ещё N» присутствует');
iarh_same(5, $moreNode['files'], 'в «…и ещё» ровно 5 невошедших файлов');
iarh_same(15, $moreNode['bytes'], 'вес «…и ещё» — сумма мелких листьев (1+2+3+4+5)');

// ---------------------------------------------------------------------------
// 20. Квота кеша cache_max_size: конфиг, справочник, отображение в панели
// ---------------------------------------------------------------------------

$cfgQuota = iar_legacy_config($writeConfig(array()));
iarh_same(0, $cfgQuota['cache_max_size'], 'квота по умолчанию 0 = без ограничения');

$cfgQuota = iar_legacy_config($writeConfig(array('cache_max_size' => 1048576)));
iarh_same(1048576, $cfgQuota['cache_max_size'], 'квота читается из config.php');
$writeConfig(array());

$reportQuota = iar_health_config_report($cfgQuota, iar_health_raw_config($configFile));
$quotaRow = null;
foreach ($reportQuota['groups'] as $groupQuota) {
    foreach ($groupQuota['rows'] as $rowQuota) {
        if ($rowQuota['key'] === 'cache_max_size') {
            $quotaRow = $rowQuota;
        }
    }
}
iarh_ok($quotaRow !== null, 'cache_max_size есть в справочнике конфигурации');
iarh_same(1048576, $quotaRow['value'], 'справочник показывает действующее значение квоты');

// Отображение в секции 3: строки нет без квоты, есть с квотой,
// предупреждение — только при перерасходе.
$viewQuota = iar_health_empty_view($cfgQuota);
ob_start();
iar_health_render_cache($viewQuota);
$htmlQuota = ob_get_clean();
iarh_ok(strpos($htmlQuota, 'Квота:') === false, 'квота не показана, когда не задана');

$viewQuota['quota'] = 1048576;
ob_start();
iar_health_render_cache($viewQuota);
$htmlQuota = ob_get_clean();
iarh_ok(strpos($htmlQuota, 'Квота: ') !== false, 'заданная квота показана в секции 3');
iarh_ok(strpos($htmlQuota, 'превысил квоту') === false, 'нет предупреждения в пределах квоты');

$viewQuota['totals']['bytes'] = 500;
$viewQuota['quota'] = 100;
ob_start();
iar_health_render_cache($viewQuota);
$htmlQuota = ob_get_clean();
iarh_ok(strpos($htmlQuota, 'превысил квоту') !== false, 'перерасход квоты показан предупреждением');
iarh_ok(strpos($htmlQuota, 'tools/cache.php enforce') !== false, 'предупреждение подсказывает enforce');

// ---------------------------------------------------------------------------
// 21. HTTP API: GET-вызовы с JSON вместо картинки (api=info, api=warm)
// ---------------------------------------------------------------------------

$apiServer = array('REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'SCRIPT_NAME' => '/index.php');
$apiCfg = $writeConfig(array());

// info: метаданные без генерации.
ob_start();
$apiStatus = iar_api_run(array('api' => 'info', 'src' => 'photos/hero.jpg'), $apiServer, $apiCfg);
$apiBody = ob_get_clean();
iarh_same(200, $apiStatus, 'api=info: статус 200');
$apiJson = json_decode($apiBody, true);
iarh_ok(is_array($apiJson) && isset($apiJson['ok']) && $apiJson['ok'] === true, 'api=info: JSON ok');
iarh_same('photos/hero.jpg', $apiJson['src'], 'api=info: путь маршрута');
iarh_same(200, $apiJson['width'], 'api=info: ширина оригинала');
iarh_same(150, $apiJson['height'], 'api=info: высота оригинала');
iarh_same('jpg', $apiJson['ext'], 'api=info: расширение');
iarh_ok($apiJson['bytes'] > 0, 'api=info: вес больше нуля');

ob_start();
$apiStatus = iar_api_run(array('api' => 'info', 'src' => 'photos/absent.jpg'), $apiServer, $apiCfg);
$apiBody = ob_get_clean();
iarh_same(404, $apiStatus, 'api=info: отсутствующий оригинал — 404');
$apiJson = json_decode($apiBody, true);
iarh_ok(is_array($apiJson) && $apiJson['ok'] === false, 'api=info: ошибка в формате JSON');

// warm: прогрев двух размеров, затем повторный вызов — hit.
ob_start();
$apiStatus = iar_api_run(
    array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => '64x48,128x96'),
    $apiServer,
    $apiCfg
);
$apiBody = ob_get_clean();
iarh_same(200, $apiStatus, 'api=warm: статус 200');
$apiJson = json_decode($apiBody, true);
iarh_ok(is_array($apiJson) && $apiJson['ok'] === true, 'api=warm: JSON ok');
iarh_same(2, count($apiJson['generated']), 'api=warm: два варианта сгенерированы');
iarh_same(0, count($apiJson['failed']), 'api=warm: без ошибок');
iarh_same(false, $apiJson['generated'][0]['hit'], 'api=warm: первый вызов — miss');
iarh_ok($apiJson['generated'][0]['bytes'] > 0, 'api=warm: записан файл варианта');
$warmed = glob($site . '/iar/cache/hero__64x48__*.jpg');
iarh_same(1, is_array($warmed) ? count($warmed) : 0, 'api=warm: файл 64x48 появился в кеше');

ob_start();
$apiStatus = iar_api_run(
    array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => '64x48'),
    $apiServer,
    $apiCfg
);
$apiBody = ob_get_clean();
$apiJson = json_decode($apiBody, true);
iarh_same(true, $apiJson['generated'][0]['hit'], 'api=warm: повторный вызов — hit');

// warm с явным форматом.
ob_start();
iar_api_run(
    array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => '32x24', 'fm' => 'webp'),
    $apiServer,
    $apiCfg
);
$apiBody = ob_get_clean();
$apiJson = json_decode($apiBody, true);
iarh_same('webp', $apiJson['fm'], 'api=warm: fm в ответе');
$warmedWebp = glob($site . '/iar/cache/hero__32x24__*.webp');
iarh_same(1, is_array($warmedWebp) ? count($warmedWebp) : 0, 'api=warm: webp-вариант записан');

// Ошибки ввода: всегда JSON, никогда — картинка.
$apiErrors = array(
    array(array('api' => 'warm', 'src' => 'photos/hero.jpg'), 400, 'без sizes'),
    array(array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => 'abc'), 400, 'битый размер'),
    array(array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => '0x0'), 400, 'нулевой размер'),
    array(array('api' => 'warm', 'src' => 'photos/absent.jpg', 'sizes' => '64x48'), 404, 'нет оригинала'),
    array(array('api' => 'warm', 'src' => '../legacy.php', 'sizes' => '64x48'), 404, 'выход из корня'),
    array(array('api' => 'info'), 400, 'info без src'),
    array(array('api' => 'bogus'), 400, 'неизвестный api'),
    array(array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => '64x48', 'fm' => 'bmp'), 400, 'битый fm'),
);
foreach ($apiErrors as $apiCase) {
    ob_start();
    $apiStatus = iar_api_run($apiCase[0], $apiServer, $apiCfg);
    $apiBody = ob_get_clean();
    iarh_same($apiCase[1], $apiStatus, 'api ошибка: ' . $apiCase[2]);
    $apiJson = json_decode($apiBody, true);
    iarh_ok(is_array($apiJson) && isset($apiJson['ok']) && $apiJson['ok'] === false,
        'api ошибка в JSON: ' . $apiCase[2]);
}

// Больше 16 размеров за вызов — отказ.
$tooMany = implode(',', array_fill(0, 17, '64x48'));
ob_start();
$apiStatus = iar_api_run(
    array('api' => 'warm', 'src' => 'photos/hero.jpg', 'sizes' => $tooMany),
    $apiServer,
    $apiCfg
);
$apiBody = ob_get_clean();
iarh_same(400, $apiStatus, 'api=warm: не больше 16 размеров за вызов');

// Метод POST запрещён.
$apiPost = $apiServer;
$apiPost['REQUEST_METHOD'] = 'POST';
ob_start();
$apiStatus = iar_api_run(array('api' => 'info', 'src' => 'photos/hero.jpg'), $apiPost, $apiCfg);
$apiBody = ob_get_clean();
iarh_same(405, $apiStatus, 'api: POST отклонён (405)');
$apiJson = json_decode($apiBody, true);
iarh_ok(is_array($apiJson) && $apiJson['ok'] === false, 'api=405: ответ в JSON');

// ---------------------------------------------------------------------------

iarh_rrmdir($site);
iarh_rrmdir($cls);

echo "\nPHP " . PHP_VERSION . ': проверок ' . $GLOBALS['iarh_checks'] . ', провалено ' . count($GLOBALS['iarh_failed']) . "\n";
if ($GLOBALS['iarh_failed'] !== array()) {
    echo "ПРОВАЛЕНО\n";
    exit(1);
}
echo "OK\n";
exit(0);
