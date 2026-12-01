<?php

/**
 * Оформление панели: строгое, без скруглений, теней и градиентов.
 * Одна колонка, таблицы с линейками, моноширинные значения.
 *
 * Всё в одном файле и без внешних запросов: ни CDN, ни шрифтов.
 * Единственный <script> — автономный Vanilla JS пакетных задач; он
 * выводится только на авторизованной странице и только с одноразовым
 * nonce из Content-Security-Policy (страницы входа/выключения — без
 * скриптов вообще). Логотип — встроенный SVG.
 */

if (!function_exists('iar_health_e')) {
    /** @var string Одноразовый nonce для встроенного скрипта (задаёт index.php). */
    $GLOBALS['iarHealthNonce'] = '';
    /** @var bool Выводить ли скрипт при закрытии страницы. */
    $GLOBALS['iarHealthScriptOn'] = false;

    function iar_health_set_nonce($nonce)
    {
        $GLOBALS['iarHealthNonce'] = (string) $nonce;
    }

    function iar_health_get_nonce()
    {
        return isset($GLOBALS['iarHealthNonce']) ? (string) $GLOBALS['iarHealthNonce'] : '';
    }

    /** Строка CSP панели — чистая функция, её проверяет tests/health.php. */
    function iar_health_csp($nonce)
    {
        return "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-" . $nonce
            . "'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
    }

    function iar_health_e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function iar_health_css()
    {
        return <<<'CSS'
* { box-sizing: border-box; border-radius: 0 !important; }
body { margin: 0; background: #ffffff; color: #111111;
  font: 14px/1.5 -apple-system, "Segoe UI", Arial, sans-serif; }
.wrap { max-width: 1180px; margin: 0 auto; padding: 24px 20px 64px; }
a { color: #0b4f9c; }
header.top { border-bottom: 2px solid #111111; padding-bottom: 16px; margin-bottom: 24px; }
.brand { display: flex; align-items: center; gap: 14px; }
.brand .caption { font-size: 13px; color: #444444; max-width: 640px; margin-top: 4px; }
.brand h1 { font-size: 18px; margin: 0; letter-spacing: 0.02em; text-transform: uppercase; }
.meta { margin-top: 12px; font-size: 12px; color: #555555; }
.meta span { margin-right: 18px; }
h2 { font-size: 15px; text-transform: uppercase; letter-spacing: 0.04em;
  margin: 32px 0 4px; padding: 8px 0; border-bottom: 1px solid #111111; }
h2 .num { display: inline-block; min-width: 26px; }
h3 { font-size: 13px; text-transform: uppercase; letter-spacing: 0.03em;
  margin: 20px 0 6px; color: #333333; }
p.lead { margin: 6px 0 14px; color: #444444; font-size: 13px; }
table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
th, td { border: 1px solid #cccccc; padding: 6px 8px; text-align: left; vertical-align: top; }
th { background: #f2f2f2; font-size: 12px; text-transform: uppercase; letter-spacing: 0.03em; font-weight: 600; }
td.k { width: 250px; }
td.v { width: 210px; font-family: ui-monospace, Consolas, "Courier New", monospace; }
td.note { color: #444444; font-size: 12px; }
tr.total td { background: #f2f2f2; font-weight: 600; }
code, .mono { font-family: ui-monospace, Consolas, "Courier New", monospace; }
code.line { display: block; background: #f6f6f6; border: 1px solid #dddddd; padding: 3px 6px;
  font-size: 12px; white-space: pre; }
.st { font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em; white-space: nowrap; }
.st.ok { color: #1a7f37; }
.st.warn { color: #8a5a00; }
.st.bad { color: #b42318; }
.st.info { color: #555555; }
.box { border: 1px solid #111111; padding: 14px 16px; margin: 16px 0; background: #fbfbfb; }
.box.warn { border-left: 4px solid #8a5a00; }
.box.bad { border-left: 4px solid #b42318; }
.box h4 { margin: 0 0 6px; font-size: 13px; text-transform: uppercase; }
.lastscan { font-size: 13px; color: #444444; margin: 4px 0 10px; }
.lastscan a { margin-left: 12px; }
.actions { border: 1px solid #111111; padding: 12px 14px; margin: 12px 0; background: #fbfbfb;
  display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.actions button { margin-top: 0; }
.actions .hint { font-size: 12px; color: #666666; }
.actions .msg { font-size: 12px; color: #b42318; }
details.menu { display: inline-block; position: relative; }
details.menu > summary { list-style: none; cursor: pointer; display: inline-block;
  padding: 8px 16px; border: 1px solid #111111; background: #ffffff; color: #111111;
  font-size: 13px; text-transform: uppercase; letter-spacing: 0.03em; }
details.menu > summary::-webkit-details-marker { display: none; }
details.menu[open] > summary { background: #111111; color: #ffffff; }
.menu-body { position: absolute; left: 0; top: 100%; z-index: 5; min-width: 320px;
  border: 1px solid #111111; background: #ffffff; padding: 6px; }
.menu-body button { display: block; width: 100%; text-align: left; background: #ffffff;
  color: #111111; border: 1px solid #cccccc; margin: 0 0 6px; text-transform: none;
  letter-spacing: 0; }
.menu-body button:last-child { margin-bottom: 0; }
.wipe-wrap { display: inline-block; }
.wipe-confirm { display: inline-block; margin-left: 8px; font-size: 13px; color: #b42318; }
.wipe-confirm button { margin-top: 0; margin-left: 6px; }
.job { border: 1px solid #111111; padding: 12px 14px; margin: 12px 0; background: #ffffff; }
.job-title { font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 8px; }
.progress { height: 14px; border: 1px solid #111111; background: #eeeeee; margin-bottom: 8px; }
.progress i { display: block; height: 100%; background: #111111; width: 0; }
.job-tele { font-size: 12px; color: #444444; font-family: ui-monospace, Consolas, monospace;
  margin-bottom: 8px; }
.job .controls { display: flex; gap: 8px; }
.job .controls button { margin-top: 0; }
.job-stats td { text-align: center; }
.job-stats th { text-align: center; }
.tree { list-style: none; margin: 0; padding: 0; border: 1px solid #cccccc; }
.tree ul { list-style: none; margin: 0; padding: 0 0 0 18px; border-left: 1px dotted #bbbbbb; }
.tree li { margin: 0; }
.tree details { margin: 0; }
.tree summary.node { list-style: none; cursor: pointer; }
.tree summary.node::-webkit-details-marker { display: none; }
.node { display: flex; align-items: baseline; gap: 10px; padding: 3px 8px; border-bottom: 1px solid #eeeeee; }
.node .name { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.node .size { width: 92px; text-align: right; font-family: ui-monospace, Consolas, monospace; font-size: 12px; }
.node .cnt { width: 76px; text-align: right; color: #666666; font-size: 12px; }
.node .pct { width: 54px; text-align: right; color: #666666; font-size: 12px; }
.node .bar { width: 120px; height: 8px; background: #eeeeee; border: 1px solid #dddddd; }
.node .bar i { display: block; height: 100%; background: #111111; }
.node.dir .name { font-weight: 600; }
.node.file .name { font-weight: 400; color: #333333; }
form.login { max-width: 380px; border: 1px solid #111111; padding: 18px; margin-top: 18px; }
form.login label { display: block; font-size: 12px; text-transform: uppercase; margin-bottom: 6px; }
form.login input[type=password] { width: 100%; padding: 8px; border: 1px solid #111111; font-size: 14px; }
button { margin-top: 12px; padding: 8px 16px; border: 1px solid #111111; background: #111111;
  color: #ffffff; font-size: 13px; text-transform: uppercase; letter-spacing: 0.03em; cursor: pointer; }
button.plain { background: #ffffff; color: #111111; }
.err { border: 1px solid #b42318; border-left-width: 4px; padding: 8px 10px; margin: 12px 0;
  color: #b42318; font-size: 13px; }
.okmsg { border: 1px solid #1a7f37; border-left-width: 4px; padding: 8px 10px; margin: 12px 0; font-size: 13px; }
footer { margin-top: 40px; padding-top: 12px; border-top: 1px solid #cccccc; font-size: 12px; color: #666666; }
.logout { float: right; margin: 0; }
.logout button { margin: 0; }
CSS;
    }

    /** Шапка с логотипом и подписью продукта. */
    function iar_health_header($engine, $authed)
    {
        $token = iar_health_token();
        echo '<header class="top">';
        if ($authed) {
            echo '<form class="logout" method="post" action="">'
                . '<input type="hidden" name="action" value="logout">'
                . '<input type="hidden" name="token" value="' . iar_health_e($token) . '">'
                . '<button class="plain" type="submit">Выйти</button></form>';
        }
        echo '<div class="brand">' . iar_health_logo() . '<div>'
            . '<h1>IAR &middot; диагностика</h1>'
            . '<div class="caption">адаптивная система ресайза и конвертации изображений управления кешем браузера</div>'
            . '</div></div>';
        echo '<div class="meta">'
            . '<span>PHP ' . iar_health_e(PHP_VERSION) . '</span>'
            . '<span>движок: ' . iar_health_e($engine) . '</span>'
            . '<span>время: ' . iar_health_e(date('Y-m-d H:i:s')) . '</span>'
            . '</div></header>';
    }

    /** Логотип: строгий квадратный знак, без скруглений. */
    function iar_health_logo()
    {
        return '<svg width="56" height="56" viewBox="0 0 56 56" role="img" aria-label="IAR">'
            . '<rect x="0" y="0" width="56" height="56" fill="#111111"></rect>'
            . '<rect x="6" y="6" width="44" height="44" fill="none" stroke="#ffffff" stroke-width="2"></rect>'
            . '<text x="28" y="35" text-anchor="middle" fill="#ffffff"'
            . ' font-family="Arial, Helvetica, sans-serif" font-size="18" font-weight="bold"'
            . ' letter-spacing="1">IAR</text>'
            . '</svg>';
    }

    function iar_health_open($title, $engine, $authed)
    {
        $GLOBALS['iarHealthScriptOn'] = $authed && iar_health_get_nonce() !== '';
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . iar_health_e($title) . '</title>'
            . '<style>' . iar_health_css() . '</style></head><body><div class="wrap">';
        iar_health_header($engine, $authed);
    }

    function iar_health_close()
    {
        echo '<footer>IAR &middot; панель диагностики. Страница не индексируется, ответы не кешируются. '
            . 'Кеш картинок можно удалить целиком: варианты пересоздаются при первом обращении.</footer>';
        if (!empty($GLOBALS['iarHealthScriptOn'])) {
            $nonce = iar_health_get_nonce();
            echo '<script' . ($nonce !== '' ? ' nonce="' . iar_health_e($nonce) . '"' : '') . '>'
                . iar_health_js() . '</script>';
        }
        $GLOBALS['iarHealthScriptOn'] = false;
        echo '</div></body></html>';
    }

    function iar_health_status($status)
    {
        $labels = array('ok' => 'ок', 'warn' => 'внимание', 'bad' => 'проблема', 'info' => 'инфо');
        $label = isset($labels[$status]) ? $labels[$status] : $status;

        return '<span class="st ' . iar_health_e($status) . '">' . iar_health_e($label) . '</span>';
    }

    function iar_health_section($number, $title, $lead)
    {
        echo '<h2><span class="num">' . (int) $number . '.</span> ' . iar_health_e($title) . '</h2>';
        if ($lead !== '') {
            echo '<p class="lead">' . iar_health_e($lead) . '</p>';
        }
    }

    /** Секция 1. */
    function iar_health_render_capabilities($caps)
    {
        iar_health_section(1, 'Библиотеки и режимы PHP',
            'Сначала возможности окружения: от них зависит, какие настройки сжатия имеют смысл. '
            . 'Обязательны только GD и zlib, остальное — необязательные улучшения.');

        foreach ($caps['groups'] as $group) {
            echo '<h3>' . iar_health_e($group['title']) . '</h3>';
            if (isset($group['formats'])) {
                echo '<table><tr><th>Формат</th><th>Чтение</th><th>Запись</th><th>Статус</th><th>Что это даёт</th></tr>';
                foreach ($group['formats'] as $format) {
                    echo '<tr><td class="k">' . iar_health_e($format['name']) . '</td>'
                        . '<td>' . ($format['read'] ? 'да' : 'нет') . '</td>'
                        . '<td>' . ($format['write'] ? 'да' : 'нет') . '</td>'
                        . '<td>' . iar_health_status($format['status']) . '</td>'
                        . '<td class="note">' . iar_health_e($format['note']) . '</td></tr>';
                }
                echo '</table>';
                continue;
            }

            echo '<table><tr><th>Параметр</th><th>Значение</th><th>Статус</th><th>Пояснение</th></tr>';
            foreach ($group['rows'] as $row) {
                echo '<tr><td class="k">' . iar_health_e($row['name']) . '</td>'
                    . '<td class="v">' . iar_health_e($row['value']) . '</td>'
                    . '<td>' . iar_health_status($row['status']) . '</td>'
                    . '<td class="note">' . iar_health_e($row['note']) . '</td></tr>';
            }
            echo '</table>';
        }

        echo '<h3>Лучшие доступные настройки сжатия</h3>';
        echo '<p class="lead">Рекомендации рассчитаны под это окружение. Строку из последнего столбца '
            . 'можно скопировать в config.php как есть. Первые три пункта не теряют качество, '
            . 'остальные меняют пиксели — они помечены в пояснении.</p>';
        echo '<table><tr><th>Параметр</th><th>Сейчас</th><th>Рекомендуется</th><th>Статус</th>'
            . '<th>Почему и цена</th><th>Строка для config.php</th></tr>';
        foreach ($caps['recommend'] as $rec) {
            echo '<tr><td class="k mono">' . iar_health_e($rec['key']) . '</td>'
                . '<td class="v">' . iar_health_e(iar_health_export($rec['current'])) . '</td>'
                . '<td class="v">' . iar_health_e(iar_health_export($rec['value'])) . '</td>'
                . '<td>' . iar_health_status($rec['status']) . '</td>'
                . '<td class="note">' . iar_health_e($rec['why']) . ' ' . iar_health_e($rec['price']) . '</td>'
                . '<td><code class="line">' . iar_health_e($rec['line']) . '</code></td></tr>';
        }
        echo '</table>';
    }

    /** Секция 2. */
    function iar_health_render_config($report)
    {
        iar_health_section(2, 'Параметры конфигурации',
            'Показаны действующие значения — с учётом config.local.php и валидации. '
            . 'Столбец «в конфиге» отмечает параметры, заданные явно; остальные взяты по умолчанию.');

        if ($report['unknown'] !== array()) {
            echo '<div class="box warn"><h4>Неизвестные ключи в конфиге</h4>'
                . '<p class="lead">Эти имена не используются обработчиком. Чаще всего это опечатка — '
                . 'параметр молча не работает.</p><table><tr><th>Ключ</th><th>Значение</th></tr>';
            foreach ($report['unknown'] as $row) {
                echo '<tr><td class="k mono">' . iar_health_e($row['key']) . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_export($row['value'])) . '</td></tr>';
            }
            echo '</table></div>';
        }

        foreach ($report['groups'] as $group) {
            echo '<h3>' . iar_health_e($group['title']) . '</h3>';
            echo '<table><tr><th>Ключ</th><th>Действует</th><th>В конфиге</th>'
                . '<th>Как работает</th><th>Цена и риск</th></tr>';
            foreach ($group['rows'] as $row) {
                $value = is_array($row['value']) ? implode(', ', $row['value']) : iar_health_export($row['value']);
                if ($row['key'] === 'health_password') {
                    $value = (string) $row['value'];
                }
                echo '<tr><td class="k mono">' . iar_health_e($row['key']) . '<br>'
                    . '<span class="note">' . iar_health_e($row['title']) . '</span></td>'
                    . '<td class="v">' . iar_health_e($value) . '</td>'
                    . '<td>' . ($row['overridden'] ? 'да' : '<span class="st info">умолчание</span>') . '</td>'
                    . '<td class="note">' . iar_health_e($row['note']) . '</td>'
                    . '<td class="note">' . iar_health_e($row['price']) . '</td></tr>';
            }
            echo '</table>';
        }

        if ($report['fingerprint'] !== '') {
            echo '<p class="lead">Отпечаток настроек в именах кеш-файлов: <code>'
                . iar_health_e($report['fingerprint']) . '</code>. '
                . 'Смена любого параметра качества или сжатия меняет этот отпечаток, '
                . 'и браузер получает новые файлы вместо старых.</p>';
        }
    }

    // =========================================================================
    // Секция 3: действия, задача, аналитика, дерево
    // =========================================================================

    /** Строка «последнее сканирование» + ссылка на экспорт JSON. */
    function iar_health_render_lastscan($data)
    {
        if (!empty($data['no_scan'])) {
            echo '<div class="box"><h4>Сканирование ещё не запускалось</h4>'
                . '<p class="lead">Нажмите «Сканировать кеш»: обновление идёт небольшими пачками '
                . 'и не блокирует открытие страницы. Результат сохранится с датой — '
                . 'следующие загрузки панели будут мгновенными.</p></div>';

            return;
        }

        $ago = '';
        if (!empty($data['scanned_at_unix'])) {
            $delta = max(0, time() - (int) $data['scanned_at_unix']);
            if ($delta < 60) {
                $ago = ' (только что)';
            } elseif ($delta < 3600) {
                $ago = ' (' . (int) floor($delta / 60) . ' мин. назад)';
            } elseif ($delta < 86400) {
                $ago = ' (' . (int) floor($delta / 3600) . ' ч. назад)';
            } else {
                $ago = ' (' . (int) floor($delta / 86400) . ' дн. назад)';
            }
        }

        echo '<p class="lastscan">Последнее сканирование: <strong>'
            . iar_health_e(isset($data['scanned_at']) ? $data['scanned_at'] : '')
            . iar_health_e($ago)
            . '</strong> · режим <code>' . iar_health_e(isset($data['mode']) ? $data['mode'] : '')
            . '</code> · конфиг <code>' . iar_health_e(isset($data['cfg_fingerprint']) ? $data['cfg_fingerprint'] : '')
            . '</code>'
            . '<a href="?export=scan">Скачать JSON-отчёт</a></p>';
    }

    /** Блок кнопок действий над деревом. */
    function iar_health_render_actions($data, $job)
    {
        $init = array(
            'token' => iar_health_token(),
            'job' => $job !== null && function_exists('iar_health_job_view') ? iar_health_job_view($job) : null,
            'hasScan' => empty($data['no_scan']),
        );
        $initJson = json_encode($init, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        echo '<div class="actions" id="iar-actions" data-init="' . iar_health_e($initJson) . '">'
            . '<button type="button" id="iar-btn-scan">Сканировать кеш</button>'
            . '<details class="menu" id="iar-menu-clean"><summary>Очистка кеша</summary><div class="menu-body">'
            . '<button type="button" data-mode="clean_invalid">Все неактуальные (удалённые + устаревшие)</button>'
            . '<button type="button" data-mode="clean_orphans">Только удалённые оригиналы (сироты)</button>'
            . '<button type="button" data-mode="clean_stale">Только устаревшие версии</button>'
            . '</div></details>'
            . '<span class="wipe-wrap"><button type="button" id="iar-btn-wipe">Полная очистка кеша</button>'
            . '<span class="wipe-confirm" id="iar-wipe-confirm" hidden>Удалить все варианты?'
            . '<button type="button" class="plain" id="iar-wipe-yes">Да, очистить всё</button>'
            . '<button type="button" class="plain" id="iar-wipe-no">Отмена</button></span></span>'
            . '<span class="hint">для действий нужен JavaScript</span>'
            . '<span class="msg" id="iar-msg"></span>'
            . '</div>';
    }

    /** Панель выполняющейся задачи: прогресс, телеметрия, счётчики, управление. */
    function iar_health_render_job($job)
    {
        if ($job === null || !function_exists('iar_health_job_view') || !function_exists('iar_health_job_progress')) {
            return;
        }
        $view = iar_health_job_view($job);
        if ($view === null) {
            return;
        }
        $progress = iar_health_job_progress($job);
        $totals = $view['totals'];

        echo '<div class="job" id="iar-job">'
            . '<div class="job-title" id="iar-job-title">' . iar_health_e(iar_health_job_title($view)) . '</div>'
            . '<div class="progress"><i id="iar-bar" style="width:' . iar_health_e($progress[0]) . '%"></i></div>'
            . '<div class="job-tele"><span id="iar-pct">' . iar_health_e($progress[0]) . ' %</span> · '
            . '<span id="iar-tele-parts">' . iar_health_e(iar_health_job_tele($view)) . '</span></div>'
            . '<table class="job-stats"><tr>'
            . '<th>Проверено</th><th>Без оригинала</th><th>Устаревшие (оригинал)</th>'
            . '<th>Устаревшие (конфиг)</th><th>Актуальные</th><th>Удалено</th></tr><tr id="iar-stats">'
            . iar_health_job_stats_cells($totals)
            . '</tr></table>'
            . '<div class="controls">'
            . '<button type="button" class="plain" id="iar-btn-pause">' . ($view['status'] === 'paused' ? 'Продолжить' : 'Пауза') . '</button>'
            . '<button type="button" class="plain" id="iar-btn-cancel">Отменить</button>'
            . '</div>'
            . '<p class="lead">Если закрыть страницу, задача продолжится при следующем открытии панели.</p>'
            . '</div>';
    }

    function iar_health_job_title($view)
    {
        $modes = array(
            'scan' => 'Сканирование кеша',
            'clean_invalid' => 'Очистка кеша (все неактуальные)',
            'clean_orphans' => 'Очистка кеша (только удалённые оригиналы)',
            'clean_stale' => 'Очистка кеша (только устаревшие версии)',
            'wipe' => 'Полная очистка кеша',
        );
        $name = isset($modes[$view['mode']]) ? $modes[$view['mode']] : $view['mode'];
        $phases = array(
            'scan_originals' => 'обход оригиналов',
            'list_cache' => 'листинг кеша',
            'process_buckets' => 'сверка и классификация',
            'finalize' => 'сборка отчёта',
            'wipe_precount' => 'подсчёт файлов',
            'wipe' => 'удаление',
            'done' => 'готово',
        );
        $phase = isset($phases[$view['phase']]) ? $phases[$view['phase']] : $view['phase'];

        $title = 'Выполняется: ' . $name . ' · фаза ' . $view['phase_index'] . '/' . $view['phase_total']
            . ' (' . $phase . ')';
        if ($view['phase'] === 'process_buckets' && isset($view['bucket']) && $view['bucket'] !== null) {
            $title .= ', бакет ' . (int) $view['bucket'] . '/' . (int) $view['bucket_total'];
        }

        return $title;
    }

    function iar_health_job_tele($view)
    {
        $reg = $view['reg'];
        $parts = array(
            'пачка: ' . (int) $reg['batch_size'] . ' ф./тик',
            'тик: ' . (int) $reg['tick_ms'] . ' мс',
            'ОЗУ: ' . iar_health_bytes((int) $reg['mem_used']) . ' / ' . iar_health_bytes((int) $reg['mem_limit']),
            'в работе: ' . gmdate('H:i:s', (int) $view['elapsed_s']),
        );
        if ($reg['stopped_by'] !== '') {
            $parts[] = 'останов: ' . $reg['stopped_by'];
        }
        if (!$view['progress_known']) {
            $parts[] = 'прогресс ≈';
        }

        return implode(' · ', $parts);
    }

    function iar_health_job_stats_cells($totals)
    {
        $get = function ($key) use ($totals) {
            return isset($totals[$key]) ? (int) $totals[$key] : 0;
        };
        $stale = $get('stale_source_files') + $get('stale_config_files');

        return '<td>' . $get('checked_files') . ' шт.<br>' . iar_health_bytes($get('checked_bytes')) . '</td>'
            . '<td>' . $get('orphan_files') . ' шт.<br>' . iar_health_bytes($get('orphan_bytes')) . '</td>'
            . '<td>' . $get('stale_source_files') . ' шт.<br>' . iar_health_bytes($get('stale_source_bytes')) . '</td>'
            . '<td>' . $get('stale_config_files') . ' шт.<br>' . iar_health_bytes($get('stale_config_bytes')) . '</td>'
            . '<td>' . $get('valid_files') . ' шт.<br>' . iar_health_bytes($get('valid_bytes')) . '</td>'
            . '<td>' . $get('deleted_files') . ' шт.<br>' . iar_health_bytes($get('deleted_bytes')) . '</td>';
    }

    /** Секция 3. $inner=true — без обёртки #sec3 (для AJAX-ответа done). */
    function iar_health_render_cache($data, $job = null, $inner = false)
    {
        $totals = $data['totals'];
        $scan = $data['scan'];
        $isSnapshot = !empty($data['schema']);

        if (!$inner) {
            echo '<div id="sec3">';
        }

        iar_health_section(3, 'Объём кеша по оригинальным путям',
            'Дерево построено по путям оригиналов: вес каждой папки — сумма всех её вложенных файлов. '
            . 'Тяжёлые узлы сверху. Имя кеш-файла хранит только хеш пути, поэтому пути восстанавливаются '
            . 'сканированием корня оригиналов.');

        iar_health_render_lastscan($data);
        iar_health_render_actions($data, $job);
        iar_health_render_job($job);

        echo '<table>'
            . '<tr><th>Всего вариантов</th><th>Объём кеша</th><th>Оригиналов найдено</th><th>Каталог кеша</th></tr>'
            . '<tr class="total"><td>' . (int) $totals['files'] . '</td>'
            . '<td class="v">' . iar_health_e(iar_health_bytes($totals['bytes'])) . '</td>'
            . '<td>' . (int) $scan['originals'] . ' (' . iar_health_e(iar_health_bytes($scan['original_bytes'])) . ')</td>'
            . '<td class="note">' . iar_health_e($scan['cache_dir'])
            . ($scan['writable'] ? '' : ' — нет прав на запись') . '</td></tr></table>';

        // Квота cache_max_size (0 = без ограничения) — показываем использование и перерасход.
        $iarHealthQuota = isset($data['quota']) ? (int) $data['quota'] : 0;
        if ($iarHealthQuota > 0) {
            $iarHealthOver = (int) $totals['bytes'] - $iarHealthQuota;
            $iarHealthPct = round((int) $totals['bytes'] * 100 / $iarHealthQuota, 1);
            echo '<p class="lead">Квота: ' . iar_health_e(iar_health_bytes($iarHealthQuota))
                . ' — занято ' . iar_health_e($iarHealthPct) . ' %.</p>';
            if ($iarHealthOver > 0) {
                echo '<div class="box warn"><h4>Кеш превысил квоту</h4><p class="lead">Лишних на '
                    . iar_health_e(iar_health_bytes($iarHealthOver))
                    . '. Самые старые варианты удалит cron: <code>php tools/cache.php enforce</code>'
                    . ' (см. docs/cache.md).</p></div>';
            }
        }

        if ($isSnapshot) {
            iar_health_render_health_summary($data);
        }

        if ($totals['by_extension'] !== array()) {
            if ($isSnapshot && !empty($data['by_extension_cache'])) {
                iar_health_render_by_ext_cache($data);
            } else {
                echo '<h3>По форматам</h3><table><tr><th>Формат</th><th>Файлов</th><th>Объём</th><th>Доля</th></tr>';
                $exts = $totals['by_extension'];
                uasort($exts, function ($a, $b) {
                    return $a['bytes'] < $b['bytes'] ? 1 : -1;
                });
                foreach ($exts as $ext => $stat) {
                    $share = $totals['bytes'] > 0 ? round($stat['bytes'] * 100 / $totals['bytes'], 1) : 0;
                    echo '<tr><td class="k mono">' . iar_health_e($ext === '' ? '(без расширения)' : $ext) . '</td>'
                        . '<td>' . (int) $stat['files'] . '</td>'
                        . '<td class="v">' . iar_health_e(iar_health_bytes($stat['bytes'])) . '</td>'
                        . '<td class="v">' . iar_health_e($share) . ' %</td></tr>';
                }
                echo '</table>';
            }
        }

        if ($isSnapshot) {
            iar_health_render_analytics($data);
        }

        if ($totals['orphan_files'] > 0) {
            echo '<div class="box warn"><h4>Кеш без оригинала</h4><p class="lead">'
                . (int) $totals['orphan_files'] . ' файл(ов) на '
                . iar_health_e(iar_health_bytes($totals['orphan_bytes']))
                . ': оригинал удалён, перемещён или не попал в обход. Такие варианты можно удалить — '
                . 'они больше не будут запрошены.</p></div>';
        }

        if ($data['limits']['originals_truncated'] || $data['limits']['cache_truncated']) {
            echo '<div class="box bad"><h4>Обход ограничен</h4><p class="lead">'
                . 'Достигнут лимит (' . (int) $data['limits']['max_originals'] . ' оригиналов / '
                . (int) $data['limits']['max_cache_files'] . ' файлов кеша). Цифры ниже неполные, '
                . 'часть кеша показана как «оригинал удалён».</p></div>';
        }

        echo '<h3>Дерево</h3>';
        if ($totals['files'] === 0) {
            echo '<p class="lead">Кеш пуст: вариантов ещё не создавали или каталог очищен.</p>';
        } else {
            echo '<ul class="tree">';
            echo '<li><div class="node dir"><span class="name">/ — корень оригиналов</span>'
                . '<span class="cnt">' . (int) $totals['files'] . ' ф.</span>'
                . '<span class="size">' . iar_health_e(iar_health_bytes($totals['bytes'])) . '</span>'
                . '<span class="pct">100 %</span><span class="bar"><i style="width:100%"></i></span></div>';
            iar_health_render_tree($data['tree']['children'], $totals['bytes'], 0);
            echo '</li></ul>';
        }

        if (!$inner) {
            echo '</div>';
        }
    }

    /** Сводка здоровья кеша (5 карточек + потенциал очистки). */
    function iar_health_render_health_summary($data)
    {
        $t = $data['totals'];
        $get = function ($key) use ($t) {
            return isset($t[$key]) ? (int) $t[$key] : 0;
        };
        $potential = $get('orphan_bytes') + $get('stale_source_bytes') + $get('stale_config_bytes')
            + $get('stale_temp_bytes') + $get('malformed_bytes');

        echo '<h3>Сводка здоровья кеша</h3>';
        echo '<table><tr><th>Проверено</th><th>Актуальные</th><th>Без оригинала</th>'
            . '<th>Устаревшие (оригинал)</th><th>Устаревшие (конфиг)</th><th>Прочее неактуальное</th></tr><tr>'
            . '<td>' . $get('checked_files') . ' шт.<br>' . iar_health_bytes($get('checked_bytes')) . '</td>'
            . '<td>' . $get('valid_files') . ' шт.<br>' . iar_health_bytes($get('valid_bytes')) . '</td>'
            . '<td>' . $get('orphan_files') . ' шт.<br>' . iar_health_bytes($get('orphan_bytes')) . '</td>'
            . '<td>' . $get('stale_source_files') . ' шт.<br>' . iar_health_bytes($get('stale_source_bytes')) . '</td>'
            . '<td>' . $get('stale_config_files') . ' шт.<br>' . iar_health_bytes($get('stale_config_bytes')) . '</td>'
            . '<td>' . ($get('stale_temp_files') + $get('malformed_files')) . ' шт.<br>'
            . iar_health_bytes($get('stale_temp_bytes') + $get('malformed_bytes')) . '</td>'
            . '</tr></table>';

        if ($potential > 0) {
            $share = $get('checked_bytes') > 0 ? round($potential * 100 / $get('checked_bytes'), 1) : 0;
            echo '<div class="box warn"><h4>Потенциал очистки</h4><p class="lead">Можно безопасно освободить '
                . '<strong>' . iar_health_bytes($potential) . '</strong> (' . iar_health_e($share)
                . ' % объёма кеша): сироты, устаревшие версии, брошенные временные и посторонние файлы.</p></div>';
        }
        if ($get('deleted_files') > 0) {
            echo '<div class="box"><h4>Удалено этой задачей</h4><p class="lead">'
                . $get('deleted_files') . ' файл(ов) на ' . iar_health_bytes($get('deleted_bytes'))
                . ($get('failed_deletes') > 0 ? '; ошибок удаления: ' . $get('failed_deletes') : '')
                . '.</p></div>';
        }
    }

    /** Расширенная таблица форматов кеша (с разбивкой по состоянию). */
    function iar_health_render_by_ext_cache($data)
    {
        $rows = $data['by_extension_cache'];
        uasort($rows, function ($a, $b) {
            return $a['bytes'] < $b['bytes'] ? 1 : -1;
        });

        $totalBytes = 0;
        $modernBytes = 0;
        foreach ($rows as $ext => $row) {
            $totalBytes += (int) $row['bytes'];
            if ($ext === 'webp' || $ext === 'avif') {
                $modernBytes += (int) $row['bytes'];
            }
        }

        echo '<h3>Кеш по форматам</h3>';
        echo '<table><tr><th>Формат</th><th>Файлов</th><th>Объём</th><th>Доля</th>'
            . '<th>Средний вес</th><th>Актуальных</th><th>Устаревших</th><th>Без оригинала</th></tr>';
        foreach ($rows as $ext => $row) {
            $share = $totalBytes > 0 ? round($row['bytes'] * 100 / $totalBytes, 1) : 0;
            $files = (int) $row['files'];
            $avg = $files > 0 ? (int) round($row['bytes'] / $files) : 0;
            echo '<tr><td class="k mono">' . iar_health_e($ext) . '</td>'
                . '<td>' . $files . '</td>'
                . '<td class="v">' . iar_health_e(iar_health_bytes($row['bytes'])) . '</td>'
                . '<td class="v">' . iar_health_e($share) . ' %</td>'
                . '<td class="v">' . iar_health_e(iar_health_bytes($avg)) . '</td>'
                . '<td>' . (int) $row['valid'] . '</td>'
                . '<td>' . (int) $row['stale'] . '</td>'
                . '<td>' . (int) $row['orphan'] . '</td></tr>';
        }
        echo '</table>';
        if ($totalBytes > 0) {
            $modernShare = round($modernBytes * 100 / $totalBytes, 1);
            echo '<p class="lead">Доля современных форматов (WebP+AVIF): <strong>'
                . iar_health_e($modernShare) . ' %</strong> объёма кеша.</p>';
        }
    }

    /** Аналитика снимка: оригиналы, даты, профили, раздутые папки, советы. */
    function iar_health_render_analytics($data)
    {
        if (!empty($data['by_extension_originals'])) {
            echo '<h3>Оригиналы по расширениям</h3>';
            echo '<table><tr><th>Формат</th><th>Оригиналов</th><th>Вес</th><th>Покрыто кешем</th>'
                . '<th>Вариантов</th><th>Вариантов на оригинал</th><th>Вес вариантов</th></tr>';
            $rows = $data['by_extension_originals'];
            uasort($rows, function ($a, $b) {
                return $a['bytes'] < $b['bytes'] ? 1 : -1;
            });
            foreach ($rows as $ext => $row) {
                $files = isset($row['files']) ? (int) $row['files'] : 0;
                $cached = isset($row['cached_files']) ? (int) $row['cached_files'] : 0;
                $variants = isset($row['variants']) ? (int) $row['variants'] : 0;
                $pct = $files > 0 ? round($cached * 100 / $files, 1) : 0;
                $perOrig = $files > 0 ? round($variants / $files, 2) : 0;
                echo '<tr><td class="k mono">' . iar_health_e($ext === '' ? '(без расширения)' : $ext) . '</td>'
                    . '<td>' . $files . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes(isset($row['bytes']) ? $row['bytes'] : 0)) . '</td>'
                    . '<td>' . $cached . ' (' . iar_health_e($pct) . ' %)</td>'
                    . '<td>' . $variants . '</td>'
                    . '<td class="v">' . iar_health_e($perOrig) . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes(isset($row['variant_bytes']) ? $row['variant_bytes'] : 0)) . '</td></tr>';
            }
            echo '</table>';
        }

        if (!empty($data['mtime_buckets'])) {
            echo '<h3>Возраст оригиналов (дата последнего редактирования)</h3>';
            $range = isset($data['date_range']) ? $data['date_range'] : array();
            if (!empty($range['oldest']) && !empty($range['newest'])) {
                echo '<p class="lead">Диапазон дат оригиналов: <code>'
                    . iar_health_e(date('Y-m-d', (int) $range['oldest'])) . '</code> — <code>'
                    . iar_health_e(date('Y-m-d', (int) $range['newest'])) . '</code>.</p>';
            }
            echo '<table><tr><th>Период</th><th>Оригиналов</th><th>Вес</th>'
                . '<th>Вариантов в кеше</th><th>Вес вариантов</th></tr>';
            foreach ($data['mtime_buckets'] as $row) {
                echo '<tr><td class="k">' . iar_health_e($row['label']) . '</td>'
                    . '<td>' . (int) $row['originals'] . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['original_bytes'])) . '</td>'
                    . '<td>' . (int) $row['variants'] . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['variant_bytes'])) . '</td></tr>';
            }
            echo '</table>';
        }

        if (!empty($data['cache_age_buckets'])) {
            echo '<h3>Возраст файлов кеша</h3>';
            echo '<table><tr><th>Период</th><th>Файлов</th><th>Вес</th></tr>';
            foreach ($data['cache_age_buckets'] as $row) {
                echo '<tr><td class="k">' . iar_health_e($row['label']) . '</td>'
                    . '<td>' . (int) $row['files'] . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['bytes'])) . '</td></tr>';
            }
            echo '</table>';
        }

        if (!empty($data['profiles'])) {
            echo '<h3>Топ профилей размеров</h3>';
            $unique = isset($data['profiles_unique']) ? (int) $data['profiles_unique'] : 0;
            if ($unique > 0) {
                echo '<p class="lead">Уникальных профилей (WxH): <strong>' . $unique . '</strong>.</p>';
            }
            echo '<table><tr><th>Профиль (WxH)</th><th>Файлов</th><th>Вес</th></tr>';
            foreach ($data['profiles'] as $row) {
                echo '<tr><td class="k mono">' . iar_health_e($row['spec']) . '</td>'
                    . '<td>' . (int) $row['files'] . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['bytes'])) . '</td></tr>';
            }
            echo '</table>';
            if (!empty($data['profiles_overflow']) || $unique < 0) {
                echo '<p class="lead">Профилей слишком много для точного учёта — '
                    . 'проверьте, не генерирует ли вёрстка уникальный размер для каждого окна.</p>';
            }
        }

        if (!empty($data['multipliers'])) {
            $m = $data['multipliers'];
            echo '<p class="lead">Размножение: вариантов на оригинал — <strong>'
                . iar_health_e(isset($m['variants_per_original']) ? $m['variants_per_original'] : 0)
                . '</strong>; «холодных» оригиналов (без единого варианта) — <strong>'
                . (int) (isset($m['cold_originals']) ? $m['cold_originals'] : 0)
                . '</strong>; средний вариант <code>'
                . iar_health_e(iar_health_bytes(isset($m['avg_variant_bytes']) ? $m['avg_variant_bytes'] : 0))
                . '</code> против среднего оригинала <code>'
                . iar_health_e(iar_health_bytes(isset($m['avg_original_bytes']) ? $m['avg_original_bytes'] : 0))
                . '</code>.</p>';
        }

        if (!empty($data['top_bloat'])) {
            echo '<h3>Самые тяжёлые папки</h3>';
            echo '<table><tr><th>Папка</th><th>Файлов</th><th>Вес кеша</th><th>Из них неактуального</th></tr>';
            foreach ($data['top_bloat'] as $row) {
                echo '<tr><td class="k">' . iar_health_e($row['path']) . '/</td>'
                    . '<td>' . (int) $row['files'] . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['bytes'])) . '</td>'
                    . '<td class="v">' . iar_health_e(iar_health_bytes($row['stale_bytes'])) . '</td></tr>';
            }
            echo '</table>';
        }

        if (!empty($data['recommendations'])) {
            echo '<div class="box"><h4>Рекомендации</h4>';
            foreach ($data['recommendations'] as $row) {
                echo '<p class="lead">• ' . iar_health_e($row['text']) . '</p>';
            }
            echo '</div>';
        }
    }

    /**
     * Дерево: папки — сворачиваемые <details>, файлы — обычные узлы;
     * узлы с неактуальными вариантами получают метку.
     */
    function iar_health_render_tree($children, $totalBytes, $depth = 0)
    {
        if ($children === array()) {
            return;
        }

        echo '<ul>';
        foreach ($children as $node) {
            $share = $totalBytes > 0 ? round($node['bytes'] * 100 / $totalBytes, 1) : 0;
            $isDir = $node['children'] !== array();
            $class = $isDir ? 'dir' : 'file';
            $stale = '';
            if (isset($node['stale_bytes']) && (int) $node['stale_bytes'] > 0) {
                $stale = ' <span class="st warn">устарело ' . (int) (isset($node['stale_files']) ? $node['stale_files'] : 0)
                    . ' ф. / ' . iar_health_e(iar_health_bytes($node['stale_bytes'])) . '</span>';
            }
            $bar = '<span class="name">' . iar_health_e($node['name']) . ($isDir ? '/' : '') . '</span>'
                . $stale
                . '<span class="cnt">' . (int) $node['files'] . ' ф.</span>'
                . '<span class="size">' . iar_health_e(iar_health_bytes($node['bytes'])) . '</span>'
                . '<span class="pct">' . iar_health_e($share) . ' %</span>'
                . '<span class="bar"><i style="width:' . iar_health_e(min(100, $share)) . '%"></i></span>';

            if ($isDir) {
                $open = $depth === 0 ? ' open' : '';
                echo '<li><details' . $open . '><summary class="node dir">' . $bar . '</summary>';
                iar_health_render_tree($node['children'], $totalBytes, $depth + 1);
                echo '</details></li>';
            } else {
                echo '<li><div class="node ' . $class . '">' . $bar . '</div></li>';
            }
        }
        echo '</ul>';
    }

    /** Форма входа: один пароль, без логина. */
    function iar_health_render_login($message)
    {
        echo '<h2><span class="num">&middot;</span> Вход в панель</h2>';
        echo '<p class="lead">Панель закрыта паролем. Логин не нужен: пароль задаётся в config.php '
            . 'ключом <code>health_password</code>.</p>';
        if ($message !== '') {
            echo '<div class="err">' . iar_health_e($message) . '</div>';
        }
        echo '<form class="login" method="post" action="">'
            . '<label for="pw">Пароль</label>'
            . '<input id="pw" type="password" name="password" autocomplete="current-password" autofocus>'
            . '<input type="hidden" name="token" value="' . iar_health_e(iar_health_token()) . '">'
            . '<button type="submit">Открыть панель</button>'
            . '</form>';
    }

    /** Пароль не задан: панель выключена и ничего не раскрывает. */
    function iar_health_render_disabled()
    {
        echo '<div class="box bad"><h4>Панель выключена</h4>'
            . '<p class="lead">Пароль не задан, поэтому диагностика недоступна. Это состояние по умолчанию: '
            . 'панель показывает структуру сайта и не должна быть открыта всем.</p>'
            . '<p class="lead">Чтобы включить, добавьте в config.php длинный случайный пароль:</p>'
            . '<code class="line">\'health_password\' =&gt; \'замените-на-длинную-случайную-строку\',</code>'
            . '<p class="lead">После этого обновите страницу. Логин не требуется.</p></div>';
    }

    /**
     * Автономный JS пакетных задач (Vanilla, без внешних запросов).
     * Относительные URL, только addEventListener/свойства onclick,
     * без литералов схем — таково требование tests/health.php к HTML.
     */
    function iar_health_js()
    {
        return <<<'JS'
(function () {
  var box = document.getElementById('iar-actions');
  if (!box) { return; }
  var init = null;
  try { init = JSON.parse(box.getAttribute('data-init')); } catch (e) { return; }
  if (!init) { return; }
  var token = init.token || '';
  var job = init.job || null;
  var timer = null;
  var backoff = 500;

  function byId(id) { return document.getElementById(id); }
  function enc(data) {
    var parts = [];
    for (var k in data) {
      if (Object.prototype.hasOwnProperty.call(data, k)) {
        parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k]));
      }
    }
    return parts.join('&');
  }
  function post(data) {
    data.token = token;
    return fetch(location.pathname, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: enc(data)
    }).then(function (r) { return r.json(); });
  }
  function msg(text) {
    var el = byId('iar-msg');
    if (el) { el.textContent = text || ''; }
  }
  function stop() {
    if (timer) { clearTimeout(timer); timer = null; }
  }
  function schedule(ms) {
    stop();
    timer = setTimeout(tick, ms);
  }
  function statsCells(t) {
    function g(k) { return t && t[k] ? t[k] : 0; }
    function b(k) { return g(k); }
    return '<td>' + g('checked_files') + ' шт.<br>' + fmtBytes(b('checked_bytes')) + '</td>' +
      '<td>' + g('orphan_files') + ' шт.<br>' + fmtBytes(b('orphan_bytes')) + '</td>' +
      '<td>' + g('stale_source_files') + ' шт.<br>' + fmtBytes(b('stale_source_bytes')) + '</td>' +
      '<td>' + g('stale_config_files') + ' шт.<br>' + fmtBytes(b('stale_config_bytes')) + '</td>' +
      '<td>' + g('valid_files') + ' шт.<br>' + fmtBytes(b('valid_bytes')) + '</td>' +
      '<td>' + g('deleted_files') + ' шт.<br>' + fmtBytes(b('deleted_bytes')) + '</td>';
  }
  function fmtBytes(n) {
    var units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
    var v = Number(n) || 0, i = 0;
    while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
    return (i === 0 ? String(Math.round(v)) : v.toFixed(v < 10 ? 2 : 1)) + ' ' + units[i];
  }
  function phaseName(p) {
    var map = {
      scan_originals: 'обход оригиналов', list_cache: 'листинг кеша',
      process_buckets: 'сверка и классификация', finalize: 'сборка отчёта',
      wipe_precount: 'подсчёт файлов', wipe: 'удаление', done: 'готово'
    };
    return map[p] || p;
  }
  function modeName(m) {
    var map = {
      scan: 'Сканирование кеша',
      clean_invalid: 'Очистка кеша (все неактуальные)',
      clean_orphans: 'Очистка кеша (только удалённые оригиналы)',
      clean_stale: 'Очистка кеша (только устаревшие версии)',
      wipe: 'Полная очистка кеша'
    };
    return map[m] || m;
  }
  function show() {
    var panel = byId('iar-job');
    if (!panel || !job) { return; }
    panel.hidden = false;
    var title = byId('iar-job-title');
    if (title) {
      var t = 'Выполняется: ' + modeName(job.mode) + ' · фаза ' +
        job.phase_index + '/' + job.phase_total + ' (' + phaseName(job.phase) + ')';
      if (job.phase === 'process_buckets' && job.bucket !== null && job.bucket !== undefined) {
        t += ', бакет ' + job.bucket + '/' + job.bucket_total;
      }
      title.textContent = t;
    }
    var bar = byId('iar-bar');
    if (bar) { bar.style.width = (job.progress_known ? job.progress : 100) + '%'; }
    var pct = byId('iar-pct');
    if (pct) { pct.textContent = (job.progress_known ? job.progress : '≈') + ' %'; }
    var tele = byId('iar-tele-parts');
    if (tele) {
      var r = job.reg || {};
      var parts = [
        'пачка: ' + (r.batch_size || 0) + ' ф./тик',
        'тик: ' + (r.tick_ms || 0) + ' мс',
        'ОЗУ: ' + fmtBytes(r.mem_used || 0) + ' / ' + fmtBytes(r.mem_limit || 0),
        'в работе: ' + fmtElapsed(job.elapsed_s || 0)
      ];
      if (r.stopped_by) { parts.push('останов: ' + r.stopped_by); }
      if (!job.progress_known) { parts.push('прогресс ≈'); }
      tele.textContent = parts.join(' · ');
    }
    var stats = byId('iar-stats');
    if (stats) { stats.innerHTML = statsCells(job.totals); }
    var pause = byId('iar-btn-pause');
    if (pause) { pause.textContent = job.status === 'paused' ? 'Продолжить' : 'Пауза'; }
  }
  function fmtElapsed(sec) {
    var s = Number(sec) || 0;
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
    function pad(x) { return x < 10 ? '0' + x : String(x); }
    return pad(h) + ':' + pad(m) + ':' + pad(r);
  }
  function finish(html) {
    stop();
    if (html) {
      var sec = byId('sec3');
      if (sec) { sec.innerHTML = html; return; }
    }
    location.reload();
  }
  function tick() {
    if (!job || !job.id) { return; }
    post({ ajax_action: 'job_tick', job_id: job.id }).then(function (res) {
      if (!res || !res.ok) {
        if (res && res.error === 'busy') {
          backoff = Math.min(backoff * 2, 30000);
          schedule(backoff);
          return;
        }
        if (res && res.error === 'no_job') { stop(); msg('Задача не найдена.'); return; }
        stop();
        msg('Ошибка тика.');
        return;
      }
      backoff = 500;
      if (res.job && res.job.status === 'cancelled') { stop(); msg('Отменено.'); return; }
      job = res.job;
      show();
      if (job.done) { finish(res.html); return; }
      schedule(0);
    }).catch(function () {
      backoff = Math.min(backoff * 2, 30000);
      schedule(backoff);
    });
  }
  function start(mode) {
    msg('');
    post({ ajax_action: 'job_start', mode: mode }).then(function (res) {
      if (!res || !res.ok) {
        var err = res && res.error ? res.error : 'ошибка';
        if (err === 'busy') { msg('Задача уже выполняется — дождитесь её окончания.'); return; }
        if (err === 'not_writable') { msg('Нет прав на запись в служебный каталог или кеш.'); return; }
        msg('Не удалось начать: ' + err);
        return;
      }
      job = res.job;
      show();
      schedule(0);
    }).catch(function () { msg('Сеть недоступна — повторим.'); schedule(backoff); });
  }

  var scanBtn = byId('iar-btn-scan');
  if (scanBtn) { scanBtn.onclick = function () { start('scan'); }; }

  var menu = byId('iar-menu-clean');
  if (menu) {
    var modeBtns = menu.querySelectorAll('button[data-mode]');
    for (var i = 0; i < modeBtns.length; i++) {
      (function (btn) {
        btn.onclick = function () {
          menu.open = false;
          start(btn.getAttribute('data-mode'));
        };
      })(modeBtns[i]);
    }
  }

  var wipeBtn = byId('iar-btn-wipe');
  var wipeConfirm = byId('iar-wipe-confirm');
  var wipeYes = byId('iar-wipe-yes');
  var wipeNo = byId('iar-wipe-no');
  if (wipeBtn && wipeConfirm) {
    wipeBtn.onclick = function () { wipeConfirm.hidden = false; };
    if (wipeNo) { wipeNo.onclick = function () { wipeConfirm.hidden = true; }; }
    if (wipeYes) {
      wipeYes.onclick = function () {
        wipeConfirm.hidden = true;
        start('wipe');
      };
    }
  }

  var pauseBtn = byId('iar-btn-pause');
  if (pauseBtn) {
    pauseBtn.onclick = function () {
      if (!job || !job.id) { return; }
      var pausing = job.status !== 'paused';
      post({ ajax_action: 'job_pause', job_id: job.id, pause: pausing ? '1' : '0' })
        .then(function (res) {
          if (!res || !res.ok) { msg('Не удалось переключить паузу.'); return; }
          if (res.job && res.job.status) { job.status = res.job.status; }
          if (pausing) {
            job.status = 'paused';
            stop();
            show();
          } else {
            job.status = 'running';
            show();
            schedule(0);
          }
        }).catch(function () { msg('Сеть недоступна.'); });
    };
  }

  var cancelBtn = byId('iar-btn-cancel');
  if (cancelBtn) {
    cancelBtn.onclick = function () {
      if (!job || !job.id) { return; }
      post({ ajax_action: 'job_cancel', job_id: job.id }).then(function (res) {
        stop();
        job = null;
        var panel = byId('iar-job');
        if (panel) { panel.hidden = true; }
        msg(res && res.ok ? 'Отменено.' : 'Не удалось отменить.');
      }).catch(function () { msg('Сеть недоступна.'); });
    };
  }

  if (job && job.status === 'running') { show(); schedule(0); }
  else if (job && job.status === 'paused') { show(); }
})();
JS;
    }
}
