<?php
// Fixes the page "prefetch" files after a Windows build.
// The browser asks for e.g.  invoices/new/__next.!KHBvcyk.invoices.new.__PAGE__.txt
// but Next.js on Windows writes invoices/new/__next.!KHBvcyk/invoices/new/__PAGE__.txt
// (nested folders, a Next.js bug with Windows "\" paths). Without this fix those requests give 404.
// This moves each such file to the flat name and removes the empty folders.
// Usage: php scripts/fix-prefetch-files.php <build output folder>
declare(strict_types=1);

$outDir = $argv[1] ?? '';
if ($outDir === '' || !is_dir($outDir)) {
    fwrite(STDERR, "Usage: php fix-prefetch-files.php <build output folder>\n");
    exit(1);
}

// Find every folder named __next.something (collect first, then change).
$folders = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($it as $item) {
    if ($item->isDir() && str_starts_with($item->getFilename(), '__next.')) {
        $folders[] = $item->getPathname();
    }
}

$moved = 0;
foreach ($folders as $folder) {
    $parent = dirname($folder);
    $prefix = basename($folder);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1));
        $target = $parent . DIRECTORY_SEPARATOR . $prefix . '.' . str_replace('/', '.', $relative);
        if (!rename($file->getPathname(), $target)) {
            fwrite(STDERR, "Could not move {$file->getPathname()}\n");
            exit(1);
        }
        $moved++;
    }
    // Remove the now-empty folders, deepest first.
    $dirs = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($dirs as $dir) {
        if ($dir->isDir()) {
            rmdir($dir->getPathname());
        }
    }
    rmdir($folder);
}

echo "Prefetch files: {$moved} renamed for the live server.\n";
