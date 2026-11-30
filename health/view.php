<?php

/**
 * Оформление панели: строгое, без скруглений, теней и градиентов.
 * Одна колонка, таблицы с линейками, моноширинные значения.
 *
 * Всё в одном файле и без внешних запросов: ни CDN, ни шрифтов, ни
 * JavaScript. Логотип — встроенный SVG, поэтому CSP может быть жёстким.
 */

if (!function_exists('iar_health_e')) {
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
.tree { list-style: none; margin: 0; padding: 0; border: 1px solid #cccccc; }
.tree ul { list-style: none; margin: 0; padding: 0 0 0 18px; border-left: 1px dotted #bbbbbb; }
.tree li { margin: 0; }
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

    /** Секция 3. */
    function iar_health_render_cache($data)
    {
        $totals = $data['totals'];
        $scan = $data['scan'];

        iar_health_section(3, 'Объём кеша по оригинальным путям',
            'Дерево построено по путям оригиналов: вес каждой папки — сумма всех её вложенных файлов. '
            . 'Тяжёлые узлы сверху. Имя кеш-файла хранит только хеш пути, поэтому пути восстанавливаются '
            . 'обходом корня оригиналов.');

        echo '<table>'
            . '<tr><th>Всего вариантов</th><th>Объём кеша</th><th>Оригиналов найдено</th><th>Каталог кеша</th></tr>'
            . '<tr class="total"><td>' . (int) $totals['files'] . '</td>'
            . '<td class="v">' . iar_health_e(iar_health_bytes($totals['bytes'])) . '</td>'
            . '<td>' . (int) $scan['originals'] . ' (' . iar_health_e(iar_health_bytes($scan['original_bytes'])) . ')</td>'
            . '<td class="note">' . iar_health_e($scan['cache_dir'])
            . ($scan['writable'] ? '' : ' — нет прав на запись') . '</td></tr></table>';

        if ($totals['by_extension'] !== array()) {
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
            iar_health_render_tree($data['tree']['children'], $totals['bytes']);
            echo '</li></ul>';
        }
    }

    function iar_health_render_tree($children, $totalBytes)
    {
        if ($children === array()) {
            return;
        }

        echo '<ul>';
        foreach ($children as $node) {
            $share = $totalBytes > 0 ? round($node['bytes'] * 100 / $totalBytes, 1) : 0;
            $isDir = $node['children'] !== array();
            $class = $isDir ? 'dir' : 'file';
            echo '<li><div class="node ' . $class . '">'
                . '<span class="name">' . iar_health_e($node['name']) . ($isDir ? '/' : '') . '</span>'
                . '<span class="cnt">' . (int) $node['files'] . ' ф.</span>'
                . '<span class="size">' . iar_health_e(iar_health_bytes($node['bytes'])) . '</span>'
                . '<span class="pct">' . iar_health_e($share) . ' %</span>'
                . '<span class="bar"><i style="width:' . iar_health_e(min(100, $share)) . '%"></i></span>'
                . '</div>';
            iar_health_render_tree($node['children'], $totalBytes);
            echo '</li>';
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
}
