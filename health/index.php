<?php

/**
 * IAR — панель диагностики. Отдельная точка входа: /health/.
 *
 * Порядок секций задан продуктом и не меняется:
 *   1. библиотеки и режимы PHP (что вообще возможно на этом сервере);
 *   2. параметры конфигурации (что действует сейчас и какой ценой);
 *   3. объём кеша деревом по оригинальным путям.
 *
 * Секция 3 больше не обходит ФС при каждой загрузке: страница рендерит
 * последний снимок scan-cache.json, а сканирование/очистка идут пакетами
 * через AJAX (один запрос = одна адаптивная пачка, см. docs/plan_panel.md).
 * Конфиг панель не меняет; кеш обслуживает только по явной команде.
 *
 * Вход — один пароль из config.php ('health_password'), без логина.
 * Пустой пароль означает «панель выключена».
 *
 * Работает на PHP 7.0+ и без Composer: конфиг читается тем же
 * загрузчиком, что и legacy-движок, чтобы значения не расходились.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

$iarHealthRoot = dirname(__DIR__);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/config_report.php';
require_once __DIR__ . '/cache_tree.php';
require_once __DIR__ . '/view.php';
require_once __DIR__ . '/scanner.php';
require_once __DIR__ . '/batch.php';

// Загрузчик конфига живёт в legacy.php и не зависит ни от PHP 8, ни от vendor.
$iarHealthLegacy = $iarHealthRoot . '/legacy.php';
if (!is_file($iarHealthLegacy)) {
    http_response_code(500);
    echo '<!DOCTYPE html><meta charset="utf-8"><title>IAR</title>'
        . '<p>Установка неполная: нет legacy.php, конфиг читать нечем.</p>';

    return;
}

require_once $iarHealthLegacy;

$iarHealthConfigFile = defined('IAR_CONFIG') ? IAR_CONFIG : $iarHealthRoot . '/config.php';
$iarHealthCfg = iar_legacy_config($iarHealthConfigFile);
$iarHealthRaw = iar_health_raw_config($iarHealthConfigFile);

// Одноразовый nonce для единственного встроенного скрипта панели.
$iarHealthNonce = base64_encode(random_bytes(16));

// Заголовки безопасности: страница не индексируется, не кешируется,
// не встраивается в iframe и не грузит ничего извне.
if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Content-Security-Policy: ' . iar_health_csp($iarHealthNonce));
}

// GET-параметры панели использует только экспорт снимка; обычный запрос —
// просмотр, POST с ajax_action — пакетные задачи.
$iarHealthMethod = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
if ($iarHealthMethod !== 'GET' && $iarHealthMethod !== 'POST' && $iarHealthMethod !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD, POST');
    echo '<!DOCTYPE html><meta charset="utf-8"><title>IAR</title><p>Метод не поддерживается.</p>';

    return;
}

// ---------------------------------------------------------------------------
// Экспорт сохранённого снимка (чтение по сессии, без токена в URL).
// ---------------------------------------------------------------------------
if ($iarHealthMethod === 'GET' && isset($_GET['export']) && (string) $_GET['export'] === 'scan') {
    $iarHealthGate = iar_health_gate($iarHealthCfg, $_SERVER, array());
    if ($iarHealthGate['state'] !== 'ok') {
        http_response_code($iarHealthGate['state'] === 'disabled' ? 403 : 401);
        header('Content-Type: text/plain; charset=UTF-8');
        echo $iarHealthGate['state'] === 'disabled' ? 'Panel disabled.' : 'Unauthorized.';

        return;
    }
    $iarHealthSnapFile = iar_health_snapshot_file($iarHealthCfg);
    $iarHealthSnapRaw = $iarHealthSnapFile !== '' && is_file($iarHealthSnapFile)
        ? @file_get_contents($iarHealthSnapFile) : false;
    if ($iarHealthSnapRaw === false || $iarHealthSnapRaw === '') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Snapshot not found. Run a scan first.';

        return;
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="iar-scan-' . date('Ymd-His') . '.json"');
    echo $iarHealthSnapRaw;

    return;
}

// ---------------------------------------------------------------------------
// AJAX-пакеты: gate → CSRF-токен → освобождение сессии → диспетчер задач.
// ---------------------------------------------------------------------------
$iarHealthIsAjax = $iarHealthMethod === 'POST'
    && isset($_POST['ajax_action']) && is_string($_POST['ajax_action']);

if ($iarHealthIsAjax) {
    $iarHealthGate = iar_health_gate($iarHealthCfg, $_SERVER, $_POST);
    if ($iarHealthGate['state'] === 'disabled') {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array('ok' => false, 'error' => 'disabled'));

        return;
    }
    if ($iarHealthGate['state'] !== 'ok') {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array('ok' => false, 'error' => 'auth'));

        return;
    }
    if (!iar_health_token_ok($_POST)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array('ok' => false, 'error' => 'bad_token'));

        return;
    }

    // Тик может идти секунды: параллельные «Пауза», логин и обновление
    // страницы не должны ждать файловую блокировку сессии.
    session_write_close();

    $iarHealthResult = iar_health_ajax($iarHealthCfg, $_POST);
    http_response_code($iarHealthResult['status']);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($iarHealthResult['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return;
}

// ---------------------------------------------------------------------------
// Обычный HTML-просмотр.
// ---------------------------------------------------------------------------
$iarHealthGate = iar_health_gate(
    $iarHealthCfg,
    $_SERVER,
    $iarHealthMethod === 'POST' ? $_POST : array()
);

$iarHealthEngine = PHP_VERSION_ID >= 80100 && is_file($iarHealthRoot . '/vendor/autoload.php')
    ? 'основной' : 'legacy';

if ($iarHealthGate['state'] === 'disabled') {
    http_response_code(403);
    iar_health_open('IAR · диагностика выключена', $iarHealthEngine, false);
    iar_health_render_disabled();
    iar_health_close();

    return;
}

if ($iarHealthGate['state'] !== 'ok') {
    http_response_code(401);
    iar_health_open('IAR · вход', $iarHealthEngine, false);
    iar_health_render_login($iarHealthGate['message']);
    iar_health_close();

    return;
}

iar_health_set_nonce($iarHealthNonce);
iar_health_open('IAR · диагностика', $iarHealthEngine, true);

if ($iarHealthGate['message'] !== '') {
    echo '<div class="okmsg">' . iar_health_e($iarHealthGate['message']) . '</div>';
}

iar_health_render_capabilities(iar_health_capabilities($iarHealthCfg));
iar_health_render_config(iar_health_config_report($iarHealthCfg, $iarHealthRaw));

// Секция 3: последний снимок + состояние незавершённой задачи (без обхода ФС).
$iarHealthSnap = iar_health_snapshot_load($iarHealthCfg);
$iarHealthJob = iar_health_job_load($iarHealthCfg);
$iarHealthView = $iarHealthSnap !== null
    ? iar_health_snapshot_view($iarHealthSnap)
    : iar_health_empty_view($iarHealthCfg);
// Квота кеша — настройка, а не данные снимка: подставляем при рендере.
$iarHealthView['quota'] = (int) ($iarHealthCfg['cache_max_size'] ?? 0);
iar_health_render_cache(
    $iarHealthView,
    $iarHealthJob !== null && empty($iarHealthJob['done']) ? $iarHealthJob : null
);

iar_health_close();
