<?php

/**
 * HTTP API IAR — GET-вызовы, возвращающие JSON вместо картинки.
 *
 *   ?api=info&src=photos/hero.jpg
 *       метаданные оригинала (ширина, высота, вес, дата) — без генерации.
 *
 *   ?api=warm&src=photos/hero.jpg&sizes=800x600,320x240&fm=webp
 *       прогрев кеша: перебирает размеры тем же планом, что и обычный
 *       GET-запрос, записывает варианты в общий кеш и возвращает JSON
 *       со статусом каждого варианта. Картинка в ответ не передаётся.
 *       Ограничение: не более 16 размеров за вызов; параметры w/h
 *       ограничены max_width/max_height конфига (валидация плана).
 *
 * Ответ любого вызова — application/json; cache-control: no-store.
 * Методы: GET и HEAD (тело у HEAD не передаётся).
 *
 * Файл недоступен напрямую (корневой .htaccess разрешает только index.php) —
 * вызывается из index.php до выбора движка: API работает на любом PHP
 * без Composer. Генерация идёт legacy-планом, варианты пишутся в общий
 * кеш, поэтому обычные URL сразу отдают их как hit.
 *
 * Синтаксис PHP 7.0.
 */

require_once __DIR__ . '/legacy.php';

/** Максимум размеров за один вызов api=warm (защита от раздувания CPU). */
if (!defined('IAR_API_MAX_SIZES')) {
    define('IAR_API_MAX_SIZES', 16);
}

