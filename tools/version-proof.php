<?php

/**
 * Наглядное доказательство: оригинал изменился — кеш пересобран, браузер получил новую версию.
 *
 * Запуск: php tools/version-proof.php
 *
 * Ничего не устанавливает и не требует Composer: работает на движке legacy.php,
 * то есть на любом PHP 7.0+. Основной движок проверяется теми же правилами
 * в tests/Unit/ApplicationTest.php и в HTTP-сценариях №62–66.
 *
 * Скрипт создаёт временную папку, сам печатает таблицу «до / после» и удаляет папку.
 * Это демонстрация для человека; автоматические проверки — tests/legacy-version.php.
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

function proof_rrmdir($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                proof_rrmdir($path);
            } else {
                @unlink($path);
            }
        }
    }
    @rmdir($dir);
}

function proof_paint($path, $w, $h, $r, $g, $b)
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    imagejpeg($im, $path, 90);
    imagedestroy($im);
}

function proof_header($response, $name)
{
    foreach ($response['headers'] as $pair) {
        if (strcasecmp($pair[0], $name) === 0) {
            return $pair[1];
        }
    }

    return '-';
}

function proof_dimensions($response)
{
    $bytes = $response['file'] !== null ? (string) file_get_contents($response['file']) : (string) $response['body'];
    $im = @imagecreatefromstring($bytes);
    if ($im === false) {
        return 'не картинка';
    }
    $text = imagesx($im) . 'x' . imagesy($im);
    imagedestroy($im);

    return $text;
}

/** Снимок ответа сразу: файл кеша позже может быть удалён как устаревший. */
function proof_snap($response)
{
    return array(
        'status' => (string) $response['status'],
        'cache' => proof_header($response, 'X-Iar-Cache'),
        'size' => proof_dimensions($response),
        'etag' => substr(trim(proof_header($response, 'ETag'), '"'), 0, 12),
        'control' => proof_header($response, 'Cache-Control'),
    );
}

/** Выравнивание по символам, а не по байтам: подписи на русском. */
function proof_pad($text, $width)
{
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $length = is_array($chars) ? count($chars) : strlen($text);

    return $text . str_repeat(' ', max(1, $width - $length));
}

function proof_row($label, $snap)
{
    echo proof_pad($label, 30) . proof_pad($snap['status'], 8) . proof_pad($snap['cache'], 7)
        . proof_pad($snap['size'], 11) . $snap['etag'] . "\n";
}

function proof_table()
{
    echo proof_pad('запрос', 30) . proof_pad('статус', 8) . proof_pad('кеш', 7)
        . proof_pad('картинка', 11) . "ETag (начало)\n";
}

/** Печатает вывод и запоминает, сошлось ли ожидание. */
function proof_verdict($condition, $good)
{
    if (!$condition) {
        $GLOBALS['proof_failed'] = true;
    }
    echo '   вывод: ' . ($condition ? $good : 'ОШИБКА — ожидание не выполнено') . "\n\n";
}

$GLOBALS['proof_failed'] = false;

$site = sys_get_temp_dir() . '/iar_proof_' . getmypid();
proof_rrmdir($site);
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
$ask = function ($get, $cfg, $extra = array()) use ($server) {
    return iar_legacy_plan($get, array_merge($server, $extra), $cfg);
};

$file = $site . '/photo.jpg';
$cfg = $writeConfig();
$query = array('name' => 'photo.jpg', 'w' => '120');

echo 'PHP ' . PHP_VERSION . ", движок legacy.php (без зависимостей)\n\n";

// --- 1. Подмена оригинала с сохранением даты изменения ---------------------
proof_paint($file, 240, 160, 200, 30, 30);
$stamp = (int) filemtime($file);
$sizeBefore = (int) filesize($file);
$before = proof_snap($ask($query, $cfg));

proof_paint($file, 240, 240, 30, 30, 200);
touch($file, $stamp);            // дата изменения возвращена на место: как cp -p / rsync --times
clearstatcache();
$sizeAfter = (int) filesize($file);
$afterResponse = $ask($query, $cfg);
$after = proof_snap($afterResponse);

echo "1) Оригинал заменён, дата изменения сохранена (mtime = " . $stamp . ")\n";
printf("   размер оригинала: %d → %d байт\n", $sizeBefore, $sizeAfter);
proof_table();
proof_row('до подмены', $before);
proof_row('после подмены', $after);
echo '   файл кеша: ' . basename((string) $afterResponse['file']) . "\n";
proof_verdict($after['cache'] === 'miss' && $after['size'] === '120x120', 'кеш пересобран сразу, отдана новая картинка');

// --- 2. Браузер: 304 на актуальный ETag, 200 после подмены -----------------
$etag = proof_header($afterResponse, 'ETag');
$notModified = proof_snap($ask($query, $cfg, array('HTTP_IF_NONE_MATCH' => $etag)));
proof_paint($file, 200, 200, 30, 200, 30);
touch($file, $stamp);
clearstatcache();
$staleBrowser = proof_snap($ask($query, $cfg, array('HTTP_IF_NONE_MATCH' => $etag)));

echo "2) Браузер со своим ETag\n";
proof_table();
proof_row('ETag актуален', $notModified);
proof_row('ETag устарел (после подмены)', $staleBrowser);
echo '   Cache-Control: ' . $after['control'] . "\n";
proof_verdict(
    $notModified['status'] === '304' && $staleBrowser['status'] === '200',
    'браузер перепроверяет версию и получает новое тело, а не 304'
);

