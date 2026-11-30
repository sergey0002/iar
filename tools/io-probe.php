<?php

declare(strict_types=1);

/**
 * Счётчик операций ввода-вывода (диагностика производительности).
 *
 * Копирует src/, index.php и legacy.php в .probe/, подменяя вызовы файловых
 * функций и хеширования на \IarProbe::<fn>(), который считает вызовы и
 * делегирует оригинальной функции. Исходный код проекта не изменяется.
 *
 * Зачем: политика «запрос из кеша не должен трогать оригинал» должна быть
 * измерима, а не декларирована. Отчёт показывает точное число stat/read/hash
 * операций на один HTTP-запрос.
 *
 * Замер cache hit на примере сценария 0 (базовый ресайз):
 *
 *   php tools/io-probe.php build
 *   php tools/integration.php setup 0 /tmp/iar-probe
 *   php tools/integration.php payload 0 0 /tmp/iar-probe "" probe > /tmp/p.json
 *   php tests/Integration/step.php /tmp/p.json   # MISS: вариант создаётся
 *   php tools/io-probe.php reset
 *   php tests/Integration/step.php /tmp/p.json   # HIT: только этот запрос в отчёте
 *   php tools/io-probe.php report
 *
 * Команды: build | reset | report | guard.
 *
 * guard — утверждение политики, а не просто отчёт: завершается с кодом 1,
 * если на запрос из кеша было чтение или хеширование оригинала. Пример:
 *
 *   php tools/io-probe.php guard /tmp/iar-probe/photo.jpg
 *
 * В режиме cache_invalidation=md5 чтение оригинала разрешено владельцем сайта
 * осознанно — для замера этого режима добавьте флаг --allow-read.
 */

$root = dirname(__DIR__);
$probeDir = $root . '/.probe';
$command = $argv[1] ?? 'build';

/** Функции, которые считаем: дорогие операции над файлами. */
function iar_probe_functions(): array
{
    return [
        // stat-вызовы (дешёвые, но их количество важно)
        'filemtime', 'filesize', 'filectime', 'is_file', 'is_dir', 'file_exists', 'realpath', 'stat', 'lstat',
        'is_readable', 'is_writable', 'filetype', 'fileperms',
        // чтение содержимого (дорого)
        'file_get_contents', 'fopen', 'readfile', 'file', 'fread', 'fgets',
        // метаданные изображения = частичное чтение файла
        'getimagesize', 'getimagesizefromstring', 'exif_read_data',
        // хеширование содержимого (недопустимо на горячем пути)
        'md5_file', 'sha1_file', 'hash_file', 'crc32',
        // сканирование каталога
        'scandir', 'opendir', 'glob', 'readdir',
        // запись
        'file_put_contents', 'fwrite', 'rename', 'unlink', 'mkdir', 'tempnam', 'copy', 'touch',
        'flock', 'fclose',
    ];
}

function iar_probe_instrument(string $source): string
{
    $targets = array_flip(iar_probe_functions());
    $tokens = token_get_all($source);
    $out = '';
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        $text = is_array($token) ? $token[1] : $token;
        $id = is_array($token) ? $token[0] : null;

        if ($id === T_STRING && isset($targets[$text])) {
            $prev = iar_probe_prev($tokens, $i);
            $next = iar_probe_next($tokens, $i);
            $isCall = $next === '(';
            $isMember = in_array($prev, ['->', '::', 'function', '\\'], true);

            if ($isCall && !$isMember) {
                $out .= '\\IarProbe::' . $text;

                continue;
            }
        }

        $out .= $text;
    }

    return $out;
}

function iar_probe_prev(array $tokens, int $i): ?string
{
    for ($j = $i - 1; $j >= 0; $j--) {
        $t = $tokens[$j];
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($t) ? $t[1] : $t;
    }

    return null;
}

function iar_probe_next(array $tokens, int $i): ?string
{
    $count = count($tokens);
    for ($j = $i + 1; $j < $count; $j++) {
        $t = $tokens[$j];
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($t) ? $t[1] : $t;
    }

    return null;
}

function iar_probe_tree(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $source = $from . '/' . $entry;
        $target = $to . '/' . $entry;
        if (is_dir($source)) {
            iar_probe_tree($source, $target);
        } elseif (str_ends_with($source, '.php')) {
            file_put_contents($target, iar_probe_instrument((string) file_get_contents($source)));
        } else {
            copy($source, $target);
        }
    }
}

