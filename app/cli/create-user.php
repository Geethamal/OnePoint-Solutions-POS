<?php
// Create a staff account from the command line (use this once to create the first admin).
// Usage:  php app/cli/create-user.php <username> <admin|cashier>
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
require __DIR__ . '/../bootstrap.php';

[$script, $username, $role] = $argv + [null, null, 'admin'];
if (!$username) {
    exit("Usage: php app/cli/create-user.php <username> <admin|cashier>\n");
}

echo "Full name: ";
$fullName = trim((string) fgets(STDIN));
echo "Password (at least " . MIN_PASSWORD_LENGTH . " characters, will be visible as you type): ";
$password = rtrim((string) fgets(STDIN), "\r\n");

try {
    $user = create_user(['username' => $username, 'full_name' => $fullName, 'role' => $role, 'password' => $password], null);
    echo "Created {$user['role']} account '{$user['username']}'.\n";
} catch (ApiError $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
