<?php

/**
 * Сколько стоит проверка актуальности оригинала — замер на вашем сервере.
 *
 * Запуск: php tools/version-cost.php
 *         php tools/version-cost.php --file=/путь/к/своему/фото.jpg
 *
 * Сравнивает четыре способа узнать «изменился ли файл»:
 *   stat()                        — то, что делает IAR (дата + вес + ctime за один вызов);
 *   filemtime()                   — как было раньше (только дата);
 *   filemtime+filesize+filectime  — три вызова по одному пути (для сравнения);
 *   md5_file() / file_get_contents — чтение содержимого, запрещено политикой продукта.
 *
 * Замер честный: PHP кеширует последний stat, поэтому перед каждым вызовом
 * кеш сбрасывается, а стоимость самого сброса вычитается как базовая линия.
 *
 * Ничего не меняет в рабочем кеше: временные файлы создаются в sys_get_temp_dir()
 * и удаляются. Синтаксис PHP 7.0.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

/** Микросекунды на одну операцию. */
function cost_measure($callback, $iterations)
{
    $start = microtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $callback();
    }

    return (microtime(true) - $start) * 1000000 / $iterations;
}

function cost_human_size($bytes)
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' МБ';
    }

    return round($bytes / 1024) . ' КБ';
}

function cost_format($microseconds)
{
    if ($microseconds >= 1000) {
        return number_format($microseconds / 1000, 2, '.', ' ') . ' мс';
    }

    return number_format($microseconds, 2, '.', ' ') . ' мкс';
}

function cost_pad($text, $width)
{
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $length = is_array($chars) ? count($chars) : strlen($text);

    return $text . str_repeat(' ', max(1, $width - $length));
}

function cost_rrmdir($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                cost_rrmdir($path);
            } else {
                @unlink($path);
            }
        }
    }
    @rmdir($dir);
}

$own = null;
$arguments = isset($argv) && is_array($argv) ? $argv : array();
foreach ($arguments as $arg) {
    if (strpos($arg, '--file=') === 0) {
        $own = substr($arg, 7);
    }
}

$dir = sys_get_temp_dir() . '/iar_cost_' . getmypid();
cost_rrmdir($dir);
mkdir($dir, 0777, true);

// Три размера: проверка версии не должна зависеть от веса файла.
$targets = array();
if ($own !== null && is_file($own)) {
    $targets[] = $own;
    echo 'Свой файл: ' . $own . ' (' . cost_human_size((int) filesize($own)) . ")\n";
} else {
    foreach (array(65536, 1048576, 16777216) as $bytes) {
        $path = $dir . '/sample_' . $bytes . '.bin';
        $chunk = str_repeat('x', 65536);
        $handle = fopen($path, 'wb');
        for ($written = 0; $written < $bytes; $written += 65536) {
            fwrite($handle, $chunk, min(65536, $bytes - $written));
        }
        fclose($handle);
        $targets[] = $path;
    }
}

echo 'PHP ' . PHP_VERSION . ", замер стоимости одной операции\n";
echo "Каждая цифра — микросекунды на вызов, кеш stat сброшен перед вызовом.\n\n";

$cheap = 20000;
$results = array();

foreach ($targets as $path) {
    $size = (int) filesize($path);
    $heavy = $size >= 8388608 ? 10 : ($size >= 524288 ? 50 : 200);

    $baseline = cost_measure(function () use ($path) {
        clearstatcache(true, $path);
    }, $cheap);

    $stat = cost_measure(function () use ($path) {
        clearstatcache(true, $path);
        $s = stat($path);
        $version = $s['mtime'] . '-' . $s['size'] . '-' . $s['ctime'];
    }, $cheap) - $baseline;

    $mtime = cost_measure(function () use ($path) {
        clearstatcache(true, $path);
        $m = filemtime($path);
    }, $cheap) - $baseline;

    $triple = cost_measure(function () use ($path) {
        clearstatcache(true, $path);
        $m = filemtime($path);
        $s = filesize($path);
        $c = filectime($path);
    }, $cheap) - $baseline;

    $md5 = cost_measure(function () use ($path) {
        $h = md5_file($path);
    }, $heavy);

    $read = cost_measure(function () use ($path) {
        $data = file_get_contents($path);
    }, $heavy);

    $results[] = array(
        'size' => $size,
        'stat' => max(0.0, $stat),
        'mtime' => max(0.0, $mtime),
        'triple' => max(0.0, $triple),
        'md5' => $md5,
        'read' => $read,
    );
}

echo cost_pad('операция', 34);
foreach ($results as $row) {
    echo cost_pad(cost_human_size($row['size']), 14);
}
echo "\n" . str_repeat('-', 34 + 14 * count($results)) . "\n";

$labels = array(
    'stat' => 'stat: дата + вес + ctime (IAR)',
    'mtime' => 'filemtime: только дата (было)',
    'triple' => 'filemtime + filesize + filectime',
    'md5' => 'md5_file: хеш содержимого',
    'read' => 'file_get_contents: чтение тела',
);
foreach ($labels as $key => $label) {
    echo cost_pad($label, 34);
    foreach ($results as $row) {
        echo cost_pad(cost_format($row[$key]), 14);
    }
    echo "\n";
}

echo "\nВо сколько раз чтение дороже проверки версии:\n";
foreach ($results as $row) {
    $factor = $row['stat'] > 0 ? (int) round($row['md5'] / $row['stat']) : 0;
    echo '  ' . cost_pad(cost_human_size($row['size']), 8) . 'md5_file дороже stat в ' . $factor . " раз\n";
}

// Память: проверка версии не должна оставлять следов в куче.
$path = $targets[0];
gc_collect_cycles();
$before = memory_get_usage();
for ($i = 0; $i < $cheap; $i++) {
    clearstatcache(true, $path);
    $s = stat($path);
    $version = $s['mtime'] . '-' . $s['size'] . '-' . $s['ctime'];
}
$after = memory_get_usage();

echo "\nПамять после " . $cheap . " проверок версии: " . ($after - $before) . " байт прироста\n";
echo 'Пиковая память процесса: ' . cost_human_size(memory_get_peak_usage(true)) . "\n";

cost_rrmdir($dir);

echo "\nВывод: проверка актуальности — один stat, его цена не зависит от веса файла.\n";
echo "Содержимое оригинала на cache hit не читается ни полностью, ни частично.\n";
echo "Режим выбирается в config.php: cache_invalidation = size | ctime | md5 | off.\n";
echo "Строки md5_file выше — цена режима 'md5', который включается осознанно.\n";
exit(0);
