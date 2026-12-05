<?php
// Staff accounts (admin only).
declare(strict_types=1);

const MIN_PASSWORD_LENGTH = 10;

function list_users(): array
{
    $rows = db()->query('SELECT id, username, full_name, role, is_active, created_at FROM users ORDER BY is_active DESC, full_name')->fetchAll();
    foreach ($rows as &$r) {
        $r['is_active'] = (bool) $r['is_active'];
    }
    return $rows;
}

function v_password(mixed $value): string
{
    if (!is_string($value) || mb_strlen($value) < MIN_PASSWORD_LENGTH || strlen($value) > 72) {
        invalid('Password', 'Password must be ' . MIN_PASSWORD_LENGTH . ' to 72 characters long.');
    }
    return $value;
}

function create_user(array $in, ?array $actor): array
{
    $username = strtolower(v_str($in['username'] ?? null, 'Username', 3, 50));
    if (!preg_match('/^[a-z0-9._-]+$/', $username)) {
        invalid('Username', 'Username may contain only letters, numbers, dots, dashes and underscores.');
    }
    $fullName = v_str($in['full_name'] ?? null, 'Full name', 1, 100);
    $role = v_enum($in['role'] ?? null, 'Role', ['admin', 'cashier']);
    $password = v_password($in['password'] ?? null);

    try {
        db()->prepare('INSERT INTO users (username, full_name, password_hash, role) VALUES (?, ?, ?, ?)')
            ->execute([$username, $fullName, password_hash($password, PASSWORD_DEFAULT), $role]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new ApiError(409, 'That username is already taken.');
        }
        throw $e;
    }
    $id = (int) db()->lastInsertId();
    audit('user_created', 'user', $id, ['username' => $username, 'role' => $role], $actor['id'] ?? null);
    return ['id' => $id, 'username' => $username, 'full_name' => $fullName, 'role' => $role, 'is_active' => true];
}

function update_user(int $id, array $in, array $actor): array
{
    $stmt = db()->prepare('SELECT id, username, full_name, role, is_active FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $before = $stmt->fetch() ?: throw new ApiError(404, 'User not found.');

    $fullName = v_str($in['full_name'] ?? $before['full_name'], 'Full name', 1, 100);
    $role = v_enum($in['role'] ?? $before['role'], 'Role', ['admin', 'cashier']);
    $active = array_key_exists('is_active', $in) ? v_bool($in['is_active'], 'Active') : (bool) $before['is_active'];

    // Don't let the last admin lock everyone out.
    if ($before['role'] === 'admin' && ($role !== 'admin' || !$active)) {
        $admins = (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
        if ($admins <= 1) {
            throw new ApiError(409, 'You cannot remove or deactivate the last admin.');
        }
    }

    db()->prepare('UPDATE users SET full_name = ?, role = ?, is_active = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$fullName, $role, (int) $active, $id]);

    $details = ['full_name' => $fullName, 'role' => $role, 'is_active' => $active];
    if (!empty($in['password'])) {
        $password = v_password($in['password']);
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        $details['password'] = 'changed';
    }
    audit('user_updated', 'user', $id, $details);
    return ['id' => $id, 'username' => $before['username'], 'full_name' => $fullName, 'role' => $role, 'is_active' => $active];
}