if ($command === 'build') {
    iar_probe_tree($root . '/src', $probeDir . '/src');
    file_put_contents(
        $probeDir . '/index.php',
        iar_probe_instrument((string) file_get_contents($root . '/index.php')),
    );
    file_put_contents(
        $probeDir . '/legacy.php',
        iar_probe_instrument((string) file_get_contents($root . '/legacy.php')),
    );
    copy($root . '/config.php', $probeDir . '/config.php');
    copy($root . '/tools/io-probe-collector.php', $probeDir . '/collector.php');

    file_put_contents($probeDir . '/autoload.php', <<<'PHP'
<?php
require_once __DIR__ . '/collector.php';
spl_autoload_register(static function (string $class): void {
    $root = dirname(__DIR__);
    $map = [
        'App\\Tests\\' => $root . '/tests/',
        'App\\' => __DIR__ . '/src/',
        'Intervention\\Image\\' => $root . '/vendor/intervention/image/src/',
        'Intervention\\Gif\\' => $root . '/vendor/intervention/gif/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});
PHP);

    echo "Probe tree built in .probe/\n";
    exit(0);
}

if ($command === 'reset') {
    foreach (glob($probeDir . '/hits/*.json') ?: [] as $file) {
        unlink($file);
    }
    echo "Probe hits cleared.\n";
    exit(0);
}

if ($command === 'report') {
    $dir = (string) ($argv[2] ?? $probeDir . '/hits');
    $totals = [];
    $files = glob(rtrim($dir, '/') . '/*.json') ?: [];
    foreach ($files as $file) {
        $data = (array) json_decode((string) file_get_contents($file), true);
        $counts = isset($data['counts']) && is_array($data['counts']) ? $data['counts'] : $data;
        foreach ($counts as $fn => $n) {
            $totals[$fn] = ($totals[$fn] ?? 0) + (int) $n;
        }
        if (isset($data['trace']) && is_array($data['trace'])) {
            echo '--- request ' . basename($file) . " ---\n";
            foreach ($data['trace'] as $line) {
                echo '  ' . $line . "\n";
            }
        }
    }
    arsort($totals);
    echo str_pad('Operation', 26) . "Calls\n" . str_repeat('-', 36) . "\n";
    foreach ($totals as $fn => $n) {
        echo str_pad((string) $fn, 26) . $n . "\n";
    }
    echo str_repeat('-', 36) . "\n" . str_pad('TOTAL', 26) . array_sum($totals) . "\n";
    echo 'Requests: ' . count($files) . "\n";
    exit(0);
}

if ($command === 'guard') {
    $arguments = array_slice($argv, 2);
    $allowRead = in_array('--allow-read', $arguments, true);
    $arguments = array_values(array_filter($arguments, static fn (string $a): bool => $a !== '--allow-read'));
    $original = (string) ($arguments[0] ?? '');
    $dir = rtrim((string) ($arguments[1] ?? $probeDir . '/hits'), '/');

    if ($original === '') {
        echo "Usage: php tools/io-probe.php guard <path-to-original> [hits-dir]\n";
        exit(1);
    }

    // Чтение содержимого и хеширование: на горячем пути недопустимы.
    $reads = [
        'file_get_contents', 'fopen', 'file', 'fread', 'fgets', 'readfile',
        'getimagesize', 'getimagesizefromstring', 'exif_read_data',
        'md5_file', 'sha1_file', 'hash_file',
    ];
    // Оригинал принадлежит пользователю: движок не имеет права его менять.
    $writes = ['file_put_contents', 'fwrite', 'touch', 'unlink', 'rename', 'copy', 'chmod', 'chown'];
    $hashes = ['md5_file', 'sha1_file', 'hash_file'];

    $canonical = realpath($original);
    $paths = $canonical === false ? [$original] : [$original, $canonical];

    $requests = 0;
    $traced = 0;
    $versionChecks = 0;
    $violations = [];

    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $requests++;
        $data = (array) json_decode((string) file_get_contents($file), true);
        $counts = isset($data['counts']) && is_array($data['counts']) ? $data['counts'] : $data;
        $trace = isset($data['trace']) && is_array($data['trace']) ? $data['trace'] : null;

        foreach ($hashes as $fn) {
            if (!$allowRead && (int) ($counts[$fn] ?? 0) > 0) {
                $violations[] = $fn . ' вызван ' . (int) $counts[$fn] . ' раз — хеширование содержимого запрещено';
            }
        }

        if ($trace === null) {
            continue;
        }

        $traced++;
        foreach ($trace as $line) {
            if (preg_match('/^([a-z_0-9]+)\((.*)\)$/i', (string) $line, $m) !== 1) {
                continue;
            }
            [, $fn, $arg] = $m;
            $fn = strtolower($fn);

            if (!in_array($arg, $paths, true)) {
                continue;
            }

            if ($fn === 'stat' || $fn === 'filemtime') {
                $versionChecks++;
            }
            if (!$allowRead && in_array($fn, $reads, true)) {
                $violations[] = $fn . '(оригинал) — чтение содержимого на пути запроса';
            }
            if (in_array($fn, $writes, true)) {
                $violations[] = $fn . '(оригинал) — движок не должен менять оригинал';
            }
        }
    }

    echo 'Оригинал: ' . $original . ($allowRead ? ' (режим md5: чтение разрешено владельцем)' : '') . "\n";
    echo 'Запросов в замере: ' . $requests . ', из них с трассировкой: ' . $traced . "\n";

    if ($requests === 0 || $traced === 0) {
        echo "Нет трассировки. Соберите её так:\n";
        echo "  php tools/io-probe.php build\n";
        echo "  php tools/integration.php setup 0 /tmp/iar-probe\n";
        echo "  php tools/integration.php payload 0 0 /tmp/iar-probe \"\" probe > /tmp/hit.json\n";
        echo "  php tests/Integration/step.php /tmp/hit.json   # MISS: прогрев\n";
        echo "  php tools/io-probe.php reset\n";
        echo "  php tests/Integration/step.php /tmp/hit.json   # HIT: замер\n";
        exit(1);
    }

    echo 'Проверок версии (stat оригинала): ' . $versionChecks . "\n";
    echo 'Чтений и хеширований оригинала: ' . count($violations) . "\n";

    if ($violations !== []) {
        echo "\nНАРУШЕНИЕ ПОЛИТИКИ:\n";
        foreach (array_unique($violations) as $violation) {
            echo '  - ' . $violation . "\n";
        }
        exit(1);
    }

    echo $allowRead
        ? "Режим md5 подтверждён: чтение оригинала разрешено настройкой, записи в оригинал нет.\n"
        : "Политика выполнена: версия берётся только из stat, содержимое не читается.\n";
    exit(0);
}

echo "Unknown command: {$command}\n";
exit(1);
