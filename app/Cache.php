<?php
/**
 * Lightweight request-local + optional Redis cache & session configurator.
 * Automatically falls back to process memory when phpredis or REDIS_* is absent.
 */
class Cache {
    private static ?object $redis = null;
    private static bool $attempted = false;
    private static bool $useAclAuth = false;
    private static array $local = [];
    private static string $prefix = 'ss:';

    public static function configurePrefix(array $cfg): void {
        $key = (string)($cfg['app']['key'] ?? 'spiritual');
        self::$prefix = 'ss_' . substr(sha1($key), 0, 8) . ':';
    }

    public static function client(array $cfg = []): ?object {
        if (self::$attempted) {
            return self::$redis;
        }
        self::$attempted = true;

        $cfg = $cfg ?: ($GLOBALS['CFG'] ?? []);
        self::configurePrefix($cfg);

        $rCfg = $cfg['redis'] ?? [];
        $host = trim((string)($rCfg['host'] ?? ''));
        if ($host === '' || !class_exists('Redis')) {
            return null;
        }

        try {
            $port = (int)($rCfg['port'] ?? 6379);
            $tls  = !empty($rCfg['tls']);
            $connectHost = $tls ? ('tls://' . $host) : $host;

            $r = new Redis();
            if (!@$r->connect($connectHost, $port, 0.45)) {
                return null;
            }
            $user = trim((string)($rCfg['user'] ?? ''));
            $pass = (string)($rCfg['password'] ?? '');
            if ($pass !== '') {
                $placeholderUser = ($user === '' || in_array(strtolower($user), ['default', 'redis'], true));
                $authed = false;
                if (!$placeholderUser) {
                    try {
                        if (@$r->auth([$user, $pass])) {
                            $authed = true;
                            self::$useAclAuth = true;
                        }
                    } catch (Throwable $e) {}
                }
                if (!$authed) {
                    try {
                        if (@$r->auth($pass)) {
                            $authed = true;
                            self::$useAclAuth = false;
                        }
                    } catch (Throwable $e) {}
                }
                if (!$authed && $placeholderUser && $user !== '') {
                    try {
                        if (@$r->auth([$user, $pass])) {
                            $authed = true;
                            self::$useAclAuth = true;
                        }
                    } catch (Throwable $e) {}
                }
                if (!$authed) {
                    return null;
                }
            }
            $db = (int)($rCfg['db'] ?? 0);
            if ($db > 0) {
                @$r->select($db);
            }
            @$r->setOption(Redis::OPT_READ_TIMEOUT, 0.45);
            if (@$r->ping() === false) {
                return null;
            }
            self::$redis = $r;
            return self::$redis;
        } catch (Throwable $e) {
            self::$redis = null;
            return null;
        }
    }

    public static function enabled(): bool {
        return self::client() !== null;
    }

    public static function configureSessionHandler(array $cfg): void {
        if (!extension_loaded('redis')) {
            return;
        }
        $r = self::client($cfg);
        if (!$r) {
            return;
        }
        $rCfg = $cfg['redis'] ?? [];
        $host = trim((string)($rCfg['host'] ?? ''));
        if ($host === '') return;

        $scheme = !empty($rCfg['tls']) ? 'tls://' : 'tcp://';
        $port   = (int)($rCfg['port'] ?? 6379);
        $user   = trim((string)($rCfg['user'] ?? ''));
        $pass   = (string)($rCfg['password'] ?? '');
        $db     = (int)($rCfg['db'] ?? 0);

        $params = [
            'timeout=' . rawurlencode('0.5'),
            'database=' . $db,
            'prefix=' . rawurlencode(self::$prefix . 'sess:'),
        ];
        if ($pass !== '') {
            if (self::$useAclAuth && $user !== '') {
                $params[] = 'auth[]=' . rawurlencode($user);
                $params[] = 'auth[]=' . rawurlencode($pass);
            } else {
                $params[] = 'auth=' . rawurlencode($pass);
            }
        }
        $savePath = $scheme . $host . ':' . $port . '?' . implode('&', $params);
        @ini_set('session.save_handler', 'redis');
        @ini_set('session.save_path', $savePath);
    }

    public static function get(string $key, $default = null) {
        if (array_key_exists($key, self::$local)) {
            return self::$local[$key];
        }
        $r = self::client();
        if (!$r) {
            return $default;
        }
        try {
            $raw = $r->get(self::$prefix . $key);
            if ($raw === false || $raw === null) {
                return $default;
            }
            $decoded = json_decode((string)$raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $default;
            }
            return self::$local[$key] = $decoded;
        } catch (Throwable $e) {
            return $default;
        }
    }

    public static function set(string $key, $value, int $ttl = 60): void {
        self::$local[$key] = $value;
        $r = self::client();
        if (!$r) {
            return;
        }
        try {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) return;
            if ($ttl > 0) {
                $r->setex(self::$prefix . $key, $ttl, $encoded);
            } else {
                $r->set(self::$prefix . $key, $encoded);
            }
        } catch (Throwable $e) {
            // ignore transient Redis write error
        }
    }

    public static function delete(string ...$keys): void {
        $prefixed = [];
        foreach ($keys as $k) {
            unset(self::$local[$k]);
            $prefixed[] = self::$prefix . $k;
        }
        $r = self::client();
        if ($r && $prefixed) {
            try {
                $r->del(...$prefixed);
            } catch (Throwable $e) {}
        }
    }

    public static function remember(string $key, int $ttl, callable $loader) {
        if (array_key_exists($key, self::$local)) {
            return self::$local[$key];
        }
        $sentinel = new stdClass();
        $hit = self::get($key, $sentinel);
        if ($hit !== $sentinel) {
            return $hit;
        }
        $value = $loader();
        self::set($key, $value, $ttl);
        return $value;
    }

    public static function incrementWindow(string $key, int $ttl): ?int {
        $r = self::client();
        if (!$r) {
            return null;
        }
        try {
            $full = self::$prefix . $key;
            $val = (int)$r->incr($full);
            if ($val === 1) {
                $r->expire($full, max(1, $ttl));
            }
            return $val;
        } catch (Throwable $e) {
            return null;
        }
    }
}
