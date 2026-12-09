<?php

/**
 * Пакетный движок панели: адаптивные бюджеты, диск очереди, один тик = одна
 * HTTP-обработка, диспетчер AJAX-действий.
 *
 * Протокол (docs/plan_panel.md, §5–§6, §8):
 *   - state.json — чекпоинт; перед каждым тиком выходные .jsonl обрезаются
 *     (ftruncate) до зафиксированных смещений: недописанный хвост откатывается,
 *     возобновление после F5/обрыва идёт с точного места без дублей;
 *   - worker.lock (flock LOCK_EX|LOCK_NB) — одновременно работает только один
 *     тик; второй запрос получает busy и повторяет позже;
 *   - pause.flag / cancel.flag — вводятся без ожидания лока, воркер видит их
 *     на контрольной точке (iar_health_guard);
 *   - бюджеты времени/памяти считаются из max_execution_time / memory_limit;
 *     размер пачки подстраивается по EMA скорости с весом удалений.
 *
 * Синтаксис PHP 7.0, без Composer.
 */

if (!function_exists('iar_health_batch_budgets')) {
    /** Разбор memory_limit с суффиксом K/M/G; -1 → ориентир 256 МБ. */
    function iar_health_parse_size($value)
    {
        $value = trim((string) $value);
        if ($value === '' || $value === '-1') {
            return 256 * 1024 * 1024;
        }
        $unit = strtolower(substr($value, -1));
        $num = (float) $value;
        if ($unit === 'k') {
            $num *= 1024;
        } elseif ($unit === 'm') {
            $num *= 1024 * 1024;
        } elseif ($unit === 'g') {
            $num *= 1024 * 1024 * 1024;
        }

        return (int) $num;
    }

    /**
     * Бюджеты одного тика. $timeMax/$memMax — оверрайды для тестов.
     *
     * @return array{t_target:float,t_hard:float,m_soft:int,m_hard:int,mem_limit:int,time_max:float}
     */
    function iar_health_batch_budgets($timeMax = null, $memMax = null)
    {
        if ($timeMax === null) {
            $t = (int) ini_get('max_execution_time');
            $timeMax = $t > 0 ? (float) $t : 15.0;
        }
        if ($memMax === null) {
            $memMax = iar_health_parse_size((string) ini_get('memory_limit'));
        }

        return array(
            't_target' => min(max(0.4, $timeMax * 0.25), 1.5),
            't_hard' => min(max(0.8, $timeMax * 0.55), 3.5),
            'm_soft' => (int) ($memMax * 0.60),
            'm_hard' => (int) ($memMax * 0.75),
            'mem_limit' => (int) $memMax,
            'time_max' => (float) $timeMax,
        );
    }

    /** 64 бакета при memory_limit < 64M, иначе 16. */
    function iar_health_shard_bits($memMax)
    {
        return $memMax < 64 * 1024 * 1024 ? 2 : 1;
    }

    function iar_health_shard_key($hash, $bits)
    {
        return $bits === 2 ? substr($hash, 0, 2) : substr($hash, 0, 1);
    }

    function iar_health_job_dir($cfg)
    {
        $dir = iar_health_health_dir($cfg);

        return $dir === '' ? '' : $dir . '/job';
    }

    function iar_health_flag_file($cfg, $name)
    {
        $dir = iar_health_health_dir($cfg);

        return $dir === '' ? '' : $dir . '/' . $name;
    }

    /** @return array|null */
    function iar_health_job_load($cfg)
    {
        $dir = iar_health_job_dir($cfg);
        if ($dir === '') {
            return null;
        }
        $file = $dir . '/state.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $state = json_decode($raw, true);
        if (!is_array($state) || !isset($state['schema']) || (int) $state['schema'] !== 1) {
            return null;
        }

        return $state;
    }

    /** Атомарное сохранение чекпоинта: temp + rename внутри job/. */
    function iar_health_job_save($cfg, $state)
    {
        $dir = iar_health_job_dir($cfg);
        if ($dir === '') {
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return false;
        }
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
        if (!@rename($tmp, $dir . '/state.json')) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    function iar_health_remove_tree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                iar_health_remove_tree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** @return resource|false */
    function iar_health_lock_acquire($cfg)
    {
        $dir = iar_health_health_dir($cfg);
        if ($dir === '') {
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return false;
        }
        $fh = @fopen($dir . '/worker.lock', 'c');
        if ($fh === false) {
            return false;
        }
        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);

            return false;
        }

        return $fh;
    }

    function iar_health_lock_release($fh)
    {
        if (is_resource($fh)) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    function iar_health_mode_valid($mode)
    {
        return in_array($mode, array('scan', 'clean_invalid', 'clean_orphans', 'clean_stale', 'wipe'), true);
    }

    /**
     * Новая задача. Ошибки: bad_mode | busy | not_writable.
     *
     * @return array{state?:array,error?:string}
     */
    function iar_health_job_start($cfg, $mode, $force = false, $overrides = array())
    {
        if (!iar_health_mode_valid($mode)) {
            return array('error' => 'bad_mode');
        }

        $healthDir = iar_health_health_dir($cfg);
        if ($healthDir === '') {
            return array('error' => 'not_writable');
        }
        if (!is_dir($healthDir) && !@mkdir($healthDir, 0775, true)) {
            return array('error' => 'not_writable');
        }
        if (!is_writable($healthDir)) {
            return array('error' => 'not_writable');
        }

        $cacheDir = isset($cfg['cache_dir']) ? (string) $cfg['cache_dir'] : '';
        if ($mode !== 'scan' && ($cacheDir === '' || !is_dir($cacheDir) || !is_writable($cacheDir))) {
            return array('error' => 'not_writable');
        }

        $existing = iar_health_job_load($cfg);
        if ($existing !== null && !$force
            && (isset($existing['status']) && in_array($existing['status'], array('running', 'paused'), true))
            && empty($existing['done'])) {
            return array('error' => 'busy');
        }

        $jobDir = iar_health_job_dir($cfg);
        iar_health_remove_tree($jobDir);
        if (!@mkdir($jobDir, 0775, true)) {
            return array('error' => 'not_writable');
        }

        // Флаги прошлой задачи — неактуальны.
        @unlink(iar_health_flag_file($cfg, 'pause.flag'));
        @unlink(iar_health_flag_file($cfg, 'cancel.flag'));

        // Предподсчёт каталога кеша (только readdir, без stat) — знаменатель
        // прогресса листинга и wipe.
        $precount = array('cache_total' => 0, 'cache_total_known' => false, 'entries_all' => 0);
        if (is_dir($cacheDir)) {
            $dh = @opendir($cacheDir);
            if ($dh !== false) {
                $all = 0;
                $deletable = 0;
                $started = microtime(true);
                while (($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $all++;
                    if (substr($entry, 0, 1) !== '.' && substr($entry, -5) !== '.lock') {
                        $deletable++;
                    }
                    if ($all % 10000 === 0 && microtime(true) - $started >= 1.0) {
                        break;
                    }
                }
                closedir($dh);
                $precount = array('cache_total' => $deletable, 'cache_total_known' => true, 'entries_all' => $all);
            }
        }

        if ($mode !== 'wipe') {
            @file_put_contents($jobDir . '/dirs.jsonl', "{\"d\":\"\"}\n");
        }

        $budgets = iar_health_batch_budgets(
            isset($overrides['time_max']) ? $overrides['time_max'] : null,
            isset($overrides['mem_max']) ? $overrides['mem_max'] : null
        );
        $bits = iar_health_shard_bits($budgets['mem_limit']);

        $estimatesPrev = 0;
        $snap = iar_health_snapshot_load($cfg);
        if ($snap !== null && isset($snap['scan']['originals'])) {
            $estimatesPrev = (int) $snap['scan']['originals'];
        }

        $jobId = bin2hex(random_bytes(4));
        $state = array(
            'schema' => 1,
            'job_id' => $jobId,
            'mode' => $mode,
            'status' => 'running',
            'phase' => $mode === 'wipe' ? 'wipe_precount' : 'scan_originals',
            'created_at' => time(),
            'updated_at' => time(),
            'cfg_fingerprint' => function_exists('iar_legacy_fingerprint') ? iar_legacy_fingerprint($cfg) : '',
            'shard_bits' => $bits,
            'cursor' => array(
                'dirs_offset' => 0,
                'dir_current' => null,
                'dir_entry_index' => 0,
                'cache_entries_done' => 0,
                'bucket' => 0,
                'bucket_offset' => 0,
                'finalize_offset' => 0,
                'wipe_done' => 0,
            ),
            'out_offsets' => array(),
            'totals' => array(
                'checked_files' => 0, 'checked_bytes' => 0,
                'valid_files' => 0, 'valid_bytes' => 0,
                'orphan_files' => 0, 'orphan_bytes' => 0,
                'stale_source_files' => 0, 'stale_source_bytes' => 0,
                'stale_config_files' => 0, 'stale_config_bytes' => 0,
                'stale_temp_files' => 0, 'stale_temp_bytes' => 0,
                'malformed_files' => 0, 'malformed_bytes' => 0,
                'deleted_files' => 0, 'deleted_bytes' => 0,
                'failed_deletes' => 0,
                'originals' => 0, 'original_bytes' => 0,
            ),
            'reg' => array(
                'batch_size' => isset($overrides['batch_size']) ? max(1, (int) $overrides['batch_size']) : 150,
                'ema_speed' => 0.0,
                'ema_del_ratio' => 0.0,
                'k_del' => 4.0,
                'last_tick_ms' => 0,
                'stopped_by' => '',
                'deleted_seen' => 0,
            ),
            'precount' => $precount,
            'estimates' => array('originals_prev' => $estimatesPrev),
            'agg' => iar_health_agg_init(),
            'dir_stats' => array(),
            'top_used' => 0,
            'bucket_touched' => array(),
            'done' => false,
        );

        if (!iar_health_job_save($cfg, $state)) {
            return array('error' => 'not_writable');
        }

        return array('state' => $state);
    }

    /**
     * Один тик (одна адаптивная пачка).
     *
     * @return array{state?:array,done?:bool,tick_ms?:int,mem_used?:int,mem_limit?:int,stopped?:string,error?:string,cancelled?:bool}
     */
    function iar_health_job_tick($cfg, $jobId, $overrides = array())
    {
        $lock = iar_health_lock_acquire($cfg);
        if ($lock === false) {
            return array('error' => 'busy');
        }

        $state = iar_health_job_load($cfg);
        if ($state === null || !isset($state['job_id']) || $state['job_id'] !== $jobId) {
            iar_health_lock_release($lock);

            return array('error' => 'no_job');
        }

        $flagCancel = iar_health_flag_file($cfg, 'cancel.flag');
        $flagPause = iar_health_flag_file($cfg, 'pause.flag');

        if (is_file($flagCancel)) {
            iar_health_remove_tree(iar_health_job_dir($cfg));
            iar_health_lock_release($lock);

            return array('cancelled' => true);
        }
        if (is_file($flagPause)) {
            $state['status'] = 'paused';
            $state['updated_at'] = time();
            iar_health_job_save($cfg, $state);
            iar_health_lock_release($lock);

            return array('state' => $state, 'stopped' => 'pause');
        }
        if (isset($state['status']) && $state['status'] === 'paused') {
            iar_health_lock_release($lock);

            return array('state' => $state, 'stopped' => 'pause');
        }

        $budgets = iar_health_batch_budgets(
            isset($overrides['time_max']) ? $overrides['time_max'] : null,
            isset($overrides['mem_max']) ? $overrides['mem_max'] : null
        );
        if (isset($overrides['t_hard'])) {
            $budgets['t_hard'] = (float) $overrides['t_hard'];
        }
        if (isset($overrides['m_soft'])) {
            $budgets['m_soft'] = (int) $overrides['m_soft'];
        }

        $batch = isset($overrides['batch_size'])
            ? max(1, (int) $overrides['batch_size'])
            : max(25, (int) $state['reg']['batch_size']);

        $jobDir = iar_health_job_dir($cfg);

        // Откат недописанного хвоста прошлого тика (точное возобновление).
        if (!empty($state['out_offsets'])) {
            foreach ($state['out_offsets'] as $file => $len) {
                $path = $jobDir . '/' . $file;
                if (is_file($path)) {
                    $h = @fopen($path, 'r+b');
                    if ($h !== false) {
                        @ftruncate($h, (int) $len);
                        fclose($h);
                    }
                }
            }
        }

        $ctx = array(
            'budgets' => $budgets,
            'start' => microtime(true),
            'ops' => 0,
            'batch' => $batch,
            'since_guard' => 0,
            'stopped' => '',
            'fh' => array(),
            'rfh' => array(),
            'job_dir' => $jobDir,
            'flag_cancel' => $flagCancel,
            'flag_pause' => $flagPause,
            'shard_bits' => (int) $state['shard_bits'],
            'shard_count' => (int) $state['shard_bits'] === 2 ? 64 : 16,
            'bucket_loaded' => null,
            'index' => array(),
            'md5_cache' => array(),
            'io_errors' => 0,
            'mode' => $state['mode'],
            // Частота сторожа (для тестов: принудительные T/M-оверрайды).
            'guard_every' => isset($overrides['guard_every']) ? max(1, (int) $overrides['guard_every']) : 32,
        );

        // Основной цикл: фазы идут подряд, пока хватает пачки и сторож молчит.
        while ($ctx['ops'] < $ctx['batch'] && $ctx['stopped'] === '') {
            $phase = $state['phase'];
            if ($phase === 'scan_originals') {
                iar_health_phase_originals($cfg, $state, $ctx);
            } elseif ($phase === 'list_cache') {
                iar_health_phase_list($cfg, $state, $ctx);
            } elseif ($phase === 'process_buckets') {
                iar_health_phase_buckets($cfg, $state, $ctx);
            } elseif ($phase === 'finalize') {
                iar_health_phase_finalize($cfg, $state, $ctx);
            } elseif ($phase === 'wipe_precount') {
                iar_health_phase_wipe_precount($cfg, $state, $ctx);
            } elseif ($phase === 'wipe') {
                iar_health_phase_wipe($cfg, $state, $ctx);
            } else {
                break;
            }
            if (!empty($state['done'])) {
                break;
            }
        }

        if ($ctx['stopped'] === 'cancel') {
            iar_health_remove_tree($jobDir);
            iar_health_lock_release($lock);

            return array('cancelled' => true);
        }

        // Фиксация смещений выходных файлов после fflush.
        foreach ($ctx['fh'] as $path => $handle) {
            fflush($handle);
            $state['out_offsets'][basename($path)] = (int) ftell($handle);
            fclose($handle);
        }
        foreach ($ctx['rfh'] as $handle) {
            fclose($handle);
        }

        $elapsedMs = (int) round((microtime(true) - $ctx['start']) * 1000);
        $done = !empty($state['done']);

        if (!$done && $ctx['stopped'] !== 'pause') {
            iar_health_regulate($state, $ctx, $elapsedMs);
        }
        $state['reg']['last_tick_ms'] = $elapsedMs;
        $state['reg']['stopped_by'] = $ctx['stopped'];
        $state['updated_at'] = time();
        if ($ctx['stopped'] === 'pause') {
            $state['status'] = 'paused';
        }

        iar_health_job_save($cfg, $state);
        iar_health_lock_release($lock);

        $memUsed = max(memory_get_usage(false), memory_get_usage(true));

        return array(
            'state' => $state,
            'done' => $done,
            'tick_ms' => $elapsedMs,
            'mem_used' => $memUsed,
            'mem_limit' => $budgets['mem_limit'],
            'stopped' => $ctx['stopped'],
        );
    }

    /**
     * Межтиковая адаптация: EMA скорости с весом удалений + AIMD-ограничители.
     *
     * @param array $state    чекпоинт (правится по ссылке)
     * @param array $ctx      контекст тика
     * @param int   $elapsedMs длительность тика
     */
    function iar_health_regulate(&$state, $ctx, $elapsedMs)
    {
        $reg = &$state['reg'];
        $ops = (int) $ctx['ops'];
        $del = (int) $state['totals']['deleted_files'] - (int) $reg['deleted_seen'];
        if ($del < 0) {
            $del = 0;
        }
        $reg['deleted_seen'] = (int) $state['totals']['deleted_files'];

        $scan = max(0, $ops - $del);
        $k = max(1.0, (float) $reg['k_del']);
        $work = $scan + $k * $del;
        $speed = $work / max(1, $elapsedMs);
        $reg['ema_speed'] = $reg['ema_speed'] > 0
            ? 0.65 * (float) $reg['ema_speed'] + 0.35 * $speed
            : $speed;

        $delRatio = $ops > 0 ? $del / $ops : 0.0;
        $reg['ema_del_ratio'] = 0.65 * (float) $reg['ema_del_ratio'] + 0.35 * $delRatio;

        // Калибровка веса удаления: implied k = work/del − scan/del.
        if ($del > 0 && $scan > 0 && $elapsedMs > 0) {
            $implied = ($elapsedMs * max((float) $reg['ema_speed'], 1e-9)) / $del;
            $kEst = $implied - ($scan / $del);
            if ($kEst >= 1 && $kEst <= 50) {
                $reg['k_del'] = 0.7 * $k + 0.3 * $kEst;
            }
        }

        $memMax = $ctx['budgets']['mem_limit'];
        $bMax = $memMax <= 64 * 1024 * 1024 ? 500 : ($memMax <= 128 * 1024 * 1024 ? 1500 : 4000);
        $bMin = 25;

        if ($ctx['stopped'] === 'time' || $ctx['stopped'] === 'memory') {
            $next = (int) max($bMin, $ops * 0.65);
        } else {
            $raw = $reg['ema_speed'] * $ctx['budgets']['t_target'] * 1000
                / (1 + max(1.0, (float) $reg['k_del']) * (float) $reg['ema_del_ratio']);
            $next = (int) $raw;
            $cap = (int) max($bMin, ceil((int) $reg['batch_size'] * 1.6));
            $next = min($next, $cap);
        }

        $reg['batch_size'] = max($bMin, min($bMax, $next));
        unset($reg);
    }

    /** Прогресс задачи в процентах + признак «известен» (§5.4 плана). */
    function iar_health_job_progress($state)
    {
        $phase = isset($state['phase']) ? $state['phase'] : '';
        if (!empty($state['done']) || $phase === 'done') {
            return array(100.0, true);
        }

        $known = true;
        $pct = 0.0;
        $cursor = isset($state['cursor']) ? $state['cursor'] : array();
        $totals = isset($state['totals']) ? $state['totals'] : array();

        if ($phase === 'scan_originals') {
            $prev = isset($state['estimates']['originals_prev']) ? (int) $state['estimates']['originals_prev'] : 0;
            $cur = isset($totals['originals']) ? (int) $totals['originals'] : 0;
            if ($prev > 0) {
                $pct = 30.0 * min(1.0, $cur / max(1, max($prev, $cur)));
            } else {
                $known = false;
            }
        } elseif ($phase === 'list_cache') {
            $total = isset($state['precount']['entries_all']) ? (int) $state['precount']['entries_all'] : 0;
            $done = isset($cursor['cache_entries_done']) ? (int) $cursor['cache_entries_done'] : 0;
            if ($total > 0 || $done > 0) {
                $pct = 30.0 + 25.0 * min(1.0, $done / max(1, max($total, $done)));
            } else {
                $known = false;
            }
        } elseif ($phase === 'process_buckets') {
            $count = (int) $state['shard_bits'] === 2 ? 64 : 16;
            $bucket = isset($cursor['bucket']) ? (int) $cursor['bucket'] : 0;
            $pct = 55.0 + 40.0 * min(1.0, $bucket / $count);
        } elseif ($phase === 'finalize') {
            $pct = 99.0;
        } elseif ($phase === 'wipe_precount') {
            $known = false;
        } elseif ($phase === 'wipe') {
            $total = isset($state['precount']['cache_total']) ? (int) $state['precount']['cache_total'] : 0;
            $done = isset($totals['deleted_files']) ? (int) $totals['deleted_files'] : 0;
            if ($total > 0) {
                $pct = 100.0 * min(1.0, $done / $total);
            } else {
                $known = false;
            }
        }

        return array(round(min(99.0, max(0.0, $pct)), 1), $known);
    }

    function iar_health_phase_meta($state)
    {
        $phase = isset($state['phase']) ? $state['phase'] : '';
        $map = array(
            'scan_originals' => array(1, 4),
            'list_cache' => array(2, 4),
            'process_buckets' => array(3, 4),
            'finalize' => array(4, 4),
            'wipe_precount' => array(1, 2),
            'wipe' => array(2, 2),
            'done' => array(4, 4),
        );

        return isset($map[$phase]) ? $map[$phase] : array(0, 4);
    }

    /** Компактное состояние задачи для JSON-ответа. */
    function iar_health_job_view($state, $done = false, $tickMs = null, $memUsed = 0, $memLimit = 0)
    {
        $progress = iar_health_job_progress($state);
        $meta = iar_health_phase_meta($state);
        $reg = isset($state['reg']) ? $state['reg'] : array();

        return array(
            'id' => isset($state['job_id']) ? $state['job_id'] : '',
            'mode' => isset($state['mode']) ? $state['mode'] : '',
            'status' => isset($state['status']) ? $state['status'] : '',
            'phase' => isset($state['phase']) ? $state['phase'] : '',
            'phase_index' => $meta[0],
            'phase_total' => $meta[1],
            'progress' => $progress[0],
            'progress_known' => $progress[1],
            'bucket' => isset($state['phase']) && $state['phase'] === 'process_buckets'
                && isset($state['cursor']['bucket'])
                ? (int) $state['cursor']['bucket'] : null,
            'bucket_total' => isset($state['shard_bits']) && (int) $state['shard_bits'] === 2 ? 64 : 16,
            'elapsed_s' => isset($state['created_at']) ? max(0, time() - (int) $state['created_at']) : 0,
            'totals' => isset($state['totals']) ? $state['totals'] : array(),
            'reg' => array(
                'batch_size' => isset($reg['batch_size']) ? (int) $reg['batch_size'] : 0,
                'tick_ms' => $tickMs !== null ? (int) $tickMs : (isset($reg['last_tick_ms']) ? (int) $reg['last_tick_ms'] : 0),
                'stopped_by' => isset($reg['stopped_by']) ? (string) $reg['stopped_by'] : '',
                'mem_used' => (int) $memUsed,
                'mem_limit' => (int) $memLimit,
            ),
            'done' => (bool) $done,
        );
    }

    /** Метаданные снимка для ответов (быстрое восстановление вкладки). */
    function iar_health_snapshot_meta($cfg)
    {
        $snap = iar_health_snapshot_load($cfg);

        return array(
            'has' => $snap !== null,
            'scanned_at' => $snap !== null && isset($snap['scanned_at']) ? $snap['scanned_at'] : null,
            'mode' => $snap !== null && isset($snap['mode']) ? $snap['mode'] : null,
            'cfg_fingerprint' => $snap !== null && isset($snap['cfg_fingerprint']) ? $snap['cfg_fingerprint'] : null,
        );
    }

    /**
     * Диспетчер AJAX. Токен CSRF проверяет вызывающая сторона (index.php)
     * до session_write_close(); здесь — только логика задач.
     *
     * @return array{status:int,body:array}
     */
    function iar_health_ajax($cfg, $post)
    {
        $act = isset($post['ajax_action']) ? (string) $post['ajax_action'] : '';

        if ($act === 'job_start') {
            $mode = isset($post['mode']) ? (string) $post['mode'] : '';
            $force = isset($post['force']) && $post['force'] !== '' && $post['force'] !== '0';
            $r = iar_health_job_start($cfg, $mode, $force);
            if (isset($r['error'])) {
                return iar_health_ajax_error($r['error']);
            }

            return array(
                'status' => 200,
                'body' => array(
                    'ok' => true,
                    'job' => iar_health_job_view($r['state']),
                    'snapshot' => iar_health_snapshot_meta($cfg),
                ),
            );
        }

        if ($act === 'job_tick') {
            $jobId = isset($post['job_id']) ? (string) $post['job_id'] : '';
            $r = iar_health_job_tick($cfg, $jobId);
            if (isset($r['error'])) {
                return iar_health_ajax_error($r['error']);
            }
            if (!empty($r['cancelled'])) {
                return array(
                    'status' => 200,
                    'body' => array(
                        'ok' => true,
                        'job' => array('id' => $jobId, 'status' => 'cancelled', 'done' => true),
                        'snapshot' => iar_health_snapshot_meta($cfg),
                    ),
                );
            }

            $state = $r['state'];
            $done = !empty($r['done']);
            $body = array(
                'ok' => true,
                'job' => iar_health_job_view(
                    $state,
                    $done,
                    isset($r['tick_ms']) ? $r['tick_ms'] : null,
                    isset($r['mem_used']) ? $r['mem_used'] : 0,
                    isset($r['mem_limit']) ? $r['mem_limit'] : 0
                ),
                'snapshot' => iar_health_snapshot_meta($cfg),
            );
            if ($done) {
                $body['html'] = iar_health_section3_html($cfg);
                // Задача закрыта: служебная папка больше не нужна.
                iar_health_remove_tree(iar_health_job_dir($cfg));
                @unlink(iar_health_flag_file($cfg, 'pause.flag'));
                @unlink(iar_health_flag_file($cfg, 'cancel.flag'));
            }

            return array('status' => 200, 'body' => $body);
        }

        if ($act === 'job_pause') {
            $jobId = isset($post['job_id']) ? (string) $post['job_id'] : '';
            $pause = !isset($post['pause']) || $post['pause'] !== '0';
            return iar_health_ajax_pause($cfg, $jobId, $pause);
        }

        if ($act === 'job_cancel') {
            $jobId = isset($post['job_id']) ? (string) $post['job_id'] : '';
            return iar_health_ajax_cancel($cfg, $jobId);
        }

        if ($act === 'job_status') {
            $state = iar_health_job_load($cfg);

            return array(
                'status' => 200,
                'body' => array(
                    'ok' => true,
                    'job' => $state !== null && empty($state['done']) ? iar_health_job_view($state) : null,
                    'snapshot' => iar_health_snapshot_meta($cfg),
                ),
            );
        }

        return iar_health_ajax_error('bad_action');
    }

    function iar_health_ajax_error($code)
    {
        $map = array(
            'bad_mode' => 400,
            'bad_action' => 400,
            'busy' => 409,
            'no_job' => 409,
            'not_writable' => 409,
        );
        $status = isset($map[$code]) ? $map[$code] : 400;

        return array(
            'status' => $status,
            'body' => array('ok' => false, 'error' => $code),
        );
    }

    /** Пауза/продолжение: флаг ставится без ожидания лока, статус — под локом. */
    function iar_health_ajax_pause($cfg, $jobId, $pause)
    {
        $flag = iar_health_flag_file($cfg, 'pause.flag');
        if ($pause) {
            @touch($flag);
        } else {
            @unlink($flag);
        }

        $lock = iar_health_lock_acquire($cfg);
        if ($lock === false) {
            // Тик занят: флаг уже стоит/снят, статус обновит сам тик.
            $state = iar_health_job_load($cfg);

            return array(
                'status' => 202,
                'body' => array(
                    'ok' => true,
                    'job' => $state !== null
                        ? iar_health_job_view($state, false, null, 0, 0)
                        : array('id' => $jobId, 'status' => $pause ? 'pausing' : 'resuming'),
                    'pending' => true,
                ),
            );
        }

        $state = iar_health_job_load($cfg);
        if ($state === null || $state['job_id'] !== $jobId) {
            iar_health_lock_release($lock);

            return iar_health_ajax_error('no_job');
        }
        $state['status'] = $pause ? 'paused' : 'running';
        $state['updated_at'] = time();
        iar_health_job_save($cfg, $state);
        iar_health_lock_release($lock);

        return array(
            'status' => 200,
            'body' => array('ok' => true, 'job' => iar_health_job_view($state)),
        );
    }

    /** Отмена: под локом — сразу; без лока — флаг, тик приберёт сам. */
    function iar_health_ajax_cancel($cfg, $jobId)
    {
        $lock = iar_health_lock_acquire($cfg);
        if ($lock === false) {
            @touch(iar_health_flag_file($cfg, 'cancel.flag'));

            return array(
                'status' => 202,
                'body' => array('ok' => true, 'job' => array('id' => $jobId, 'status' => 'cancelling')),
            );
        }

        $state = iar_health_job_load($cfg);
        if ($state === null || $state['job_id'] !== $jobId) {
            iar_health_lock_release($lock);

            return iar_health_ajax_error('no_job');
        }
        iar_health_remove_tree(iar_health_job_dir($cfg));
        @unlink(iar_health_flag_file($cfg, 'cancel.flag'));
        @unlink(iar_health_flag_file($cfg, 'pause.flag'));
        iar_health_lock_release($lock);

        return array(
            'status' => 200,
            'body' => array('ok' => true, 'job' => array('id' => $jobId, 'status' => 'cancelled', 'done' => true)),
        );
    }

    /**
     * Готовая HTML-разметка секции 3 для ответа job_tick (done).
     * Существует, чтобы view.php оставался единственным местом вёрстки.
     */
    function iar_health_section3_html($cfg)
    {
        $snap = iar_health_snapshot_load($cfg);
        $state = iar_health_job_load($cfg);
        $data = $snap !== null ? iar_health_snapshot_view($snap) : iar_health_empty_view($cfg);

        ob_start();
        iar_health_render_cache($data, $state !== null && empty($state['done']) ? $state : null, true);

        return (string) ob_get_clean();
    }
}
