<?php

/**
 * Секция 1: что умеет этот PHP и какие настройки сжатия здесь лучшие.
 *
 * Правило панели: сначала возможности, потом настройки. Рекомендация
 * выдаётся только под то, что реально есть в окружении, и всегда с
 * готовой строкой для config.php — чтобы не угадывать имя ключа.
 *
 * Ничего не требует сверх GD и zlib: остальные расширения показаны как
 * необязательные, их отсутствие — не ошибка.
 */

if (!function_exists('iar_health_capabilities')) {
    /**
     * @return array{groups:array,recommend:array,engine:string,formats:array}
     */
    function iar_health_capabilities($cfg)
    {
        $gd = function_exists('gd_info') ? gd_info() : array();
        $zlib = extension_loaded('zlib');
        $imagick = extension_loaded('imagick') && class_exists('Imagick');
        $losslessWebp = defined('IMG_WEBP_LOSSLESS');
        $modern = PHP_VERSION_ID >= 80100 && is_file(dirname(__DIR__) . '/vendor/autoload.php');

        $groups = array();

        $groups[] = array(
            'title' => 'Среда выполнения',
            'rows' => array(
                iar_health_row('PHP', PHP_VERSION, PHP_VERSION_ID >= 70000 ? 'ok' : 'bad',
                    'Минимум для IAR — 7.0; основной движок включается с 8.1.'),
                iar_health_row('Движок IAR', $modern ? 'основной (Intervention)' : 'legacy (чистый GD)', 'info',
                    $modern ? 'PHP ≥ 8.1 и есть vendor/autoload.php.' : 'Работает без Composer и зависимостей.'),
                iar_health_row('Интерфейс', PHP_SAPI, 'info', 'Способ запуска PHP.'),
                iar_health_row('memory_limit', (string) ini_get('memory_limit'), 'info',
                    'GD держит распакованную картинку в памяти: ~4 байта на пиксель.'),
                iar_health_row('max_execution_time', (string) ini_get('max_execution_time'), 'info',
                    'Лимит на генерацию одного варианта; на попадание в кеш не влияет.'),
            ),
        );

        $gdVersion = isset($gd['GD Version']) ? $gd['GD Version'] : 'нет';
        $groups[] = array(
            'title' => 'Обязательные библиотеки',
            'rows' => array(
                iar_health_row('GD', $gd === array() ? 'не установлено' : $gdVersion, $gd === array() ? 'bad' : 'ok',
                    'Без GD растер не ресайзится: IAR будет отдавать оригиналы.'),
                iar_health_row('zlib', $zlib ? 'есть' : 'нет', $zlib ? 'ok' : 'warn',
                    'Нужен для перепаковки PNG (png_optimize). Без него шаг просто пропускается.'),
                iar_health_row('deflate_init / deflate_add', function_exists('deflate_init') ? 'есть' : 'нет (PHP < 7.0)',
                    function_exists('deflate_init') ? 'ok' : 'warn',
                    'Позволяет выбрать стратегию FILTERED; иначе используется gzcompress уровня 9.'),
            ),
        );

        $formats = array();
        $formats[] = iar_health_format('JPEG', function_exists('imagecreatefromjpeg'), function_exists('imagejpeg'),
            'Базовый формат, есть всегда.');
        $formats[] = iar_health_format('PNG', function_exists('imagecreatefrompng'), function_exists('imagepng'),
            'Прозрачность и графика без потерь.');
        $formats[] = iar_health_format('GIF', function_exists('imagecreatefromgif'), function_exists('imagegif'),
            'Анимация сохраняется только без смены формата.');
        $formats[] = iar_health_format('WebP', function_exists('imagecreatefromwebp'), function_exists('imagewebp'),
            'Даёт −25…−35 % к JPEG при том же качестве. Нужен GD со сборкой WebP.');
        $formats[] = iar_health_format('AVIF', function_exists('imagecreatefromavif'), function_exists('imageavif'),
            'Ещё −20 % к WebP, но кодирование заметно медленнее.');
        $formats[] = array(
            'name' => 'SVG → растр', 'read' => $imagick, 'write' => $imagick,
            'status' => $imagick ? 'ok' : 'warn',
            'note' => 'Требуется ext-imagick. Без него SVG отдаётся как есть (это безопасно).',
        );

        $groups[] = array('title' => 'Форматы: чтение и запись', 'formats' => $formats);

        $groups[] = array(
            'title' => 'Режимы кодирования',
            'rows' => array(
                iar_health_row('Настоящий lossless WebP', $losslessWebp ? 'доступен (IMG_WEBP_LOSSLESS)' : 'недоступен',
                    $losslessWebp ? 'ok' : 'warn',
                    $losslessWebp
                        ? 'Появился в PHP 8.1. Только он даёт побитово те же пиксели.'
                        : 'Качество 100 — это НЕ lossless. Режим lossless здесь работает только для PNG.'),
                iar_health_row('Прогрессивный JPEG', function_exists('imageinterlace') ? 'есть' : 'нет',
                    function_exists('imageinterlace') ? 'ok' : 'warn',
                    'Тот же вес, но картинка проявляется сразу крупными блоками.'),
                iar_health_row('Палитра PNG', function_exists('imagetruecolortopalette') ? 'есть' : 'нет',
                    function_exists('imagetruecolortopalette') ? 'ok' : 'warn',
                    'Резко уменьшает графику, но это потеря цветов: только по порогу размера.'),
                iar_health_row('Фильтры PNG', defined('IMG_PNG_ALL_FILTERS') ? 'доступны' : 'нет',
                    'info', 'GD выбирает фильтр сам; уровень сжатия задаётся отдельно.'),
                iar_health_row('ext-imagick', $imagick ? 'есть' : 'нет', 'info',
                    'Необязателен: нужен только для растеризации SVG.'),
                iar_health_row('ext-exif', extension_loaded('exif') ? 'есть' : 'нет', 'info',
                    'Не требуется: метаданные удаляются разбором сегментов, без чтения EXIF.'),
            ),
        );

        return array(
            'groups' => $groups,
            'recommend' => iar_health_recommend($cfg, $gd, $zlib, $losslessWebp, $formats),
            'engine' => $modern ? 'основной' : 'legacy',
            'formats' => $formats,
        );
    }

    function iar_health_row($name, $value, $status, $note)
    {
        return array('name' => $name, 'value' => $value, 'status' => $status, 'note' => $note);
    }

    function iar_health_format($name, $read, $write, $note)
    {
        $status = $read && $write ? 'ok' : ($read || $write ? 'warn' : 'bad');
        if (!$read && !$write && ($name === 'WebP' || $name === 'AVIF')) {
            $status = 'warn';   // необязательный формат, не ошибка установки
        }

        return array('name' => $name, 'read' => $read, 'write' => $write, 'status' => $status, 'note' => $note);
    }

    /**
     * Лучшие доступные настройки. Каждая строка — точное значение для
     * config.php и пометка, надо ли что-то менять.
     */
    function iar_health_recommend($cfg, $gd, $zlib, $losslessWebp, $formats)
    {
        $webpWrite = function_exists('imagewebp');
        $avifWrite = function_exists('imageavif');
        $rows = array();

        $rows[] = iar_health_rec('strip_metadata', true, $cfg,
            'Убирает EXIF/XMP/комментарии. Пиксели не перекодируются, потерь нет.',
            'Экономия зависит от камеры: от 2 до 40 КБ на кадр.');
        $rows[] = iar_health_rec('png_optimize', (bool) $zlib, $cfg,
            $zlib
                ? 'Перепаковка PNG zlib-уровнем 9. Пиксели те же, поток распаковывается в те же строки.'
                : 'Нет zlib — перепаковка невозможна, оставьте false.',
            'На графике −25…−30 %; на фото выигрыша обычно нет.');
        $rows[] = iar_health_rec('jpeg_progressive', function_exists('imageinterlace'), $cfg,
            'Прогрессивный JPEG: вес тот же или меньше, картинка показывается раньше.',
            'Бесплатно, влияет только на порядок вывода.');
        $rows[] = iar_health_rec('auto_format', $webpWrite || $avifWrite, $cfg,
            'Отдавать WebP/AVIF браузерам, которые их принимают (заголовок Accept).',
            'Главный источник экономии: WebP −25…−35 % к JPEG.');
        $rows[] = iar_health_rec('webp_quality', 85, $cfg,
            'Баланс качества и веса для фото. Ниже 80 появляются заметные артефакты.',
            'Это настройка с потерями: она меняет пиксели.');
        if ($avifWrite) {
            $rows[] = iar_health_rec('avif_quality', 75, $cfg,
                'AVIF при том же визуальном качестве весит меньше WebP.',
                'Кодирование медленнее: первый запрос к варианту дороже.');
        }
        $rows[] = iar_health_rec('png_indexed', true, $cfg,
            'Палитра для мелкой графики (иконки, логотипы).',
            'Это потеря цветов, поэтому ограничено порогом ниже.');
        $rows[] = iar_health_rec('png_indexed_threshold', 200, $cfg,
            'Порог в px: палитра только для картинок меньше этой стороны.',
            '0 = всегда; для фото это заметно портит картинку.');
        $rows[] = iar_health_rec('lossless', false, $cfg,
            $losslessWebp
                ? 'true = PNG и WebP без потерь. Для фото вес вырастает в разы.'
                : 'true = без потерь только для PNG: настоящий lossless WebP тут недоступен.',
            'Включайте для графики и схем, не для фотографий.');

        return $rows;
    }

    function iar_health_rec($key, $value, $cfg, $why, $price)
    {
        $current = isset($cfg[$key]) ? $cfg[$key] : null;
        $same = $current === $value;

        return array(
            'key' => $key,
            'value' => $value,
            'current' => $current,
            'line' => "'" . $key . "' => " . iar_health_export($value) . ',',
            'status' => $same ? 'ok' : 'warn',
            'why' => $why,
            'price' => $price,
        );
    }

    function iar_health_export($value)
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return "'" . str_replace("'", "\\'", (string) $value) . "'";
    }
}
