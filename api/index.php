<?php
// The only PHP file in the public web folder. All the real code lives outside it.
declare(strict_types=1);

$appDirs = [
    __DIR__ . '/../app',            // local development: project/app
    dirname(__DIR__, 2) . '/pos-app', // cPanel: ~/public_html/api -> ~/pos-app
];
foreach ($appDirs as $dir) {
    if (is_file($dir . '/bootstrap.php')) {
        require $dir . '/bootstrap.php';
        require $dir . '/router.php';
        handle_request();
    }
}
http_response_code(500);
header('Content-Type: application/json');
echo '{"error":"Server is not set up correctly."}';
