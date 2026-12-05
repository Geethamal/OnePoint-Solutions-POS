<?php
// Login, sessions, CSRF protection and role checks.
declare(strict_types=1);

const MAX_FAILS_PER_USER = 5;   // within LOCKOUT_MINUTES
const MAX_FAILS_PER_IP   = 20;
const LOCKOUT_MINUTES    = 15;

function start_session(): void
{
    session_name('POSSESSID');
    session_set_cookie_params([
        'lifetime' => 0,           // gone when the browser closes
        'path'     => '/',
        'secure'   => (bool) config('secure_cookies', true),
        'httponly' => true,        // page scripts cannot read it
        'samesite' => 'Strict',    // not sent from other websites
    ]);
    // On shared hosting, keep session files in our own private folder instead of a shared temp folder.
    $sessionPath = config('session_path');
    if (is_string($sessionPath) && $sessionPath !== '') {
        if (!is_dir($sessionPath)) {
            @mkdir($sessionPath, 0700, true);
        }
        session_save_path($sessionPath);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();

    // Idle timeout.
    $idle = (int) config('session_idle_minutes', 120) * 60;
    $now = time();
    if (isset($_SESSION['user_id'], $_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > $idle) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = $now;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Every request that changes data must carry the CSRF token in the X-CSRF-Token header. */
function check_csrf(): void
{
    if (in_array(request_method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        throw new ApiError(403, 'Security token missing or expired. Please reload the page.');
    }
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $stmt = db()->prepare('SELECT id, username, full_name, role FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch() ?: null;
        if ($user === null) {
            $_SESSION = []; // account removed or deactivated
        }
    }
    return $user;
}

function require_login(): array
{
    return current_user() ?? throw new ApiError(401, 'Please log in.');
}

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'admin') {
        throw new ApiError(403, 'Only an admin can do this.');
    }
    return $user;
}

function login(string $username, string $password): array
{
    $pdo = db();
    $ip = client_ip();

    // Too many recent failures for this username or this computer? Refuse without checking the password.
    $since = date('Y-m-d H:i:s', time() - LOCKOUT_MINUTES * 60);
    $stmt = $pdo->prepare('SELECT
        SUM(username = ?) AS user_fails, COUNT(*) AS ip_fails
        FROM login_attempts WHERE success = 0 AND attempted_at > ? AND (username = ? OR ip = ?)');
    $stmt->execute([$username, $since, $username, $ip]);
    $fails = $stmt->fetch();
    if ((int) $fails['user_fails'] >= MAX_FAILS_PER_USER || (int) $fails['ip_fails'] >= MAX_FAILS_PER_IP) {
        throw new ApiError(429, 'Too many failed logins. Try again in ' . LOCKOUT_MINUTES . ' minutes.');
    }

    $stmt = $pdo->prepare('SELECT id, username, full_name, role, password_hash FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $row = $stmt->fetch();

    // Always run password_verify so a wrong username takes as long as a wrong password.
    $hash = $row['password_hash'] ?? '$2y$12$m2iITAmvBDlaLt8UtDeU.efLQPpkGkQkDTOv2nTQUJR8YQUJlqq12';
    $ok = password_verify($password, $hash) && $row !== false;

    $pdo->prepare('INSERT INTO login_attempts (username, ip, success) VALUES (?, ?, ?)')
        ->execute([$username, $ip, $ok ? 1 : 0]);

    if (!$ok) {
        audit('login_failed', 'user', $row['id'] ?? null, ['username' => $username], null);
        throw new ApiError(401, 'Wrong username or password.');
    }

    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
    }

    session_regenerate_id(true); // new session id after login
    $_SESSION['user_id'] = (int) $row['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    audit('login', 'user', (int) $row['id']);

    unset($row['password_hash']);
    return $row;
}

function logout(): void
{
    if (!empty($_SESSION['user_id'])) {
        audit('logout', 'user', (int) $_SESSION['user_id']);
    }
    $_SESSION = [];
    session_regenerate_id(true);
}