if (!function_exists('iar_api_json')) {
    /** Ответ JSON-ом; возвращает HTTP-статус (удобно для тестов). */
    function iar_api_json($status, $payload, $head = false)
    {
        if (!headers_sent()) {
            http_response_code((int) $status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
        }

        if ($head) {
            return (int) $status;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '{"ok":false,"error":"Response is not JSON-serializable."}';
        }
        echo $json;

        return (int) $status;
    }

    function iar_api_fail($status, $message, $head = false)
    {
        return iar_api_json($status, array('ok' => false, 'error' => (string) $message), $head);
    }

    /** Значение заголовка из ответа плана (массив [['name','value'], ...]). */
    function iar_api_header($response, $name)
    {
        $need = strtolower($name);
        if (!isset($response['headers']) || !is_array($response['headers'])) {
            return null;
        }
        foreach ($response['headers'] as $header) {
            if (isset($header[0]) && strtolower((string) $header[0]) === $need) {
                return isset($header[1]) ? (string) $header[1] : '';
            }
        }

        return null;
    }

    /** Общий разбор параметров src/маршрута; бросает IarLegacyError. */
    function iar_api_resolve($src, $configFile)
    {
        $cfg = iar_legacy_config($configFile);
        $router = iar_legacy_router($cfg['aliases_file'], $cfg['base']);
        $route = iar_legacy_route($router, $src);
        $source = iar_legacy_source($cfg, $route['name']);

        return array($cfg, $route, $source);
    }

    /** ?api=info — метаданные оригинала без генерации. */
    function iar_api_info($get, $configFile, $head)
    {
        $src = null;
        if (isset($get['src']) && is_string($get['src'])) {
            $src = trim($get['src']);
        } elseif (isset($get['name']) && is_string($get['name'])) {
            $src = trim($get['name']);
        }
        if ($src === null || $src === '') {
            return iar_api_fail(400, "Parameter 'src' is required.", $head);
        }

        try {
            list($cfg, $route, $source) = iar_api_resolve($src, $configFile);
        } catch (IarLegacyError $e) {
            return iar_api_fail($e->status(), $e->publicMessage(), $head);
        }

        if (!is_file($source)) {
            return iar_api_fail(404, 'Source not found.', $head);
        }

        $ext = strtolower((string) pathinfo($source, PATHINFO_EXTENSION));
        $size = @getimagesize($source);
        $width = null;
        $height = null;
        if ($size !== false) {
            $width = (int) $size[0];
            $height = (int) $size[1];
        } elseif ($ext !== 'svg') {
            return iar_api_fail(422, 'Cannot read image dimensions.', $head);
        }

        return iar_api_json(200, array(
            'ok' => true,
            'src' => $route['name'],
            'ext' => $ext,
            'width' => $width,
            'height' => $height,
            'bytes' => (int) @filesize($source),
            'mtime' => (int) @filemtime($source),
            'svg' => $ext === 'svg',
        ), $head);
    }

    /** ?api=warm — прогрев кеша по списку размеров, ответ — JSON. */
    function iar_api_warm($get, $server, $configFile, $head)
    {
        $src = null;
        if (isset($get['src']) && is_string($get['src'])) {
            $src = trim($get['src']);
        } elseif (isset($get['name']) && is_string($get['name'])) {
            $src = trim($get['name']);
        }
        if ($src === null || $src === '') {
            return iar_api_fail(400, "Parameter 'src' is required.", $head);
        }

        $sizesRaw = isset($get['sizes']) && is_string($get['sizes']) ? trim($get['sizes']) : '';
        if ($sizesRaw === '') {
            return iar_api_fail(400, "Parameter 'sizes' is required, e.g. 800x600,320x240.", $head);
        }

        $fm = '';
        if (isset($get['fm']) && is_string($get['fm'])) {
            $fm = strtolower(trim($get['fm']));
            if ($fm !== '' && !in_array($fm, array('jpg', 'jpeg', 'png', 'webp', 'avif'), true)) {
                return iar_api_fail(400, "Parameter 'fm' must be one of: jpg, jpeg, png, webp, avif.", $head);
            }
        }

        $specs = array();
        foreach (explode(',', $sizesRaw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^(\d*)x(\d*)$/', $part, $m) !== 1) {
                return iar_api_fail(400, "Invalid size '" . $part . "', expected WxH (e.g. 800x600).", $head);
            }
            $w = (int) $m[1];
            $h = (int) $m[2];
            if ($w <= 0 && $h <= 0) {
                return iar_api_fail(400, "Invalid size '" . $part . "', width or height must be positive.", $head);
            }
            $specs[] = array('w' => $w, 'h' => $h);
        }
        if ($specs === array()) {
            return iar_api_fail(400, "Parameter 'sizes' is required, e.g. 800x600,320x240.", $head);
        }
        if (count($specs) > IAR_API_MAX_SIZES) {
            return iar_api_fail(400, 'Too many sizes: at most ' . IAR_API_MAX_SIZES . ' per request.', $head);
        }

        try {
            list($cfg, $route, $source) = iar_api_resolve($src, $configFile);
        } catch (IarLegacyError $e) {
            return iar_api_fail($e->status(), $e->publicMessage(), $head);
        }
        if (!is_file($source)) {
            return iar_api_fail(404, 'Source not found.', $head);
        }

        // Плану нужен «чистый» GET: условные заголовки браузера не должны
        // превращать прогрев в 304, а редирект — скрывать путь файла.
        $warmServer = $server;
        $warmServer['REQUEST_METHOD'] = 'GET';
        unset($warmServer['HTTP_IF_NONE_MATCH'], $warmServer['HTTP_IF_MODIFIED_SINCE']);
        $warmCfg = $cfg;
        $warmCfg['redirect_to_cache'] = false;
        $warmCfg['disable_cache'] = false;

        $generated = array();
        $failed = array();
        foreach ($specs as $spec) {
            $req = array('name' => $route['name']);
            if ($spec['w'] > 0) {
                $req['w'] = (string) $spec['w'];
            }
            if ($spec['h'] > 0) {
                $req['h'] = (string) $spec['h'];
            }
            if ($fm !== '') {
                $req['fm'] = $fm;
            }

            try {
                $response = iar_legacy_plan($req, $warmServer, $warmCfg);
            } catch (Exception $e) {
                $failed[] = array(
                    'w' => $spec['w'], 'h' => $spec['h'],
                    'error' => $e->getMessage(),
                );
                continue;
            }

            $file = isset($response['file']) ? $response['file'] : null;
            if ($response['status'] >= 400 || $file === null) {
                // Например, редирект на оригинал при серверном сбое генерации:
                // в кеш ничего не записалось — это не успех.
                $failed[] = array(
                    'w' => $spec['w'], 'h' => $spec['h'],
                    'status' => (int) $response['status'],
                    'error' => trim((string) $response['body']),
                );
                continue;
            }
            $generated[] = array(
                'w' => $spec['w'],
                'h' => $spec['h'],
                'status' => (int) $response['status'],
                'hit' => iar_api_header($response, 'X-Iar-Cache') === 'hit',
                'bytes' => $file !== null && is_file($file) ? (int) filesize($file) : 0,
            );
        }

        $payload = array(
            'ok' => true,
            'src' => $route['name'],
            'generated' => $generated,
            'failed' => $failed,
        );
        if ($fm !== '') {
            $payload['fm'] = $fm;
        }

        return iar_api_json(200, $payload, $head);
    }

    /**
     * Точка входа API (вызывается из index.php).
     *
     * @param array<string,mixed> $get
     * @param array<string,mixed> $server
     * @return int HTTP-статус ответа
     */
    function iar_api_run($get, $server, $configFile)
    {
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : 'GET';
        $head = $method === 'HEAD';
        if ($method !== 'GET' && $method !== 'HEAD') {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }

            return iar_api_fail(405, 'Method not allowed.', $head);
        }

        $api = isset($get['api']) && is_string($get['api']) ? strtolower(trim($get['api'])) : '';
        if ($api === 'info') {
            return iar_api_info($get, $configFile, $head);
        }
        if ($api === 'warm') {
            return iar_api_warm($get, $server, $configFile, $head);
        }

        return iar_api_fail(400, "Unknown api: use api=info or api=warm.", $head);
    }
}
