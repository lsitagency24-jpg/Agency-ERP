<?php
// Harmless path probe: prints folder locations and whether a few files EXIST. It never reads file contents.
if (($_GET['t'] ?? '') !== 'lsit-probe-7421') { http_response_code(404); exit('Not found'); }
header('Content-Type: text/plain; charset=utf-8');
$here = __DIR__;
$site = dirname($here, 2);           // folder that contains public_html
$home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '(unknown)');
$yes = fn ($p) => (file_exists($p) ? 'YES' : 'no');
echo "PROBE v2  " . gmdate('c') . "\nPHP " . PHP_VERSION . "   binary: " . PHP_BINARY . "\n\n";
echo "This folder:        $here\n";
echo "public_html is:     " . dirname($here) . "\n";
echo "Site folder:        $site\n";
echo "HOME:               $home\n";
echo "open_basedir:       " . (ini_get('open_basedir') ?: '(none)') . "\n\n";
echo "Exists? (names only, nothing is read)\n";
foreach ([
  "$site/lsit-data", "$site/lsit-data/.env",
  "$home/lsit-business-os", "$home/lsit-business-os/.env", "$home/lsit-business-os/artisan",
  "$home/wp-old-plush-20261208", dirname($site) . "/lsit-business-os", dirname($site) . "/lsit-business-os/.env",
] as $p) { printf("  %-3s %s\n", $yes($p), $p); }
echo "\nFolders inside the site folder: " . implode(', ', array_values(array_diff(@scandir($site) ?: [], ['.', '..']))) . "\n";
echo "Folders in HOME: " . implode(', ', array_values(array_diff(@scandir($home) ?: [], ['.', '..']))) . "\n";
