<?php
// Loaded first by every request. Sets up config, errors, database and the library functions.
declare(strict_types=1);

$configFile = getenv('POS_CONFIG_FILE') ?: __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Server is not configured yet (missing app/config.php).']);
    exit;
}
$GLOBALS['POS_CONFIG'] = require $configFile;

/** Read a config value, e.g. config('db.host'). */
function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['POS_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

date_default_timezone_set((string) config('timezone', 'Asia/Colombo'));

// Errors go to the log file, never to the browser.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$logFile = (string) config('log_file', __DIR__ . '/logs/app.log');
if (!is_dir(dirname($logFile))) {
    @mkdir(dirname($logFile), 0750, true);
}
ini_set('error_log', $logFile);

/** The single shared database connection. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            config('db.host'),
            (int) config('db.port', 3306),
            config('db.name')
        );
        $pdo = new PDO($dsn, (string) config('db.user'), (string) config('db.pass'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // real prepared statements
        ]);
        // Keep MySQL's clock in the shop's time zone so dates in reports match.
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
    }
    return $pdo;
}

/** Run $fn inside a database transaction; everything is undone if it throws. */
function transaction(callable $fn): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/validate.php';
require __DIR__ . '/lib/audit.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/settings.php';
require __DIR__ . '/lib/pricing.php';
require __DIR__ . '/lib/stock.php';
require __DIR__ . '/lib/documents.php';
require __DIR__ . '/lib/customers.php';
require __DIR__ . '/lib/expenses.php';
require __DIR__ . '/lib/sheet_import.php';   // Excel/CSV import of expenses and stock
require __DIR__ . '/lib/reports.php';
require __DIR__ . '/lib/users.php';
require __DIR__ . '/lib/import.php';         // CSV import of old invoices and quotations
