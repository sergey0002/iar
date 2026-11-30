<?php

/**
 * IAR — панель диагностики. Отдельная точка входа: /health/.
 *
 * Порядок секций задан продуктом и не меняется:
 *   1. библиотеки и режимы PHP (что вообще возможно на этом сервере);
 *   2. параметры конфигурации (что действует сейчас и какой ценой);
 *   3. объём кеша деревом по оригинальным путям.
 *
 * Панель только читает: она не меняет конфиг, не удаляет кеш и не
 * генерирует картинки. Единственная запись — счётчик неверных паролей.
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
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

$iarHealthRoot = dirname(__DIR__);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/config_report.php';
require_once __DIR__ . '/cache_tree.php';
require_once __DIR__ . '/view.php';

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

// GET-параметры панель не использует: любой запрос — только просмотр.
$iarHealthMethod = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
if ($iarHealthMethod !== 'GET' && $iarHealthMethod !== 'POST' && $iarHealthMethod !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD, POST');
    echo '<!DOCTYPE html><meta charset="utf-8"><title>IAR</title><p>Метод не поддерживается.</p>';

    return;
}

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

iar_health_open('IAR · диагностика', $iarHealthEngine, true);

if ($iarHealthGate['message'] !== '') {
    echo '<div class="okmsg">' . iar_health_e($iarHealthGate['message']) . '</div>';
}

iar_health_render_capabilities(iar_health_capabilities($iarHealthCfg));
iar_health_render_config(iar_health_config_report($iarHealthCfg, $iarHealthRaw));
iar_health_render_cache(iar_health_cache_tree($iarHealthCfg));

iar_health_close();
