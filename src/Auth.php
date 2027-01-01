<?php
declare(strict_types=1);

namespace Cms;

/**
 * Konta, ochrona przed zgadywaniem haseł, sesja i CSRF.
 */
final class Auth
{
    private const USER_PATTERN = '/^[a-zA-Z0-9._-]{3,40}$/';
    public const MIN_PASSWORD = 12;
    private const WINDOW = 900;
    private const MAX_PER_IP = 5;
    private const MAX_PER_USER = 20;

    public function __construct(
        private readonly string $storage,
        private readonly int $idleTimeout = 7200,
        private readonly int $lifetime = 28800,
    ) {
    }

    /** @return array<string, array{hash: string}> */
    public function users(): array
    {
        $file = $this->storage . '/users.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    public function setPassword(string $user, string $password): void
    {
        if (!preg_match(self::USER_PATTERN, $user)) {
            throw new UserError('Login: 3–40 znaków (litery, cyfry, . _ -).');
        }
        if (Text::length($password) < self::MIN_PASSWORD) {
            throw new UserError('Hasło musi mieć co najmniej ' . self::MIN_PASSWORD . ' znaków.');
        }
        if (strlen($password) > 72) {
            throw new UserError('Hasło jest za długie (maksymalnie 72 bajty).');
        }
        $users = $this->users();
        // bcrypt działa na każdym hostingu, więc users.json można przenosić między serwerami
        $users[$user] = ['hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])];
        Store::write($this->storage . '/users.json', $users);
    }

    public function deleteUser(string $user): bool
    {
        $users = $this->users();
        if (!isset($users[$user])) {
            return false;
        }
        unset($users[$user]);
        Store::write($this->storage . '/users.json', $users);
        return true;
    }

    public static function generatePassword(): string
    {
        $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $groups = [];
        for ($g = 0; $g < 4; $g++) {
            $group = '';
            for ($i = 0; $i < 4; $i++) {
                $group .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $groups[] = $group;
        }
        return implode('-', $groups);
    }

    /** Sprawdza hasło z limitem prób. */
    public function verify(string $user, string $password, string $ip): bool
    {
        $keys = ['ip:' . $ip => self::MAX_PER_IP, 'user:' . strtolower(substr($user, 0, 40)) => self::MAX_PER_USER];
        // próbę liczymy przed sprawdzeniem hasła, aby równoległe żądania nie omijały limitu
        $this->throttle(static function (array $log) use ($keys): array {
            foreach ($keys as $key => $max) {
                if (count($log[$key] ?? []) >= $max) {
                    throw new UserError('Zbyt wiele nieudanych prób. Spróbuj ponownie za 15 minut.');
                }
            }
            foreach ($keys as $key => $_) {
                $log[$key][] = time();
            }
            return $log;
        });

        $hash = $this->users()[$user]['hash'] ?? null;
        // stały czas odpowiedzi także dla nieistniejącego loginu
        $ok = password_verify($password, $hash ?? '$2y$12$abcdefghijklmnopqrstuuMtVE0nTi5rYXm4BuRPmQAn2fV2QbT6e') && $hash !== null;

        if ($ok) {
            $this->throttle(static function (array $log) use ($keys): array {
                return array_diff_key($log, $keys);
            });
        }
        $this->log(($ok ? 'login-ok' : 'login-fail') . ' user=' . preg_replace('/[^a-zA-Z0-9._-]/', '?', substr($user, 0, 40)) . ' ip=' . $ip);

        return $ok;
    }

    public function clearThrottle(): void
    {
        $this->throttle(static fn(): array => []);
    }

    private function throttle(callable $change): void
    {
        $handle = fopen($this->storage . '/throttle.json', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Brak dostępu do storage/throttle.json');
        }
        try {
            $log = json_decode((string) stream_get_contents($handle), true);
            $since = time() - self::WINDOW;
            $fresh = [];
            foreach (is_array($log) ? $log : [] as $key => $times) {
                $times = array_values(array_filter($times, static fn($t): bool => $t > $since));
                if ($times) {
                    $fresh[$key] = $times;
                }
            }
            $new = $change($fresh);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($new));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function log(string $message): void
    {
        @file_put_contents($this->storage . '/logs/security.log', date('c') . ' ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public function startSession(bool $https, string $cookiePath): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $this->lifetime);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        // własny katalog sesji – na hostingu współdzielonym /tmp bywa wspólny
        session_save_path($this->storage . '/sessions');
        session_name($https ? '__Secure-mcms' : 'mcms');
        session_set_cookie_params(['lifetime' => 0, 'path' => $cookiePath, 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
        session_start();
    }

    public function login(string $user): void
    {
        session_regenerate_id(true);
        $_SESSION = [
            'user' => $user,
            'fingerprint' => $this->fingerprint($user),
            'created' => time(),
            'seen' => time(),
            'csrf' => bin2hex(random_bytes(32)),
        ];
    }

    /** Zalogowany użytkownik; sesja wygasa po bezczynności i po zmianie hasła. */
    public function currentUser(): ?string
    {
        $user = $_SESSION['user'] ?? null;
        if (!is_string($user)) {
            return null;
        }
        $expired = time() - ($_SESSION['seen'] ?? 0) > $this->idleTimeout
            || time() - ($_SESSION['created'] ?? 0) > $this->lifetime
            || !hash_equals($this->fingerprint($user), (string) ($_SESSION['fingerprint'] ?? ''));
        if ($expired) {
            $this->logout();
            return null;
        }
        $_SESSION['seen'] = time();
        return $user;
    }

    private function fingerprint(string $user): string
    {
        return hash('sha256', $this->users()[$user]['hash'] ?? random_bytes(16));
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public function checkCsrf(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }
}
