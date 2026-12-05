<?php

/**
 * Секция 3 (новая): пакетный сканер и очистка кеша, снимок аналитики.
 *
 * Дизайн-документ: docs/plan_panel.md. Ключевые свойства:
 *   - работа ПОРОЦИЯМИ: обход оригиналов → листинг кеша → бакетная сверка
 *     → сборка снимка; каждая фаза обрабатывает не больше одной адаптивной
 *     пачки за HTTP-запрос и сохраняет курсоры в state.json;
 *   - память О(1/16) или О(1/64) от библиотеки: оригиналы и кеш шардируются
 *     по первым hex-символам md5 пути, сверка идёт бакет за бакетом;
 *   - разбор имени кеш-файла самодостаточен: версия, отпечаток настроек,
 *     профиль размера — без чтения содержимого файлов;
 *   - результат — scan-cache.json (schema:1) с датой сканирования: обычная
 *     загрузка /health/ читает снимок и не обходит ФС.
 *
 * Синтаксис PHP 7.0, без Composer. Файл подключается из health/index.php
 * и напрямую из tests/health.php.
 */

if (!function_exists('iar_health_cache_parse')) {
    /**
     * Полный разбор имени кеш-файла с хвоста (имя оригинала может
     * содержать «__» — greedy-хвост берёт последний разделитель перед хешем).
     *
     * @return array|null null = имя не соответствует схеме IAR (malformed)
     */
    function iar_health_cache_parse($name)
    {
        $re = '/^(.*)__([0-9a-f]{32})_([0-9a-f]{32}|[0-9]{1,11}(?:-[0-9]{1,10}){0,2})'
            . '(?:_([0-9a-f]{8}))?\.([A-Za-z0-9]+)$/';
        if (preg_match($re, $name, $m) !== 1) {
            return null;
        }

        $stem = $m[1];
        $cut = strrpos($stem, '__');
        $spec = $cut === false ? $stem : substr($stem, $cut + 2);

        $profile = null;
        $specRe = '/^(\d+)x(\d+)(?:_(?:ct|cr|cb|cl)\d+(?:\.\d+)?p?)?'
            . '(?:_m-(?:resize|cover)(?:-g-(?:top|bottom|left|right|top-left|top-right|bottom-left|bottom-right))?)?$/';
        if (preg_match($specRe, $spec, $sm) === 1) {
            $profile = $sm[1] . 'x' . $sm[2];
        }

        return array(
            'hash' => $m[2],
            'version' => $m[3],
            'fp' => $m[4] === '' ? '' : '_' . $m[4],
            'spec' => $spec,
            'profile' => $profile,
            'ext' => strtolower($m[5]),
        );
    }

    /** Имя временного файла tempnam($dir, 'iar_'): префикс + 6 символов. */
    function iar_health_is_temp_name($name)
    {
        return preg_match('/^iar_[A-Za-z0-9]{6}$/', $name) === 1;
    }

    /**
     * Текущая метка версии для режима конфига — обязан совпадать с
     * CacheKey::version() / iar_legacy_version() (общий кеш двух движков).
     *
     * @param string $mode         cache_invalidation: size|ctime|md5|off
     * @param bool   $static       static_mode
     * @param int    $m            mtime (0 = нет stat)
     * @param int    $s            size
     * @param int    $c            ctime
     * @param string $contentHash  результат md5_file в режиме md5
     */
    function iar_health_version_for($mode, $static, $m, $s, $c, $contentHash = '')
    {
        if ($static || $mode === 'off') {
            return '0';
        }
        if ($mode === 'md5') {
            return $contentHash === '' ? null : $contentHash;
        }

        $version = (string) (int) $m;
        if ($s > 0) {
            $version .= '-' . (int) $s;
        }
        if ($mode === 'ctime' && $c > 0) {
            $version .= '-' . (int) $c;
        }

        return $version;
    }

    /** Куда складывать служебные файлы: <log_dir>/health/. */
    function iar_health_health_dir($cfg)
    {
        $log = isset($cfg['log_dir']) ? rtrim((string) $cfg['log_dir'], '/\\') : '';

        return $log === '' ? '' : $log . '/health';
    }

    function iar_health_snapshot_file($cfg)
    {
        $dir = iar_health_health_dir($cfg);

        return $dir === '' ? '' : $dir . '/scan-cache.json';
    }

    /** @return array|null */
    function iar_health_snapshot_load($cfg)
    {
        $file = iar_health_snapshot_file($cfg);
        if ($file === '' || !is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['schema']) || (int) $data['schema'] !== 1) {
            return null;
        }

        return $data;
    }

    /** Атомарная публикация снимка: temp + rename. */
    function iar_health_snapshot_save($cfg, $snap)
    {
        $file = iar_health_snapshot_file($cfg);
        if ($file === '') {
            return false;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return false;
        }
        $json = json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        $tmp = @tempnam($dir, 'iar_');
        if ($tmp === false) {
            return false;
        }
        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** Пустой view для секции 3, когда снимка ещё нет. */
    function iar_health_empty_view($cfg)
    {
        return array(
            'tree' => array('name' => '/', 'path' => '', 'bytes' => 0, 'files' => 0, 'children' => array(), 'leaf' => false),
            'totals' => array('files' => 0, 'bytes' => 0, 'orphan_files' => 0, 'orphan_bytes' => 0, 'by_extension' => array()),
            'limits' => array('originals_truncated' => false, 'cache_truncated' => false, 'max_originals' => 0, 'max_cache_files' => 0),
            'scan' => array(
                'base' => isset($cfg['base']) ? (string) $cfg['base'] : '',
                'cache_dir' => isset($cfg['cache_dir']) ? (string) $cfg['cache_dir'] : '',
                'originals' => 0,
                'original_bytes' => 0,
                'writable' => isset($cfg['cache_dir']) && is_dir($cfg['cache_dir']) && is_writable($cfg['cache_dir']),
            ),
            'no_scan' => true,
        );
    }

    /**
     * Снимок → форма view старой iar_health_cache_tree() + расширенные
     * блоки аналитики (isset-проверки в view.php держат обратную совместимость).
     */
    function iar_health_snapshot_view($snap)
    {
        $byExtPlain = array();
        if (isset($snap['by_extension_cache'])) {
            foreach ($snap['by_extension_cache'] as $ext => $row) {
                $byExtPlain[$ext] = array(
                    'files' => isset($row['files']) ? (int) $row['files'] : 0,
                    'bytes' => isset($row['bytes']) ? (int) $row['bytes'] : 0,
                );
            }
        }

        $scan = isset($snap['scan']) ? $snap['scan'] : array();

        return array(
            'tree' => isset($snap['tree']) ? $snap['tree'] : array('name' => '/', 'path' => '', 'bytes' => 0, 'files' => 0, 'children' => array(), 'leaf' => false),
            'totals' => array(
                'files' => isset($snap['totals']['files']) ? (int) $snap['totals']['files'] : 0,
                'bytes' => isset($snap['totals']['bytes']) ? (int) $snap['totals']['bytes'] : 0,
                'orphan_files' => isset($snap['totals']['orphan_files']) ? (int) $snap['totals']['orphan_files'] : 0,
                'orphan_bytes' => isset($snap['totals']['orphan_bytes']) ? (int) $snap['totals']['orphan_bytes'] : 0,
                'by_extension' => $byExtPlain,
            ),
            'limits' => array(
                'originals_truncated' => false,
                'cache_truncated' => !empty($snap['truncated']),
                'max_originals' => 0,
                'max_cache_files' => 0,
            ),
            'scan' => array(
                'base' => isset($scan['base']) ? $scan['base'] : '',
                'cache_dir' => isset($scan['cache_dir']) ? $scan['cache_dir'] : '',
                'originals' => isset($scan['originals']) ? (int) $scan['originals'] : 0,
                'original_bytes' => isset($scan['original_bytes']) ? (int) $scan['original_bytes'] : 0,
                'writable' => !empty($scan['writable']),
            ),
            'schema' => 1,
            'no_scan' => false,
            'scanned_at' => isset($snap['scanned_at']) ? $snap['scanned_at'] : '',
            'scanned_at_unix' => isset($snap['scanned_at_unix']) ? (int) $snap['scanned_at_unix'] : 0,
            'duration_ms' => isset($snap['duration_ms']) ? (int) $snap['duration_ms'] : 0,
            'mode' => isset($snap['mode']) ? $snap['mode'] : 'scan',
            'cfg_fingerprint' => isset($snap['cfg_fingerprint']) ? $snap['cfg_fingerprint'] : '',
            'truncated' => !empty($snap['truncated']),
            'by_extension_cache' => isset($snap['by_extension_cache']) ? $snap['by_extension_cache'] : array(),
            'by_extension_originals' => isset($snap['by_extension_originals']) ? $snap['by_extension_originals'] : array(),
            'mtime_buckets' => isset($snap['mtime_buckets']) ? $snap['mtime_buckets'] : array(),
            'cache_age_buckets' => isset($snap['cache_age_buckets']) ? $snap['cache_age_buckets'] : array(),
            'profiles' => isset($snap['profiles']) ? $snap['profiles'] : array(),
            'profiles_overflow' => !empty($snap['profiles_overflow']),
            'profiles_unique' => isset($snap['profiles_unique']) ? (int) $snap['profiles_unique'] : 0,
            'date_range' => isset($snap['date_range']) ? $snap['date_range'] : array('oldest' => null, 'newest' => null),
            'multipliers' => isset($snap['multipliers']) ? $snap['multipliers'] : array(),
            'top_bloat' => isset($snap['top_bloat']) ? $snap['top_bloat'] : array(),
            'recommendations' => isset($snap['recommendations']) ? $snap['recommendations'] : array(),
        );
    }

    // =========================================================================
    // Агрегаты аналитики (живут в state['agg'] и переживают тики)
    // =========================================================================

    function iar_health_agg_init()
    {
        $buckets = array('<24h', '1-7d', '8-30d', '31-90d', '91-365d', '>365d');
        $mtime = array();
        $age = array();
        foreach ($buckets as $label) {
            $mtime[$label] = array('originals' => 0, 'original_bytes' => 0, 'variants' => 0, 'variant_bytes' => 0);
            $age[$label] = array('files' => 0, 'bytes' => 0);
        }

        return array(
            'by_ext_cache' => array(),
            'by_ext_orig' => array(),
            'mtime_buckets' => $mtime,
            'age_buckets' => $age,
            'profiles' => array(),
            'profiles_overflow' => false,
            'top_bloat' => array(),
            'variants' => 0,
            'variant_bytes' => 0,
            'cached_originals' => 0,
            'cold_originals' => 0,
            'orig_mtime_min' => null,
            'orig_mtime_max' => null,
        );
    }

    /** Корзина дат: одинаковая сетка для mtime оригиналов и возраста кеша. */
    function iar_health_date_label($ts)
    {
        $age = time() - (int) $ts;
        if ($age < 86400) {
            return '<24h';
        }
        if ($age < 7 * 86400) {
            return '1-7d';
        }
        if ($age < 30 * 86400) {
            return '8-30d';
        }
        if ($age < 90 * 86400) {
            return '31-90d';
        }
        if ($age < 365 * 86400) {
            return '91-365d';
        }

        return '>365d';
    }

    function iar_health_bucket_add(&$map, $key, $files, $bytes)
    {
        if (!isset($map[$key])) {
            $map[$key] = array('files' => 0, 'bytes' => 0);
        }
        $map[$key]['files'] += $files;
        $map[$key]['bytes'] += $bytes;
    }

    // =========================================================================
    // Общие помощники контекста тика
    // =========================================================================

    /**
     * Контрольная точка пачки: время, память, файлы-флаги.
     * Вызывается каждые 32 операции. true = надо выходить из пачки.
     */
    function iar_health_guard(&$ctx)
    {
        $ctx['since_guard']++;
        $every = isset($ctx['guard_every']) ? (int) $ctx['guard_every'] : 32;
        if ($every < 1) {
            $every = 1;
        }
        if ($ctx['since_guard'] < $every) {
            return false;
        }
        $ctx['since_guard'] = 0;

        if (microtime(true) - $ctx['start'] >= $ctx['budgets']['t_hard']) {
            $ctx['stopped'] = 'time';

            return true;
        }
        $mem = max(memory_get_usage(false), memory_get_usage(true));
        if ($mem >= $ctx['budgets']['m_soft']) {
            $ctx['stopped'] = 'memory';

            return true;
        }
        if (is_file($ctx['flag_cancel'])) {
            $ctx['stopped'] = 'cancel';

            return true;
        }
        if (is_file($ctx['flag_pause'])) {
            $ctx['stopped'] = 'pause';

            return true;
        }

        return false;
    }

    /** Дописать строку в выходной .jsonl (открытие ленивое, позиция в конце). */
    function iar_health_out(&$ctx, $file, $line)
    {
        $path = $ctx['job_dir'] . '/' . $file;
        if (!isset($ctx['fh'][$path])) {
            $h = @fopen($path, 'c+');
            if ($h === false) {
                $ctx['io_errors']++;

                return false;
            }
            fseek($h, 0, SEEK_END);
            $ctx['fh'][$path] = $h;
        }
        fwrite($ctx['fh'][$path], $line . "\n");

        return true;
    }

    /** Прочитать строку входного .jsonl с байтового курсора. */
    function iar_health_in_line(&$ctx, $file, $offset)
    {
        // Однофайловый конвейер: дописанные в этом же тике строки должны быть
        // видны читающему хендлу — сбрасываем буферы дописывающих хендлов.
        foreach ($ctx['fh'] as $handle) {
            fflush($handle);
        }

        $path = $ctx['job_dir'] . '/' . $file;
        if (!isset($ctx['rfh'][$path])) {
            $h = @fopen($path, 'rb');
            if ($h === false) {
                return null;
            }
            $ctx['rfh'][$path] = $h;
        }
        $h = $ctx['rfh'][$path];
        if (fseek($h, $offset) !== 0) {
            return null;
        }
        $line = fgets($h);
        if ($line === false) {
            return null;
        }
        $decoded = json_decode($line, true);

        return array(
            'row' => is_array($decoded) ? $decoded : array(),
            'next' => $offset + strlen($line),
        );
    }

    function iar_health_json_row($row)
    {
        return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // =========================================================================
    // Фаза 1: пакетный обход оригиналов
    // =========================================================================

    /**
     * Обрабатывает не больше одной пачки записей текущей папки.
     * Курсоры: state.cursor.dirs_offset (следующая строка dirs.jsonl),
     * dir_current (текущая папка; null — строку из очереди ещё не читали),
     * dir_entry_index (сколько readdir-записей рассмотрено; resume пропускает
     * ровно их, поэтому первый проход и возобновление неразличимы).
     */
    function iar_health_phase_originals($cfg, &$state, &$ctx)
    {
        $base = isset($cfg['base']) ? rtrim((string) $cfg['base'], '/\\') : '';
        if ($base === '' || !is_dir($base)) {
            $state['phase'] = 'list_cache';

            return;
        }

        $allowed = isset($cfg['allowed']) ? $cfg['allowed'] : array();
        $skip = iar_health_skip_prefixes($cfg);

        // Берём следующую папку из очереди, если текущая закончилась.
        // null — отдельный маркер: '' легитимно означает корень (seed-строка).
        if ($state['cursor']['dir_current'] === null) {
            $got = iar_health_in_line($ctx, 'dirs.jsonl', $state['cursor']['dirs_offset']);
            if ($got === null) {
                $state['phase'] = 'list_cache';

                return;
            }
            $state['cursor']['dir_current'] = isset($got['row']['d']) ? (string) $got['row']['d'] : '';
            $state['cursor']['dirs_offset'] = $got['next'];
            $state['cursor']['dir_entry_index'] = 0;
        }

        $dirRel = $state['cursor']['dir_current'];
        $dirAbs = $dirRel === '' ? $base : $base . '/' . $dirRel;
        $dh = @opendir($dirAbs);
        if ($dh === false) {
            $state['cursor']['dir_current'] = null;
            $state['cursor']['dir_entry_index'] = 0;

            return;
        }

        $resume = (int) $state['cursor']['dir_entry_index'];
        $examined = 0;
        while (($entry = readdir($dh)) !== false) {
            $examined++;
            if ($examined <= $resume) {
                continue;
            }
            // Рассмотренная запись сразу фиксируется в курсоре: прерывание
            // на следующем шаге не приведёт к повторной обработке.
            $state['cursor']['dir_entry_index'] = $examined;

            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $childRel = $dirRel === '' ? $entry : $dirRel . '/' . $entry;
            $childAbs = $base . '/' . $childRel;
            $isDir = is_dir($childAbs);

            if ($isDir) {
                $name = $entry;
                $skipDir = substr($name, 0, 1) === '.' || $name === 'vendor' || $name === 'node_modules';
                if (!$skipDir) {
                    foreach ($skip as $prefix) {
                        if ($prefix !== '' && strpos($childAbs . '/', $prefix . '/') === 0) {
                            $skipDir = true;
                            break;
                        }
                    }
                }
                if (!$skipDir) {
                    iar_health_out($ctx, 'dirs.jsonl', iar_health_json_row(array('d' => $childRel)));
                }
                $ctx['ops']++;
                if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                    closedir($dh);

                    return;
                }
                continue;
            }

            if (!is_file($childAbs)) {
                continue;
            }

            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if ($allowed !== array() && !in_array($ext, $allowed, true)) {
                $ctx['ops']++;
                if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                    closedir($dh);

                    return;
                }
                continue;
            }

            clearstatcache(true, $childAbs);
            $st = @stat($childAbs);
            $ctx['ops']++;

            if ($st !== false) {
                $hash = md5($childRel);
                iar_health_out($ctx, 'orig_' . iar_health_shard_key($hash, $ctx['shard_bits']) . '.jsonl', iar_health_json_row(array(
                    'h' => $hash,
                    'p' => $childRel,
                    'e' => $ext,
                    's' => (int) $st['size'],
                    'm' => (int) $st['mtime'],
                    'c' => (int) $st['ctime'],
                )));

                $state['totals']['originals']++;
                $state['totals']['original_bytes'] += (int) $st['size'];

                $agg = &$state['agg'];
                if (!isset($agg['by_ext_orig'][$ext])) {
                    $agg['by_ext_orig'][$ext] = array(
                        'files' => 0, 'bytes' => 0,
                        'cached_files' => 0, 'variants' => 0, 'variant_bytes' => 0,
                    );
                }
                $agg['by_ext_orig'][$ext]['files']++;
                $agg['by_ext_orig'][$ext]['bytes'] += (int) $st['size'];
                $label = iar_health_date_label($st['mtime']);
                $agg['mtime_buckets'][$label]['originals']++;
                $agg['mtime_buckets'][$label]['original_bytes'] += (int) $st['size'];
                if ($agg['orig_mtime_min'] === null || $st['mtime'] < $agg['orig_mtime_min']) {
                    $agg['orig_mtime_min'] = (int) $st['mtime'];
                }
                if ($agg['orig_mtime_max'] === null || $st['mtime'] > $agg['orig_mtime_max']) {
                    $agg['orig_mtime_max'] = (int) $st['mtime'];
                }
                unset($agg);
            }

            if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                closedir($dh);

                return;
            }
        }

        closedir($dh);
        // Папка пройдена полностью: ждём следующую строку очереди.
        $state['cursor']['dir_current'] = null;
        $state['cursor']['dir_entry_index'] = 0;
    }

    /**
     * Префиксы каталогов, которые не являются оригиналами (в точности
     * как в iar_health_cache_tree): cache, log, <корень>/vendor, health/.
     *
     * @return string[]
     */
    function iar_health_skip_prefixes($cfg)
    {
        $root = dirname(dirname(__DIR__));
        $skip = array();
        if (isset($cfg['cache_dir'])) {
            $skip[] = rtrim(str_replace('\\', '/', (string) $cfg['cache_dir']), '/');
        }
        if (isset($cfg['log_dir'])) {
            $skip[] = rtrim(str_replace('\\', '/', (string) $cfg['log_dir']), '/');
        }
        $skip[] = rtrim(str_replace('\\', '/', $root), '/') . '/vendor';
        $skip[] = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/');

        return $skip;
    }

    // =========================================================================
    // Фаза 2: потоковый листинг каталога кеша
    // =========================================================================

    function iar_health_phase_list($cfg, &$state, &$ctx)
    {
        $cacheDir = (string) $cfg['cache_dir'];
        if (!is_dir($cacheDir)) {
            $state['phase'] = 'process_buckets';
            $state['cursor']['bucket'] = 0;
            $state['cursor']['bucket_offset'] = 0;
            iar_health_shard_sizes_reset($state);

            return;
        }

        $dh = @opendir($cacheDir);
        if ($dh === false) {
            $state['phase'] = 'process_buckets';
            iar_health_shard_sizes_reset($state);

            return;
        }

        $done = (int) $state['cursor']['cache_entries_done'];
        $seen = 0;
        $mode = $state['mode'];

        while (($entry = readdir($dh)) !== false) {
            if ($seen < $done) {
                $seen++;
                continue;
            }
            $state['cursor']['cache_entries_done']++;
            $seen++;

            if ($entry === '.' || $entry === '..' || substr($entry, 0, 1) === '.' || substr($entry, -5) === '.lock') {
                if (iar_health_guard($ctx)) {
                    closedir($dh);

                    return;
                }
                continue;
            }

            $path = $cacheDir . '/' . $entry;
            clearstatcache(true, $path);
            $st = @stat($path);
            if ($st === false || !is_file($path)) {
                continue;
            }

            $size = (int) $st['size'];
            $mtime = (int) $st['mtime'];
            $parsed = iar_health_cache_parse($entry);

            if ($parsed === null) {
                // Некоторые файлы не требуют индекса оригиналов:
                // классифицируем сразу и убираем из конвейера бакетов.
                if (iar_health_is_temp_name($entry)) {
                    if ((time() - $mtime) <= 900) {
                        // Свежий temp параллельной генерации: не считаем,
                        // не классифицируем, не удаляем (§3.3).
                        $ctx['ops']++;
                        if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                            closedir($dh);

                            return;
                        }
                        continue;
                    }
                    $cat = 'stale_temp';
                } else {
                    $cat = 'malformed';
                }
                iar_health_count_category($state, $cat, $size);
                $deletes = iar_health_mode_deletes($mode, $cat);
                if ($deletes && iar_health_unlink_cache($cacheDir, $entry)) {
                    iar_health_count_delete($state, $size);
                } elseif (!$deletes) {
                    iar_health_out($ctx, 'leaves.jsonl', iar_health_json_row(array('p' => null, 'n' => 1, 'b' => $size, 'st' => 1)));
                }
                iar_health_track_cache_file($state, $entry, $size, $mtime, $cat, null);

                $ctx['ops']++;
                if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                    closedir($dh);

                    return;
                }
                continue;
            }

            $key = iar_health_shard_key($parsed['hash'], $ctx['shard_bits']);
            iar_health_out($ctx, 'cache_' . $key . '.jsonl', iar_health_json_row(array(
                'n' => $entry,
                'b' => $size,
                't' => $mtime,
            )));

            $ctx['ops']++;
            if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                closedir($dh);

                return;
            }
        }

        closedir($dh);
        // Листинг завершён: фиксируем размеры шард для точного прогресса.
        iar_health_shard_sizes_reset($state);
        $state['phase'] = 'process_buckets';
        $state['cursor']['bucket'] = 0;
        $state['cursor']['bucket_offset'] = 0;
    }

    function iar_health_shard_sizes_reset(&$state)
    {
        $state['shard_sizes'] = array();
        $state['shard_total'] = 0;
    }

    // =========================================================================
    // Фаза 3: бакетная сверка (и удаление в режимах очистки)
    // =========================================================================

    function iar_health_phase_buckets($cfg, &$state, &$ctx)
    {
        // Индексы оригиналов могли дописываться этой же пачкой — до чтения
        // сбрасываем буферы всех выходных хендлов.
        foreach ($ctx['fh'] as $handle) {
            fflush($handle);
        }

        $cacheDir = (string) $cfg['cache_dir'];
        $mode = $state['mode'];
        $count = $ctx['shard_count'];

        while ($state['cursor']['bucket'] < $count) {
            $b = (int) $state['cursor']['bucket'];
            $key = $ctx['shard_bits'] === 2
                ? str_pad(dechex($b), 2, '0', STR_PAD_LEFT)
                : dechex($b);

            // Ленивая загрузка индекса оригиналов бакета.
            // Курсор bucket_offset НЕ сбрасываем: тик может продолжать
            // тот же бакет после перезагрузки (сброс = задвоение счётчиков).
            if ($ctx['bucket_loaded'] !== $key) {
                $ctx['index'] = array();
                if (!isset($state['bucket_touched'])) {
                    $state['bucket_touched'] = array();
                }
                $path = $ctx['job_dir'] . '/orig_' . $key . '.jsonl';
                if (is_file($path)) {
                    $fh = @fopen($path, 'rb');
                    if ($fh !== false) {
                        while (($line = fgets($fh)) !== false) {
                            $row = json_decode($line, true);
                            if (is_array($row) && isset($row['h'])) {
                                $ctx['index'][$row['h']] = $row;
                            }
                        }
                        fclose($fh);
                    }
                }
                $ctx['bucket_loaded'] = $key;
            }

            $cacheFile = 'cache_' . $key . '.jsonl';
            $got = iar_health_in_line($ctx, $cacheFile, $state['cursor']['bucket_offset']);
            if ($got === null) {
                // Бакет исчерпан: закрываем его учёт.
                iar_health_bucket_close($state, $ctx);
                $state['cursor']['bucket'] = $b + 1;
                $state['cursor']['bucket_offset'] = 0;
                $state['bucket_touched'] = array();
                $ctx['bucket_loaded'] = null;
                $ctx['index'] = array();
                continue;
            }

            $row = $got['row'];
            $state['cursor']['bucket_offset'] = $got['next'];
            $ctx['ops']++;

            $name = isset($row['n']) ? (string) $row['n'] : '';
            $size = isset($row['b']) ? (int) $row['b'] : 0;
            $mtime = isset($row['t']) ? (int) $row['t'] : 0;
            $parsed = iar_health_cache_parse($name);

            if ($parsed !== null && $name !== '') {
                $hash = $parsed['hash'];
                $orig = isset($ctx['index'][$hash]) ? $ctx['index'][$hash] : null;

                if ($orig === null) {
                    $cat = 'orphan';
                } else {
                    $cat = iar_health_classify($cfg, $state, $ctx, $parsed, $orig);
                }

                iar_health_count_category($state, $cat, $size);
                iar_health_track_cache_file($state, $name, $size, $mtime, $cat, $parsed,
                    $orig !== null && isset($orig['p']) ? $orig['p'] : null);

                $deletes = iar_health_mode_deletes($mode, $cat);
                if ($deletes) {
                    if (iar_health_unlink_cache($cacheDir, $name)) {
                        iar_health_count_delete($state, $size);
                    } else {
                        $state['totals']['failed_deletes']++;
                        iar_health_out($ctx, 'leaves.jsonl', iar_health_json_row(array(
                            'p' => $orig !== null && isset($orig['p']) ? $orig['p'] : null,
                            'n' => 1, 'b' => $size, 'st' => $cat !== 'valid' ? 1 : 0,
                        )));
                    }
                } else {
                    iar_health_out($ctx, 'leaves.jsonl', iar_health_json_row(array(
                        'p' => $orig !== null && isset($orig['p']) ? $orig['p'] : null,
                        'n' => 1, 'b' => $size, 'st' => $cat !== 'valid' ? 1 : 0,
                    )));
                }

                // Учёт по оригиналу: варианты, «холодность», профили.
                if ($orig !== null) {
                    if (!isset($state['bucket_touched'])) {
                        $state['bucket_touched'] = array();
                    }
                    $state['bucket_touched'][$hash] = true;
                    $oe = isset($orig['e']) ? $orig['e'] : '';
                    $agg = &$state['agg'];
                    if (!isset($agg['by_ext_orig'][$oe])) {
                        $agg['by_ext_orig'][$oe] = array('files' => 0, 'bytes' => 0, 'cached_files' => 0, 'variants' => 0, 'variant_bytes' => 0);
                    }
                    $agg['by_ext_orig'][$oe]['variants']++;
                    $agg['by_ext_orig'][$oe]['variant_bytes'] += $size;
                    $agg['variants']++;
                    $agg['variant_bytes'] += $size;
                    if (isset($orig['m'])) {
                        $label = iar_health_date_label($orig['m']);
                        $agg['mtime_buckets'][$label]['variants']++;
                        $agg['mtime_buckets'][$label]['variant_bytes'] += $size;
                    }
                    unset($agg);
                }
            }

            if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                return;
            }
        }

        $state['phase'] = 'finalize';
        $state['cursor']['finalize_offset'] = 0;
        $state['dir_stats'] = array();
        $state['top_used'] = 0;
    }

    /** Итоги бакета: сколько оригиналов получили варианты (для cold и покрытия). */
    function iar_health_bucket_close(&$state, $ctx)
    {
        $touched = isset($state['bucket_touched']) ? $state['bucket_touched'] : array();
        foreach ($touched as $hash => $flag) {
            if (!isset($ctx['index'][$hash])) {
                continue;
            }
            $state['agg']['cached_originals']++;
            $orig = $ctx['index'][$hash];
            $oe = isset($orig['e']) ? $orig['e'] : '';
            if (!isset($state['agg']['by_ext_orig'][$oe])) {
                $state['agg']['by_ext_orig'][$oe] = array(
                    'files' => 0, 'bytes' => 0,
                    'cached_files' => 0, 'variants' => 0, 'variant_bytes' => 0,
                );
            }
            $state['agg']['by_ext_orig'][$oe]['cached_files']++;
        }
    }

    /**
     * Категория файла: valid | stale_source | stale_config.
     *
     * @return string
     */
    function iar_health_classify($cfg, $state, &$ctx, $parsed, $orig)
    {
        $mode = isset($cfg['cache_invalidation']) ? $cfg['cache_invalidation'] : 'ctime';
        $static = !empty($cfg['static_mode']);

        $contentHash = '';
        if ($mode === 'md5' && !$static) {
            $rel = isset($orig['p']) ? (string) $orig['p'] : '';
            $abs = (string) $cfg['base'] . '/' . $rel;
            if (isset($ctx['md5_cache'][$rel])) {
                $contentHash = $ctx['md5_cache'][$rel];
            } else {
                $contentHash = @md5_file($abs);
                $contentHash = $contentHash === false ? null : $contentHash;
                if ($contentHash === null) {
                    // Оригинал недоступен: не классифицируем и не удаляем.
                    $state['totals']['skipped_unreadable'] = isset($state['totals']['skipped_unreadable'])
                        ? (int) $state['totals']['skipped_unreadable'] + 1 : 1;

                    return 'valid';
                }
                $ctx['md5_cache'][$rel] = $contentHash;
            }
        }

        $expected = iar_health_version_for(
            $mode,
            $static,
            isset($orig['m']) ? (int) $orig['m'] : 0,
            isset($orig['s']) ? (int) $orig['s'] : 0,
            isset($orig['c']) ? (int) $orig['c'] : 0,
            $contentHash === null ? '' : $contentHash
        );
        if ($expected === null) {
            return 'valid';
        }
        if ($expected !== $parsed['version']) {
            return 'stale_source';
        }

        $currentFp = function_exists('iar_legacy_fingerprint') ? iar_legacy_fingerprint($cfg) : '';
        if ($parsed['fp'] !== $currentFp) {
            return 'stale_config';
        }

        return 'valid';
    }

    /** Удалять ли файл в текущем режиме очистки (по его категории). */
    function iar_health_mode_deletes($mode, $cat)
    {
        if ($mode === 'scan') {
            return false;
        }
        if ($mode === 'clean_orphans') {
            return $cat === 'orphan';
        }
        if ($mode === 'clean_stale') {
            return $cat === 'stale_source' || $cat === 'stale_config';
        }
        if ($mode === 'clean_invalid') {
            return $cat !== 'valid';
        }

        return false;
    }

    /**
     * Удаление только простого имени внутри cache_dir: basename, без слэшей,
     * без симлинков, только обычный файл.
     */
    function iar_health_unlink_cache($cacheDir, $name)
    {
        if ($name === '' || basename($name) !== $name
            || strpos($name, '/') !== false || strpos($name, '\\') !== false
            || strpos($name, "\0") !== false) {
            return false;
        }
        $path = $cacheDir . '/' . $name;
        if (is_link($path) || !is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    function iar_health_count_category(&$state, $cat, $size)
    {
        $state['totals']['checked_files']++;
        $state['totals']['checked_bytes'] += $size;

        if ($cat === 'valid') {
            $state['totals']['valid_files']++;
            $state['totals']['valid_bytes'] += $size;
        } elseif ($cat === 'orphan') {
            $state['totals']['orphan_files']++;
            $state['totals']['orphan_bytes'] += $size;
        } elseif ($cat === 'stale_source') {
            $state['totals']['stale_source_files']++;
            $state['totals']['stale_source_bytes'] += $size;
        } elseif ($cat === 'stale_config') {
            $state['totals']['stale_config_files']++;
            $state['totals']['stale_config_bytes'] += $size;
        } elseif ($cat === 'stale_temp') {
            $state['totals']['stale_temp_files']++;
            $state['totals']['stale_temp_bytes'] += $size;
        } elseif ($cat === 'malformed') {
            $state['totals']['malformed_files']++;
            $state['totals']['malformed_bytes'] += $size;
        }
    }

    function iar_health_count_delete(&$state, $size)
    {
        $state['totals']['deleted_files']++;
        $state['totals']['deleted_bytes'] += $size;
    }

    /** Счётчики аналитики для одного файла кеша (все категории). */
    function iar_health_track_cache_file(&$state, $name, $size, $mtime, $cat, $parsed, $origPath = null)
    {
        $agg = &$state['agg'];
        $ext = $parsed !== null ? $parsed['ext'] : strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '') {
            $ext = '(none)';
        }
        if (!isset($agg['by_ext_cache'][$ext])) {
            $agg['by_ext_cache'][$ext] = array('files' => 0, 'bytes' => 0, 'valid' => 0, 'stale' => 0, 'orphan' => 0, 'other' => 0);
        }
        $row = &$agg['by_ext_cache'][$ext];
        $row['files']++;
        $row['bytes'] += $size;
        if ($cat === 'valid') {
            $row['valid']++;
        } elseif ($cat === 'orphan') {
            $row['orphan']++;
        } elseif ($cat === 'stale_source' || $cat === 'stale_config') {
            $row['stale']++;
        } else {
            $row['other']++;
        }
        unset($row);

        $label = iar_health_date_label($mtime);
        $agg['age_buckets'][$label]['files']++;
        $agg['age_buckets'][$label]['bytes'] += $size;

        if ($parsed !== null && $parsed['spec'] !== '') {
            if (isset($agg['profiles'][$parsed['spec']])) {
                $agg['profiles'][$parsed['spec']]['files']++;
                $agg['profiles'][$parsed['spec']]['bytes'] += $size;
            } elseif (count($agg['profiles']) < 2000) {
                $agg['profiles'][$parsed['spec']] = array('files' => 1, 'bytes' => $size);
            } else {
                $agg['profiles_overflow'] = true;
            }
        }

        // Топ раздутых папок: первый сегмент пути оригинала.
        if ($origPath !== null && $origPath !== '') {
            $cut = strpos($origPath, '/');
            $seg = $cut === false ? $origPath : substr($origPath, 0, $cut);
            if ($seg !== '') {
                if (!isset($agg['top_bloat'][$seg])) {
                    $agg['top_bloat'][$seg] = array('f' => 0, 'b' => 0, 'sb' => 0);
                }
                $agg['top_bloat'][$seg]['f']++;
                $agg['top_bloat'][$seg]['b'] += $size;
                if ($cat !== 'valid') {
                    $agg['top_bloat'][$seg]['sb'] += $size;
                }
            }
        }
        unset($agg);
    }

    // =========================================================================
    // Фаза 4: сборка дерева и публикация снимка
    // =========================================================================

    function iar_health_phase_finalize($cfg, &$state, &$ctx)
    {
        // Листья могли дописываться этой же пачкой — до чтения сбрасываем
        // буферы выходных хендлов.
        foreach ($ctx['fh'] as $handle) {
            fflush($handle);
        }

        // Потоковый проход leaves.jsonl: агрегаты по папкам + топы листьев.
        $jobDir = $ctx['job_dir'];
        $path = $jobDir . '/leaves.jsonl';
        if (is_file($path)) {
            $fh = @fopen($path, 'rb');
            if ($fh !== false) {
                fseek($fh, (int) $state['cursor']['finalize_offset']);
                $processed = 0;
                while (($line = fgets($fh)) !== false) {
                    $state['cursor']['finalize_offset'] += strlen($line);
                    $row = json_decode($line, true);
                    if (is_array($row)) {
                        iar_health_tree_accumulate($state, $row);
                    }
                    $processed++;
                    $ctx['ops']++;
                    if ($processed % 2000 === 0) {
                        if (microtime(true) - $ctx['start'] >= $ctx['budgets']['t_hard']) {
                            $ctx['stopped'] = 'time';
                            fclose($fh);

                            return;
                        }
                    }
                    if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                        fclose($fh);

                        return;
                    }
                }
                fclose($fh);
            }
        }

        // Итог: cold originals, рекомендации, дерево, снимок.
        $agg = &$state['agg'];
        $agg['cold_originals'] = max(0, $state['totals']['originals'] - $agg['cached_originals']);
        unset($agg);

        $tree = iar_health_tree_from_stats($state);
        $snapshot = iar_health_build_snapshot($cfg, $state, $tree);
        iar_health_snapshot_save($cfg, $snapshot);

        $state['phase'] = 'done';
        $state['done'] = true;
        $state['finished_at'] = time();
    }

    /** Строка leaves.jsonl → агрегаты по папкам (dir_stats) в state. */
    function iar_health_tree_accumulate(&$state, $row)
    {
        $files = isset($row['n']) ? (int) $row['n'] : 0;
        $bytes = isset($row['b']) ? (int) $row['b'] : 0;
        $stale = !empty($row['st']) ? 1 : 0;
        $p = isset($row['p']) && $row['p'] !== null ? (string) $row['p'] : null;

        if ($p === null) {
            // Сироты/мусор живут отдельным узлом (как в старом дереве).
            if (!isset($state['dir_stats']['!orphan'])) {
                $state['dir_stats']['!orphan'] = array('f' => 0, 'b' => 0, 'sf' => 0, 'sb' => 0, 'df' => 0, 'db' => 0, 'top' => array());
            }
            $state['dir_stats']['!orphan']['f'] += $files;
            $state['dir_stats']['!orphan']['b'] += $bytes;
            if ($stale) {
                $state['dir_stats']['!orphan']['sf'] += $files;
                $state['dir_stats']['!orphan']['sb'] += $bytes;
            }

            return;
        }

        $segments = explode('/', $p);
        $parent = '';
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if (!isset($state['dir_stats'][$parent])) {
                $state['dir_stats'][$parent] = array('f' => 0, 'b' => 0, 'sf' => 0, 'sb' => 0, 'df' => 0, 'db' => 0, 'top' => array());
            }
            $state['dir_stats'][$parent]['f'] += $files;
            $state['dir_stats'][$parent]['b'] += $bytes;
            if ($stale) {
                $state['dir_stats'][$parent]['sf'] += $files;
                $state['dir_stats'][$parent]['sb'] += $bytes;
            }

            if ($i === $last) {
                // Лист: прямые файлы папки (для агрегата «…и ещё N») и топ
                // (лимит 50 на папку + бюджет 20000 на снимок).
                $state['dir_stats'][$parent]['df'] += $files;
                $state['dir_stats'][$parent]['db'] += $bytes;

                $top = &$state['dir_stats'][$parent]['top'];
                $base = $seg;
                $isNew = !isset($top[$base]);
                if ($isNew && !isset($state['top_used'])) {
                    $state['top_used'] = 0;
                }
                if ($isNew && $state['top_used'] >= 20000) {
                    unset($top);
                    return;
                }
                if (!$isNew || count($top) < 50 || $bytes > 0) {
                    if ($isNew) {
                        $state['top_used']++;
                    }
                    $top[$base] = array('b' => $bytes, 'st' => $stale);
                    if (count($top) > 50) {
                        uasort($top, function ($a, $b) {
                            return $a['b'] < $b['b'] ? 1 : -1;
                        });
                        $top = array_slice($top, 0, 50, true);
                    }
                }
                unset($top);
                return;
            }
            $parent = $parent === '' ? $seg : $parent . '/' . $seg;
        }
    }

    /** dir_stats → дерево в формате iar_health_tree_build (name/path/bytes/...). */
    function iar_health_tree_from_stats($state)
    {
        $root = array('name' => '/', 'path' => '', 'bytes' => 0, 'files' => 0, 'children' => array(), 'leaf' => false);

        $dirStats = isset($state['dir_stats']) ? $state['dir_stats'] : array();

        // Сначала создаём узлы всех папок.
        foreach ($dirStats as $dir => $row) {
            if ($dir === '!orphan') {
                continue;
            }
            $segments = $dir === '' ? array() : explode('/', $dir);
            $node = &$root;
            $walked = '';
            foreach ($segments as $seg) {
                $walked = $walked === '' ? $seg : $walked . '/' . $seg;
                if (!isset($node['children'][$seg])) {
                    $node['children'][$seg] = array(
                        'name' => $seg,
                        'path' => $walked,
                        'bytes' => 0,
                        'files' => 0,
                        'children' => array(),
                        'leaf' => false,
                    );
                }
                $node = &$node['children'][$seg];
            }
            $node['bytes'] += (int) $row['b'];
            $node['files'] += (int) $row['f'];
            $node['stale_bytes'] = (isset($node['stale_bytes']) ? (int) $node['stale_bytes'] : 0) + (int) $row['sb'];
            $node['stale_files'] = (isset($node['stale_files']) ? (int) $node['stale_files'] : 0) + (int) $row['sf'];
            unset($node);
        }

        // Листья (топы) — только в родительских папках; невошедшее в топ
        // складывается в агрегат «…и ещё N ф. на X».
        foreach ($dirStats as $dir => $row) {
            $df = isset($row['df']) ? (int) $row['df'] : 0;
            $topCount = isset($row['top']) ? count($row['top']) : 0;
            if ($dir === '!orphan' || ($topCount === 0 && $df === 0)) {
                continue;
            }
            $segments = $dir === '' ? array() : explode('/', $dir);
            $node = &$root;
            foreach ($segments as $seg) {
                if (isset($node['children'][$seg])) {
                    $node = &$node['children'][$seg];
                }
            }
            $topBytes = 0;
            foreach ($row['top'] as $fname => $info) {
                $topBytes += (int) $info['b'];
                $node['children'][$fname] = array(
                    'name' => $fname,
                    'path' => ($dir === '' ? '' : $dir . '/') . $fname,
                    'bytes' => (int) $info['b'],
                    'files' => 1,
                    'children' => array(),
                    'leaf' => true,
                );
                if (!empty($info['st'])) {
                    $node['children'][$fname]['stale_bytes'] = (int) $info['b'];
                    $node['children'][$fname]['stale_files'] = 1;
                }
            }
            if ($df > $topCount) {
                $moreFiles = $df - $topCount;
                $db = isset($row['db']) ? (int) $row['db'] : 0;
                $moreBytes = max(0, $db - $topBytes);
                $node['children']['__more__'] = array(
                    'name' => '…и ещё ' . $moreFiles . ' ф. на ' . iar_health_bytes($moreBytes),
                    'path' => ($dir === '' ? '' : $dir . '/') . '__more__',
                    'bytes' => $moreBytes,
                    'files' => $moreFiles,
                    'children' => array(),
                    'leaf' => true,
                );
            }
            unset($node);
        }

        // Узел «оригинал удалён».
        if (isset($dirStats['!orphan'])) {
            $row = $dirStats['!orphan'];
            $root['children']['оригинал удалён'] = array(
                'name' => 'оригинал удалён',
                'path' => '!orphan',
                'bytes' => (int) $row['b'],
                'files' => (int) $row['f'],
                'children' => array(),
                'leaf' => true,
            );
            if ((int) $row['sf'] > 0) {
                $root['children']['оригинал удалён']['stale_bytes'] = (int) $row['sb'];
                $root['children']['оригинал удалён']['stale_files'] = (int) $row['sf'];
            }
        }

        if (function_exists('iar_health_tree_sort')) {
            iar_health_tree_sort($root);
        }

        return $root;
    }

    /** Сборка итогового scan-cache.json из state + дерева. */
    function iar_health_build_snapshot($cfg, $state, $tree)
    {
        $t = $state['totals'];
        $agg = $state['agg'];

        $profiles = array();
        foreach ($agg['profiles'] as $spec => $row) {
            $profiles[] = array('spec' => $spec, 'files' => $row['files'], 'bytes' => $row['bytes']);
        }
        usort($profiles, function ($a, $b) {
            return $a['bytes'] < $b['bytes'] ? 1 : -1;
        });
        $profiles = array_slice($profiles, 0, 10);

        $bloat = array();
        foreach ($agg['top_bloat'] as $seg => $row) {
            $bloat[] = array('path' => $seg, 'bytes' => $row['b'], 'stale_bytes' => $row['sb'], 'files' => $row['f']);
        }
        usort($bloat, function ($a, $b) {
            return $a['bytes'] < $b['bytes'] ? 1 : -1;
        });
        $bloat = array_slice($bloat, 0, 10);

        $potential = $t['orphan_bytes'] + $t['stale_source_bytes'] + $t['stale_config_bytes'] + $t['stale_temp_bytes'] + $t['malformed_bytes'];
        $recommendations = array();
        if ($potential > 0) {
            $recommendations[] = array(
                'key' => 'stale_cleanup',
                'bytes' => $potential,
                'text' => 'Можно освободить ' . iar_health_bytes($potential) . ' неактуального кеша.',
            );
        }
        if ($agg['cold_originals'] > 0) {
            $recommendations[] = array(
                'key' => 'cold_originals',
                'bytes' => 0,
                'text' => 'Оригиналов без единого варианта в кеше: ' . (int) $agg['cold_originals'] . ' — они не обслуживались панелью.',
            );
        }
        if ($agg['profiles_overflow'] || count($agg['profiles']) > 300) {
            $recommendations[] = array(
                'key' => 'size_anomaly',
                'bytes' => 0,
                'text' => 'Уникальных профилей размеров очень много — проверьте, не формирует ли вёрстка размер «пиксель в пиксель» (пресеты в aliases.local.json).',
            );
        }
        $currentFp = function_exists('iar_legacy_fingerprint') ? iar_legacy_fingerprint($cfg) : '';
        if ($state['cfg_fingerprint'] !== $currentFp) {
            $recommendations[] = array(
                'key' => 'config_drift',
                'bytes' => 0,
                'text' => 'Снимок снят при других настройках качества (' . $state['cfg_fingerprint'] . '), чем действующие (' . $currentFp . ') — часть кеша может быть устаревшей.',
            );
        }

        // Бакеты дат: подпись периода лежит в ключе агрегата.
        $mtimeLabeled = array();
        foreach ($agg['mtime_buckets'] as $label => $row) {
            $row['label'] = $label;
            $mtimeLabeled[] = $row;
        }
        $ageLabeled = array();
        foreach ($agg['age_buckets'] as $label => $row) {
            $row['label'] = $label;
            $ageLabeled[] = $row;
        }

        $totalFiles = $t['checked_files'];
        $variantsPerOriginal = $state['totals']['originals'] > 0
            ? round($agg['variants'] / max(1, $state['totals']['originals']), 2)
            : 0;

        // wipe не обходит оригиналы: сохраняем их учёт из прошлого снимка.
        $scanOriginals = $state['totals']['originals'];
        $scanOriginalBytes = $state['totals']['original_bytes'];
        if ($scanOriginals === 0 && $state['mode'] === 'wipe') {
            $old = iar_health_snapshot_load($cfg);
            if ($old !== null && isset($old['scan']['originals'])) {
                $scanOriginals = (int) $old['scan']['originals'];
                $scanOriginalBytes = isset($old['scan']['original_bytes']) ? (int) $old['scan']['original_bytes'] : 0;
            }
        }

        return array(
            'schema' => 1,
            'scanned_at' => date('c'),
            'scanned_at_unix' => time(),
            'duration_ms' => max(0, (int) ((time() - (int) $state['created_at']) * 1000)),
            'mode' => $state['mode'],
            'cfg_fingerprint' => $state['cfg_fingerprint'],
            'cache_writable' => is_dir($cfg['cache_dir']) && is_writable($cfg['cache_dir']),
            'truncated' => false,
            'totals' => array(
                'checked_files' => $t['checked_files'],
                'checked_bytes' => $t['checked_bytes'],
                'valid_files' => $t['valid_files'],
                'valid_bytes' => $t['valid_bytes'],
                'orphan_files' => $t['orphan_files'],
                'orphan_bytes' => $t['orphan_bytes'],
                'stale_source_files' => $t['stale_source_files'],
                'stale_source_bytes' => $t['stale_source_bytes'],
                'stale_config_files' => $t['stale_config_files'],
                'stale_config_bytes' => $t['stale_config_bytes'],
                'stale_temp_files' => $t['stale_temp_files'],
                'stale_temp_bytes' => $t['stale_temp_bytes'],
                'malformed_files' => $t['malformed_files'],
                'malformed_bytes' => $t['malformed_bytes'],
                'deleted_files' => $t['deleted_files'],
                'deleted_bytes' => $t['deleted_bytes'],
                'failed_deletes' => $t['failed_deletes'],
                // «Всего вариантов» — то, что лежит в кеше сейчас (дерево),
                // а не проверено за всё время (checked_*).
                'files' => (int) $tree['files'],
                'bytes' => (int) $tree['bytes'],
                'originals' => $state['totals']['originals'],
                'original_bytes' => $state['totals']['original_bytes'],
            ),
            'scan' => array(
                'base' => isset($cfg['base']) ? (string) $cfg['base'] : '',
                'cache_dir' => (string) $cfg['cache_dir'],
                'originals' => $scanOriginals,
                'original_bytes' => $scanOriginalBytes,
                'writable' => is_dir($cfg['cache_dir']) && is_writable($cfg['cache_dir']),
            ),
            'by_extension_cache' => $agg['by_ext_cache'],
            'by_extension_originals' => $agg['by_ext_orig'],
            'mtime_buckets' => $mtimeLabeled,
            'cache_age_buckets' => $ageLabeled,
            'profiles' => $profiles,
            'profiles_overflow' => $agg['profiles_overflow'],
            'profiles_unique' => $agg['profiles_overflow'] ? -1 : count($agg['profiles']),
            'date_range' => array(
                'oldest' => $agg['orig_mtime_min'],
                'newest' => $agg['orig_mtime_max'],
            ),
            'multipliers' => array(
                'variants_per_original' => $variantsPerOriginal,
                'cold_originals' => $agg['cold_originals'],
                'avg_variant_bytes' => $t['checked_files'] > 0 ? (int) round($t['checked_bytes'] / $t['checked_files']) : 0,
                'avg_original_bytes' => $state['totals']['originals'] > 0 ? (int) round($state['totals']['original_bytes'] / $state['totals']['originals']) : 0,
                'total_variants' => $agg['variants'],
            ),
            'top_bloat' => $bloat,
            'recommendations' => $recommendations,
            'tree' => $tree,
            '_total_files' => $totalFiles,
        );
    }

    // =========================================================================
    // Полная очистка (wipe): предподсчёт + удаление
    // =========================================================================

    function iar_health_phase_wipe_precount($cfg, &$state, &$ctx)
    {
        $cacheDir = (string) $cfg['cache_dir'];
        $all = 0;
        $deletable = 0;
        if (is_dir($cacheDir)) {
            $dh = @opendir($cacheDir);
            if ($dh !== false) {
                $started = microtime(true);
                while (($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $all++;
                    if (substr($entry, 0, 1) !== '.' && substr($entry, -5) !== '.lock') {
                        $deletable++;
                    }
                    if ($all % 10000 === 0 && microtime(true) - $started >= $ctx['budgets']['t_hard']) {
                        $ctx['stopped'] = 'time';
                        break;
                    }
                }
                closedir($dh);
            }
        }
        $state['precount']['cache_total'] = $deletable;
        $state['precount']['cache_total_known'] = true;
        $state['precount']['entries_all'] = $all;
        if ($ctx['stopped'] === '') {
            $state['phase'] = 'wipe';
            $state['cursor']['wipe_done'] = 0;
        }
    }

    function iar_health_phase_wipe($cfg, &$state, &$ctx)
    {
        $cacheDir = (string) $cfg['cache_dir'];
        if (!is_dir($cacheDir)) {
            $state['phase'] = 'finalize';
            $state['cursor']['finalize_offset'] = 0;
            $state['dir_stats'] = array();

            return;
        }

        $dh = @opendir($cacheDir);
        if ($dh === false) {
            $state['phase'] = 'finalize';
            $state['cursor']['finalize_offset'] = 0;
            $state['dir_stats'] = array();

            return;
        }

        // Проходный алгоритм: позиционный курсор ненадёжен — удаление файлов
        // сдвигает позиции readdir. Каждый проход идёт с начала; пока проход
        // что-то удаляет, нужен следующий, пока не будет «чистый» проход.
        $deletedThisPass = 0;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || substr($entry, 0, 1) === '.' || substr($entry, -5) === '.lock') {
                continue;
            }

            $path = $cacheDir . '/' . $entry;
            $size = 0;
            if (is_file($path) && !is_link($path)) {
                clearstatcache(true, $path);
                $st = @stat($path);
                if ($st !== false) {
                    $size = (int) $st['size'];
                }
                if (@unlink($path)) {
                    $state['totals']['checked_files']++;
                    $state['totals']['checked_bytes'] += $size;
                    $state['totals']['deleted_files']++;
                    $state['totals']['deleted_bytes'] += $size;
                    $deletedThisPass++;
                } else {
                    $state['totals']['failed_deletes']++;
                }
            }

            $ctx['ops']++;
            if ($ctx['ops'] >= $ctx['batch'] || iar_health_guard($ctx)) {
                closedir($dh);

                return;
            }
        }

        closedir($dh);
        if ($deletedThisPass > 0) {
            // Что-то удалили — на всякий случай проходим каталог заново.
            return;
        }

        // Проход без удалений: кеш пуст.
        $state['phase'] = 'finalize';
        $state['cursor']['finalize_offset'] = 0;
        $state['dir_stats'] = array();
    }
}
