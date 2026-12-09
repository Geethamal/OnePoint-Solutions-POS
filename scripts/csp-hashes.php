<?php
// Locks down which inline scripts the live site may run.
//
// Next.js puts a few small <script> blocks directly into each page. Instead of allowing ANY inline
// script ('unsafe-inline'), this takes a SHA-256 fingerprint of each one in the built site and lists
// exactly those in the Content-Security-Policy. The browser then refuses any other inline script,
// including one an attacker might manage to inject.
//
// Run by build-deploy.ps1 after `npm run build`:  php scripts/csp-hashes.php frontend/out
// It edits out/.htaccess, replacing the __SCRIPT_HASHES__ placeholder. It stops the build if anything
// would not be covered by the fingerprints (inline event handlers such as onclick="...", javascript: links).
declare(strict_types=1);

$out = rtrim($argv[1] ?? '', '/\\');
$htaccess = "$out/.htaccess";
if ($out === '' || !is_file($htaccess)) {
    fwrite(STDERR, "Usage: php csp-hashes.php <build folder containing .htaccess>\n");
    exit(1);
}

$hashes = [];
$pages = 0;
$problems = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (strtolower($file->getExtension()) !== 'html') {
        continue;
    }
    $pages++;
    $html = file_get_contents($file->getPathname());
    $name = substr($file->getPathname(), strlen($out) + 1);

    preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $scripts, PREG_SET_ORDER);
    foreach ($scripts as [, $attrs, $body]) {
        if (preg_match('#\bsrc\s*=#i', $attrs)) {
            continue; // a file from this site: allowed by 'self'
        }
        if (preg_match('#\btype\s*=\s*["\']?application/(ld\+)?json#i', $attrs)) {
            continue; // data, never run as code
        }
        if ($body === '') {
            continue;
        }
        $hashes["'sha256-" . base64_encode(hash('sha256', $body, true)) . "'"] = true;
    }

    // Fingerprints cannot cover these, so they must not appear at all.
    if (preg_match('#<[a-z][^>]*\son[a-z]+\s*=#i', $html)) {
        $problems[] = "$name has an inline event handler (on...=)";
    }
    if (preg_match('#(href|src|action)\s*=\s*["\']?\s*javascript:#i', $html)) {
        $problems[] = "$name has a javascript: link";
    }
}

if ($pages === 0) {
    $problems[] = 'no pages found - was the website built?';
}
$config = file_get_contents($htaccess);
if (substr_count($config, '__SCRIPT_HASHES__') !== 1) {
    $problems[] = '.htaccess must contain __SCRIPT_HASHES__ exactly once';
}
if (preg_match("#script-src[^;\"]*'unsafe-inline'#", $config)) {
    $problems[] = ".htaccess still allows 'unsafe-inline' for scripts";
}
if ($problems) {
    fwrite(STDERR, "CSP check failed:\n  - " . implode("\n  - ", $problems) . "\n");
    exit(1);
}

ksort($hashes);
file_put_contents($htaccess, str_replace('__SCRIPT_HASHES__', implode(' ', array_keys($hashes)), $config));
echo 'CSP: ' . count($hashes) . " inline scripts fingerprinted across $pages pages.\n";
