<?php
declare(strict_types=1);

final class SessionStorage
{
    public const IDLE_SECONDS = 86400;

    public static function directory(string $projectRoot): string
    {
        return sys_get_temp_dir() . '/vega-sessions-' . substr(hash('sha256', $projectRoot), 0, 16);
    }

    public static function expired(mixed $lastRequest, int $now): bool
    {
        return !is_int($lastRequest) || $lastRequest > $now || $now - $lastRequest >= self::IDLE_SECONDS;
    }

    public static function start(string $projectRoot): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        if (ini_get('session.save_handler') !== 'files') {
            throw new RuntimeException('The configured session handler requires a separate retention setup.');
        }
        $directory = self::directory($projectRoot);
        if (is_link($directory)) throw new RuntimeException('Session directory must not be a link.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the private session directory.');
        }
        session_save_path($directory);
        if (!session_start([
            'use_strict_mode' => 1,
            'use_only_cookies' => 1,
            'gc_maxlifetime' => self::IDLE_SECONDS,
            'gc_probability' => 0,
            'cookie_lifetime' => self::IDLE_SECONDS,
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ])) throw new RuntimeException('Unable to start the session.');

        $now = time();
        // No legacy session without a timestamp receives an unlimited lifetime.
        if (self::expired($_SESSION['vega_last_request_at'] ?? null, $now)) {
            $_SESSION = [];
            if (!session_regenerate_id(true)) throw new RuntimeException('Unable to renew the session.');
        }
        $_SESSION['vega_last_request_at'] = $now;
        $cookie = session_get_cookie_params();
        unset($cookie['lifetime']);
        $cookie['expires'] = $now + self::IDLE_SECONDS;
        setcookie(session_name(), session_id(), $cookie);
    }

    public static function maintain(string $directory, bool $apply, ?int $now = null): array
    {
        if (is_link($directory)) throw new RuntimeException('Session directory must not be a link.');
        $result = ['expired_files'=>0, 'deleted_files'=>0, 'busy_files'=>0];
        if (!is_dir($directory)) return $result;
        $cutoff = ($now ?? time()) - self::IDLE_SECONDS;
        $files = glob($directory . '/sess_*');
        if ($files === false) throw new RuntimeException('Unable to list session files.');
        foreach ($files as $path) {
            if (is_link($path) || !is_file($path) || !preg_match('/^sess_[a-zA-Z0-9,-]{16,256}$/D', basename($path))) continue;
            $file = @fopen($path, 'r+b');
            if ($file === false) {
                if (!file_exists($path)) continue;
                throw new RuntimeException('Unable to inspect a session file.');
            }
            try {
                if (!flock($file, LOCK_EX | LOCK_NB)) { $result['busy_files']++; continue; }
                $stat = fstat($file);
                if ($stat === false) throw new RuntimeException('Unable to inspect session age.');
                if ($stat['mtime'] > $cutoff) continue;
                $result['expired_files']++;
                if ($apply) {
                    if (!@unlink($path)) throw new RuntimeException('Unable to remove an expired session file.');
                    $result['deleted_files']++;
                }
            } finally {
                flock($file, LOCK_UN);
                fclose($file);
            }
        }
        return $result;
    }
}
