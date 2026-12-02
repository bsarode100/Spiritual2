<?php
// Session-backed auth helper with secure split-token "Keep me signed in" support.
class Auth {
    private const REMEMBER_COOKIE = 'ss_remember';
    private const REMEMBER_DAYS = 30;

    public static function user(): ?array {
        if (empty($_SESSION['uid'])) return null;
        static $cache = null;
        if ($cache && $cache['id'] == $_SESSION['uid']) return $cache;
        $cache = DB::one('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]);
        return $cache;
    }

    public static function check(): bool { return !empty($_SESSION['uid']); }

    public static function id(): ?int { return $_SESSION['uid'] ?? null; }

    public static function isAdmin(): bool {
        $u = self::user();
        return $u && $u['role'] === 'admin';
    }

    public static function login(int $id, bool $remember = false): void {
        session_regenerate_id(true);
        $_SESSION['uid'] = $id;
        $platform = function_exists('is_native_app') && is_native_app() ? 'app' : 'web';
        try {
            DB::q('UPDATE users SET last_login_at = NOW(), last_active_at = NOW(), last_platform = ? WHERE id = ?', [$platform, $id]);
        } catch (Throwable $e) {
            DB::q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$id]);
        }
        $_SESSION['_last_act_ts'] = time();
        $_SESSION['_last_act_plat'] = $platform;
        if ($remember) {
            self::issueRememberToken($id);
        } else {
            self::revokeCurrentRememberToken();
        }
    }

    public static function logout(): void {
        self::revokeCurrentRememberToken();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function issueRememberToken(int $userId): void {
        if ($userId <= 0) return;
        try {
            $selector  = bin2hex(random_bytes(12));
            $validator = bin2hex(random_bytes(32));
            $expiresTs = time() + (self::REMEMBER_DAYS * 86400);

            // Prune expired tokens for this user and keep persistent device list bounded.
            DB::q('DELETE FROM remember_tokens WHERE user_id = ? AND expires_at < NOW()', [$userId]);
            $existing = DB::all(
                'SELECT id FROM remember_tokens WHERE user_id = ? ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC',
                [$userId]
            );
            if (count($existing) >= 10) {
                $staleIds = array_column(array_slice($existing, 9), 'id');
                if ($staleIds) {
                    DB::q('DELETE FROM remember_tokens WHERE id IN (' . implode(',', array_map('intval', $staleIds)) . ')');
                }
            }

            DB::insert('remember_tokens', [
                'user_id'      => $userId,
                'selector'     => $selector,
                'token_hash'   => hash('sha256', $validator),
                'expires_at'   => date('Y-m-d H:i:s', $expiresTs),
                'last_used_at' => date('Y-m-d H:i:s'),
            ]);
            self::setRememberCookie($selector . ':' . $validator, $expiresTs);
        } catch (Throwable $e) {
            // Best-effort: normal session login still succeeds even before migration.
        }
    }

    public static function resumeFromRememberCookie(): void {
        if (!empty($_SESSION['uid'])) return;
        $raw = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if ($raw === '') return;

        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $m)) {
            self::clearRememberCookie();
            return;
        }
        [$selector, $validator] = [$m[1], $m[2]];

        try {
            $row = DB::one(
                "SELECT rt.*, u.status
                   FROM remember_tokens rt
                   JOIN users u ON u.id = rt.user_id
                  WHERE rt.selector = ?
                  LIMIT 1",
                [$selector]
            );
            if (!$row || ($row['status'] ?? '') !== 'active') {
                if ($row) {
                    DB::q('DELETE FROM remember_tokens WHERE id = ?', [$row['id']]);
                }
                self::clearRememberCookie();
                return;
            }
            if (strtotime((string)$row['expires_at']) <= time()) {
                DB::q('DELETE FROM remember_tokens WHERE id = ?', [$row['id']]);
                self::clearRememberCookie();
                return;
            }
            if (!hash_equals((string)$row['token_hash'], hash('sha256', $validator))) {
                // Token mismatch — remove row cleanly to invalidate potentially stolen selector.
                DB::q('DELETE FROM remember_tokens WHERE id = ?', [$row['id']]);
                self::clearRememberCookie();
                return;
            }

            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$row['user_id'];
            $platform = function_exists('is_native_app') && is_native_app() ? 'app' : 'web';
            try {
                DB::q('UPDATE users SET last_login_at = NOW(), last_active_at = NOW(), last_platform = ? WHERE id = ?', [$platform, (int)$row['user_id']]);
            } catch (Throwable $e) {
                DB::q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [(int)$row['user_id']]);
            }
            $_SESSION['_last_act_ts'] = time();
            $_SESSION['_last_act_plat'] = $platform;

            // Throttle validator rotation by 60s so parallel asset/media requests stay consistent.
            $lastUsed = !empty($row['last_used_at']) ? strtotime((string)$row['last_used_at']) : 0;
            if ($lastUsed === 0 || (time() - $lastUsed) > 60) {
                $newValidator = bin2hex(random_bytes(32));
                $newExpiresTs = time() + (self::REMEMBER_DAYS * 86400);
                DB::update('remember_tokens', [
                    'token_hash'   => hash('sha256', $newValidator),
                    'expires_at'   => date('Y-m-d H:i:s', $newExpiresTs),
                    'last_used_at' => date('Y-m-d H:i:s'),
                ], ['id' => $row['id']]);
                self::setRememberCookie($selector . ':' . $newValidator, $newExpiresTs);
            }
        } catch (Throwable $e) {
            // Safe fallback to signed-out state if DB is temporarily unreachable.
        }
    }

    public static function revokeCurrentRememberToken(): void {
        $raw = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if (preg_match('/^([a-f0-9]{24}):[a-f0-9]{64}$/', $raw, $m)) {
            try {
                DB::q('DELETE FROM remember_tokens WHERE selector = ?', [$m[1]]);
            } catch (Throwable $e) {}
        }
        self::clearRememberCookie();
    }

    public static function revokeAllRememberTokens(int $userId): void {
        if ($userId <= 0) return;
        try {
            DB::q('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);
        } catch (Throwable $e) {}
        if ((int)($_SESSION['uid'] ?? 0) === $userId) {
            self::clearRememberCookie();
        }
    }

    public static function clearRememberCookie(): void {
        unset($_COOKIE[self::REMEMBER_COOKIE]);
        if (!headers_sent()) {
            setcookie(self::REMEMBER_COOKIE, '', [
                'expires'  => time() - 42000,
                'path'     => '/',
                'secure'   => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private static function setRememberCookie(string $value, int $expiresTs): void {
        $_COOKIE[self::REMEMBER_COOKIE] = $value;
        if (!headers_sent()) {
            setcookie(self::REMEMBER_COOKIE, $value, [
                'expires'  => $expiresTs,
                'path'     => '/',
                'secure'   => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private static function isHttps(): bool {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        return (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function touchActivity(bool $force = false): void {
        $uid = (int)($_SESSION['uid'] ?? 0);
        if ($uid <= 0) return;

        $platform = function_exists('is_native_app') && is_native_app() ? 'app' : 'web';
        $lastTs = (int)($_SESSION['_last_act_ts'] ?? 0);
        $lastPlat = (string)($_SESSION['_last_act_plat'] ?? '');
        if (!$force && $lastTs > 0 && (time() - $lastTs) < 300 && $lastPlat === $platform) {
            return;
        }

        $_SESSION['_last_act_ts'] = time();
        $_SESSION['_last_act_plat'] = $platform;
        try {
            DB::q('UPDATE users SET last_active_at = NOW(), last_platform = ? WHERE id = ?', [$platform, $uid]);
        } catch (Throwable $e) { /* pre-migration fallback */ }
    }

    public static function require(): void {
        if (!self::check()) {
            $_SESSION['flash_error'] = 'Please sign in to continue.';
            redirect('/login');
        }
    }

    public static function requireAdmin(): void {
        if (!self::isAdmin()) {
            http_response_code(403);
            echo "Forbidden — admin only.";
            exit;
        }
    }
}
