<?php
// Harmless Git-deploy probe. Lists the files in THIS folder so we can see what the deploy did.
// Shows only file names, sizes and times. Remove this folder after the test.
if (($_GET['t'] ?? '') !== 'lsit-probe-7421') { http_response_code(404); exit('Not found'); }
header('Content-Type: text/plain; charset=utf-8');
echo "Probe folder: " . basename(__DIR__) . "\nPHP " . PHP_VERSION . "\nTime (UTC): " . gmdate('c') . "\n\n";
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
$rows = [];
foreach ($it as $f) { $rows[] = substr($f->getPathname(), strlen(__DIR__) + 1) . ($f->isDir() ? '/' : '  (' . $f->getSize() . ' bytes)'); }
sort($rows);
echo implode("\n", $rows ?: ['(empty)']) . "\n\n";
echo "Marker you created by hand: KEEP-ME.txt is " . (is_file(__DIR__ . '/KEEP-ME.txt') ? 'STILL HERE (deploy kept it)' : 'MISSING (deploy removed it)') . "\n";
echo "Marker folder: keep-folder/ is " . (is_dir(__DIR__ . '/keep-folder') ? 'STILL HERE' : 'MISSING') . "\n";
echo "Version file says: " . trim((string) @file_get_contents(__DIR__ . '/VERSION.txt')) . "\n";
