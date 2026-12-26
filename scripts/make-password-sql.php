<?php
// Makes the SQL line that sets a staff password directly in phpMyAdmin,
// for when cPanel Terminal is not available. Runs on your own computer; nothing is sent anywhere.
// Usage:  C:\xampp\php\php.exe scripts\make-password-sql.php
declare(strict_types=1);

echo "Username: ";
$username = strtolower(trim((string) fgets(STDIN)));
if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
    exit("Username must be 3-50 letters, numbers, dots, dashes or underscores.\n");
}

echo "New password (at least 10 characters, visible as you type): ";
$password = rtrim((string) fgets(STDIN), "\r\n");
echo "Type the same password again: ";
$again = rtrim((string) fgets(STDIN), "\r\n");

if ($password !== $again) {
    exit("The two passwords are different. Nothing was made; run it again.\n");
}
if (strlen($password) < 10 || strlen($password) > 72) {
    exit("Password must be 10 to 72 characters long.\n");
}

$hash = password_hash($password, PASSWORD_DEFAULT);
if (!password_verify($password, $hash)) {
    exit("Something went wrong making the hash. Run it again.\n");
}

echo "\nCopy the line below and run it in phpMyAdmin (SQL tab):\n\n";
echo "UPDATE users SET password_hash = '{$hash}', is_active = 1 WHERE username = '{$username}';\n\n";
echo "phpMyAdmin must say \"1 row affected\". \"0 rows\" means the username is not in the table.\n";
