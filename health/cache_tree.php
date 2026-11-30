<?php

/**
 * Секция 3: объём кеша деревом по ОРИГИНАЛЬНЫМ путям.
 *
 * Имя кеш-файла содержит md5 относительного пути оригинала, но не сам путь:
 *     photo__800x600__{md5}_{version}{fingerprint}.jpg
 * Поэтому панель строит обратный словарь: обходит корень оригиналов и
 * считает md5 для каждого относительного пути. Дальше кеш раскладывается
 * по этому словарю, а вес суммируется вверх по всем родительским папкам —
 * как в дереве размеров каталогов (WinDirStat / tree size).
 *
 * Хеш не обратим, и это правильно: имена кеша не раскрывают структуру сайта.
 * Кеш без живого оригинала попадает в отдельный узел «оригинал удалён».
 *
 * Обход ограничен лимитом файлов, чтобы панель не съедала время воркера
 * на огромных библиотеках: при упоре в лимит показывается явная пометка.
 */

if (!function_exists('iar_health_cache_tree')) {
    /**
     * @return array{tree:array,totals:array,limits:array,scan:array}
     */
    function iar_health_cache_tree($cfg, $maxOriginals = 20000, $maxCacheFiles = 50000)
    {
        $base = isset($cfg['base']) ? rtrim((string) $cfg['base'], '/\\') : '';
        $cacheDir = (string) $cfg['cache_dir'];

        $index = array();
        $originals = 0;
        $originalsTruncated = false;
        $originalBytes = 0;

        if ($base !== '' && is_dir($base)) {
            $allowed = isset($cfg['allowed']) ? $cfg['allowed'] : array();
            // Служебные каталоги не originals: иначе файлы кеша попали бы
            // в словарь путей и исказили и число оригиналов, и дерево.
            $skip = array(
                rtrim(str_replace('\\', '/', $cacheDir), '/'),
                rtrim(str_replace('\\', '/', (string) $cfg['log_dir']), '/'),
                rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/vendor',
                rtrim(str_replace('\\', '/', __DIR__), '/'),
            );
            $iterator = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                    function ($current) use ($skip) {
                        $name = $current->getFilename();
                        if ($current->isDir() && (substr($name, 0, 1) === '.'
                            || $name === 'vendor' || $name === 'node_modules')) {
                            return false;
                        }
                        $path = str_replace('\\', '/', $current->getPathname());
                        foreach ($skip as $prefix) {
                            if ($prefix !== '' && strpos($path . '/', rtrim($prefix, '/') . '/') === 0) {
                                return false;
                            }
                        }

                        return true;
                    }
                ),
                RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $ext = strtolower($item->getExtension());
                if ($allowed !== array() && !in_array($ext, $allowed, true)) {
                    continue;
                }
                if ($originals >= $maxOriginals) {
                    $originalsTruncated = true;
                    break;
                }

                $path = str_replace('\\', '/', $item->getPathname());
                $relative = strpos($path, $base) === 0 ? substr($path, strlen($base)) : $path;
                $relative = ltrim($relative, '/');
                $index[md5($relative)] = $relative;
                $originals++;
                $originalBytes += (int) $item->getSize();
            }
        }

        $files = 0;
        $bytes = 0;
        $cacheTruncated = false;
        $orphanFiles = 0;
        $orphanBytes = 0;
        $byExtension = array();
        $leaves = array();

        if (is_dir($cacheDir)) {
            $dir = new DirectoryIterator($cacheDir);
            foreach ($dir as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $name = $entry->getFilename();
                if (substr($name, 0, 1) === '.' || substr($name, -5) === '.lock') {
                    continue;
                }
                if ($files >= $maxCacheFiles) {
                    $cacheTruncated = true;
                    break;
                }

                $size = (int) $entry->getSize();
                $files++;
                $bytes += $size;

                $ext = strtolower($entry->getExtension());
                if (!isset($byExtension[$ext])) {
                    $byExtension[$ext] = array('files' => 0, 'bytes' => 0);
                }
                $byExtension[$ext]['files']++;
                $byExtension[$ext]['bytes'] += $size;

                $hash = iar_health_cache_hash($name);
                if ($hash === null || !isset($index[$hash])) {
                    $orphanFiles++;
                    $orphanBytes += $size;
                    $key = '!orphan';
                } else {
                    $key = $index[$hash];
                }

                if (!isset($leaves[$key])) {
                    $leaves[$key] = array('files' => 0, 'bytes' => 0);
                }
                $leaves[$key]['files']++;
                $leaves[$key]['bytes'] += $size;
            }
        }

        $tree = iar_health_tree_build($leaves);

        return array(
            'tree' => $tree,
            'totals' => array(
                'files' => $files,
                'bytes' => $bytes,
                'orphan_files' => $orphanFiles,
                'orphan_bytes' => $orphanBytes,
                'by_extension' => $byExtension,
            ),
            'limits' => array(
                'originals_truncated' => $originalsTruncated,
                'cache_truncated' => $cacheTruncated,
                'max_originals' => $maxOriginals,
                'max_cache_files' => $maxCacheFiles,
            ),
            'scan' => array(
                'base' => $base,
                'cache_dir' => $cacheDir,
                'originals' => $originals,
                'original_bytes' => $originalBytes,
                'writable' => is_dir($cacheDir) && is_writable($cacheDir),
            ),
        );
    }

    /** Из имени кеш-файла достаём 32-символьный md5 относительного пути. */
    function iar_health_cache_hash($name)
    {
        $parts = explode('__', $name);
        $count = count($parts);
        if ($count < 3) {
            return null;
        }

        $tail = $parts[$count - 1];
        if (preg_match('/^([0-9a-f]{32})_/', $tail, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Листья (относительные пути оригиналов) → дерево с суммами по папкам.
     * Каждый узел: name, path, bytes, files, children, leaf.
     */
    function iar_health_tree_build($leaves)
    {
        $root = array('name' => '/', 'path' => '', 'bytes' => 0, 'files' => 0, 'children' => array(), 'leaf' => false);

        foreach ($leaves as $path => $stat) {
            $orphan = $path === '!orphan';
            $segments = $orphan ? array('оригинал удалён') : explode('/', $path);
            $node = &$root;
            $node['bytes'] += $stat['bytes'];
            $node['files'] += $stat['files'];
            $walked = '';

            foreach ($segments as $i => $segment) {
                $isLeaf = $i === count($segments) - 1;
                $walked = $walked === '' ? $segment : $walked . '/' . $segment;
                if (!isset($node['children'][$segment])) {
                    $node['children'][$segment] = array(
                        'name' => $segment,
                        'path' => $orphan ? '!orphan' : $walked,
                        'bytes' => 0,
                        'files' => 0,
                        'children' => array(),
                        'leaf' => $isLeaf,
                    );
                }
                $node = &$node['children'][$segment];
                $node['bytes'] += $stat['bytes'];
                $node['files'] += $stat['files'];
                if ($isLeaf) {
                    $node['leaf'] = true;
                }
            }
            unset($node);
        }

        iar_health_tree_sort($root);

        return $root;
    }

    /** Сортировка по весу: тяжёлое сверху, как в дереве размеров. */
    function iar_health_tree_sort(&$node)
    {
        foreach ($node['children'] as &$child) {
            iar_health_tree_sort($child);
        }
        unset($child);

        uasort($node['children'], function ($a, $b) {
            if ($a['bytes'] === $b['bytes']) {
                return strcmp($a['name'], $b['name']);
            }

            return $a['bytes'] < $b['bytes'] ? 1 : -1;
        });
    }

    /** Человекочитаемый вес: 1 КБ = 1024 байта. */
    function iar_health_bytes($bytes)
    {
        $units = array('Б', 'КБ', 'МБ', 'ГБ', 'ТБ');
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) (int) $value : number_format($value, $value < 10 ? 2 : 1, '.', ' ')) . ' ' . $units[$unit];
    }
}
