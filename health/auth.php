<?php

/**
 * Вход в панель по одному паролю. Логина нет намеренно.
 *
 * Надёжность обеспечивается тем, что есть в любом PHP:
 *   - пароль берётся из config.php (ключ 'health_password'), не из кода;
 *   - сравнение через hash_equals — без утечки по времени;
 *   - в сессии хранится отпечаток пароля, поэтому смена пароля в конфиге
 *     немедленно разлогинивает всех;
 *   - POST защищён токеном из сессии (CSRF), cookie HttpOnly + SameSite;
 *   - перебор тормозится задержкой и счётчиком попыпок по IP в log/.
 *
 * Пустой пароль = панель выключена: она не показывает ничего, кроме
 * инструкции, как задать пароль. Это безопасное состояние по умолчанию.
 *
 * Синтаксис PHP 7.0 — файл работает и на legacy-движке.
 */

if (!function_exists('iar_health_gate')) {
    /**
     * @param array $cfg    конфиг (нужны health_password, log_dir)
     * @param array $server $_SERVER
     * @param array $post   $_POST
     *
     * @return array{state:string,message:string}
     *               state: 'disabled' | 'login' | 'ok'
     */
    function iar_health_gate($cfg, $server, $post)
    {
        $password = isset($cfg['health_password']) && is_string($cfg['health_password'])
            ? $cfg['health_password'] : '';
        if ($password === '') {
            return array('state' => 'disabled', 'message' => '');
        }

        iar_health_session($server);
        $stamp = hash('sha256', $password);

        if (isset($_SESSION['iar_health_stamp']) && hash_equals($stamp, (string) $_SESSION['iar_health_stamp'])) {
            if (isset($post['action']) && $post['action'] === 'logout') {
                if (iar_health_token_ok($post)) {
                    iar_health_logout();

                    return array('state' => 'login', 'message' => 'Вы вышли из панели.');
                }

                return array('state' => 'ok', 'message' => '');
            }

            return array('state' => 'ok', 'message' => '');
        }

        if (!isset($post['password']) || !is_string($post['password'])) {
            return array('state' => 'login', 'message' => '');
        }

        if (!iar_health_token_ok($post)) {
            return array('state' => 'login', 'message' => 'Форма устарела. Обновите страницу и повторите.');
        }

        $ip = isset($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : 'unknown';
        $wait = iar_health_throttle_check($cfg, $ip);
        if ($wait > 0) {
            return array(
                'state' => 'login',
                'message' => 'Слишком много неверных попыток. Повторите через ' . $wait . ' с.',
            );
        }

        if (!hash_equals($password, $post['password'])) {
            sleep(1);
            iar_health_throttle_fail($cfg, $ip);

            return array('state' => 'login', 'message' => 'Неверный пароль.');
        }

        session_regenerate_id(true);
        $_SESSION['iar_health_stamp'] = $stamp;
        $_SESSION['iar_health_token'] = bin2hex(random_bytes(16));
        iar_health_throttle_reset($cfg, $ip);

        return array('state' => 'ok', 'message' => '');
    }

    /** Сессия с закрытой cookie; повторный вызов безопасен. */
    function iar_health_session($server)
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (!isset($_SESSION['iar_health_token'])) {
                $_SESSION['iar_health_token'] = bin2hex(random_bytes(16));
            }

            return;
        }

        $https = (isset($server['HTTPS']) && $server['HTTPS'] !== '' && $server['HTTPS'] !== 'off')
            || (isset($server['SERVER_PORT']) && (int) $server['SERVER_PORT'] === 443);
        $path = isset($server['SCRIPT_NAME']) ? dirname((string) $server['SCRIPT_NAME']) : '/';
        $path = str_replace('\\', '/', $path);
        $path = rtrim($path, '/') . '/';

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // SameSite появился в PHP 7.3; на более старых ini просто игнорируется.
        ini_set('session.cookie_samesite', 'Lax');
        session_name('iar_health');
        session_set_cookie_params(0, $path, '', $https, true);
        session_start();

        if (!isset($_SESSION['iar_health_token'])) {
            $_SESSION['iar_health_token'] = bin2hex(random_bytes(16));
        }
    }

    function iar_health_token()
    {
        return isset($_SESSION['iar_health_token']) ? (string) $_SESSION['iar_health_token'] : '';
    }

    function iar_health_token_ok($post)
    {
        $sent = isset($post['token']) && is_string($post['token']) ? $post['token'] : '';
        $own = iar_health_token();

        return $own !== '' && $sent !== '' && hash_equals($own, $sent);
    }

    function iar_health_logout()
    {
        $_SESSION = array();
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        session_start();
        session_regenerate_id(true);
        $_SESSION['iar_health_token'] = bin2hex(random_bytes(16));
    }

    /** Файл счётчика попыток: один на панель, записи по IP. */
    function iar_health_throttle_file($cfg)
    {
        $dir = isset($cfg['log_dir']) && is_string($cfg['log_dir']) ? $cfg['log_dir'] : '';
        if ($dir === '') {
            return '';
        }

        return rtrim($dir, '/') . '/health-auth.json';
    }

    /** @return array<string,array{fails:int,until:int}> */
    function iar_health_throttle_read($file)
    {
        if ($file === '' || !is_file($file)) {
            return array();
        }

        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return array();
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return array();
        }

        $now = time();
        $clean = array();
        foreach ($data as $ip => $row) {
            if (!is_string($ip) || !is_array($row)) {
                continue;
            }
            $until = isset($row['until']) ? (int) $row['until'] : 0;
            if ($until > $now - 3600) {
                $clean[$ip] = array('fails' => isset($row['fails']) ? (int) $row['fails'] : 0, 'until' => $until);
            }
        }

        return $clean;
    }

    function iar_health_throttle_write($file, $data)
    {
        if ($file === '') {
            return;
        }

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents($file, json_encode($data), LOCK_EX);
    }

    /** Сколько секунд ещё ждать; 0 — можно пробовать. */
    function iar_health_throttle_check($cfg, $ip)
    {
        $data = iar_health_throttle_read(iar_health_throttle_file($cfg));
        if (!isset($data[$ip])) {
            return 0;
        }

        $left = $data[$ip]['until'] - time();

        return $left > 0 ? $left : 0;
    }

    /** Пять ошибок подряд закрывают вход на минуту, дальше — до пяти минут. */
    function iar_health_throttle_fail($cfg, $ip)
    {
        $file = iar_health_throttle_file($cfg);
        $data = iar_health_throttle_read($file);
        $fails = isset($data[$ip]) ? $data[$ip]['fails'] + 1 : 1;
        $penalty = 0;
        if ($fails >= 5) {
            $penalty = min(300, 60 * (int) floor($fails / 5));
        }

        $data[$ip] = array('fails' => $fails, 'until' => time() + $penalty);
        iar_health_throttle_write($file, $data);
    }

    function iar_health_throttle_reset($cfg, $ip)
    {
        $file = iar_health_throttle_file($cfg);
        $data = iar_health_throttle_read($file);
        if (isset($data[$ip])) {
            unset($data[$ip]);
            iar_health_throttle_write($file, $data);
        }
    }
}