// --- 3. Редирект на статику: URL версии меняется ---------------------------
$cfgRedirect = $writeConfig(array('redirect_to_cache' => true));
$redirectQuery = array('name' => 'photo.jpg', 'w' => '80');
$urlBefore = $ask($redirectQuery, $cfgRedirect);
proof_paint($file, 180, 180, 90, 90, 90);
touch($file, $stamp);
clearstatcache();
$urlAfter = $ask($redirectQuery, $cfgRedirect);

echo "3) Режим редиректа на статику (redirect_to_cache = true)\n";
echo '   до:    ' . proof_header($urlBefore, 'Location') . "\n";
echo '   после: ' . proof_header($urlAfter, 'Location') . "\n";
proof_verdict(
    proof_header($urlBefore, 'Location') !== proof_header($urlAfter, 'Location'),
    'URL версии сменился, браузер физически не может взять старый файл'
);

// --- 4. Точечная очистка: старые версии удалены, размеры текущей живут -----
$cfgClean = $writeConfig();
proof_rrmdir($site . '/cache');   // показываем кеш с чистого листа
$ask(array('name' => 'photo.jpg', 'w' => '60'), $cfgClean);
$ask(array('name' => 'photo.jpg', 'w' => '30'), $cfgClean);
$files = glob($site . '/cache/photo__*');

echo "4) Кеш после двух размеров актуальной версии\n";
foreach ($files as $path) {
    echo '   ' . basename($path) . "\n";
}
proof_verdict(count($files) === 2, 'файлов ' . count($files) . ': только актуальная версия, устаревшие удалены');

// --- 5. Осознанные режимы, где версия не проверяется -----------------------
$cfgStatic = $writeConfig(array('static_mode' => true));
$ask(array('name' => 'photo.jpg', 'w' => '40'), $cfgStatic);
proof_paint($file, 160, 160, 10, 10, 10);
touch($file, $stamp);
clearstatcache();
$staticHit = proof_snap($ask(array('name' => 'photo.jpg', 'w' => '40'), $cfgStatic));

echo "5) Осознанные режимы\n";
echo '   static_mode: кеш=' . $staticHit['cache'] . ', Cache-Control=' . $staticHit['control'] . "\n";
echo "   (в этом режиме файл считается неизменяемым — версия не проверяется)\n";

proof_verdict($staticHit['cache'] === 'hit', 'в static_mode версия не проверяется — это выбор пользователя');

// --- 6. Режимы проверки: что ловит каждый ----------------------------------
echo "6) Режимы проверки версии (cache_invalidation)
";
echo "   Перезапись файла ТОГО ЖЕ веса с сохранённой даты — самый скрытный случай.
";
echo proof_pad('   режим', 30) . proof_pad('кеш после перезаписи', 24) . "вывод\n";

foreach (array('size', 'ctime', 'md5') as $mode) {
    $cfgMode = $writeConfig(array('cache_invalidation' => $mode));
    proof_paint($file, 120, 80, 40, 80, 120);
    $modeStamp = (int) filemtime($file);
    $modeQuery = array('name' => 'photo.jpg', 'w' => '45');
    $ask($modeQuery, $cfgMode);

    $ctimeBefore = (int) filectime($file);
    $bytes = (string) file_get_contents($file);
    // Меняем байт в COM-сегменте JPEG: декодер его игнорирует, поэтому
    // картинка остаётся валидной, но содержимое (и md5) меняется. Правка
    // середины файла ломает сжатые данные и уводит запрос в fallback.
    $com = strpos($bytes, "\xFF\xFE");
    $offset = $com === false ? (int) (strlen($bytes) / 2) : $com + 4;
    $bytes[$offset] = $bytes[$offset] === 'A' ? 'B' : 'A';
    file_put_contents($file, $bytes);
    touch($file, $modeStamp);
    clearstatcache();
    $ctimeChanged = (int) filectime($file) !== $ctimeBefore;

    $response = proof_snap($ask($modeQuery, $cfgMode));
    $fresh = $response['cache'] === 'miss';

    if ($mode === 'ctime' && !$ctimeChanged) {
        $ok = true;
        $note = 'среда прогона не отличает ctime от даты — на сервере будет miss';
    } elseif ($mode === 'size') {
        $ok = !$fresh;
        $note = $fresh ? 'замечен (неожиданно)' : 'не замечен — цена дешёвого режима';
    } elseif ($mode === 'md5') {
        $ok = $fresh;
        $note = $fresh ? 'содержимое проверено, кеш пересобран' : 'ОШИБКА: отдан старый вариант';
    } else {
        $ok = $fresh;
        $note = $fresh ? 'отметка файловой системы изменилась, кеш пересобран' : 'ОШИБКА: отдан старый вариант';
    }

    if (!$ok) {
        $GLOBALS['proof_failed'] = true;
    }

    echo proof_pad('   ' . $mode, 30) . proof_pad($response['cache'], 24) . $note . "\n";
}

echo "\n";

proof_rrmdir($site);
echo $GLOBALS['proof_failed'] ? "ЕСТЬ РАСХОЖДЕНИЯ\n" : "Все ожидания выполнены. Временная папка удалена.\n";
exit($GLOBALS['proof_failed'] ? 1 : 0);
