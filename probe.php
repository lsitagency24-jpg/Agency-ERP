<?php
// Harmless path probe v3: prints folder locations and whether files EXIST. Never prints secrets.
if (($_GET['t'] ?? '') !== 'lsit-probe-7421') { http_response_code(404); exit('Not found'); }
header('Content-Type: text/plain; charset=utf-8');
$site = dirname(__DIR__, 2);
$home = dirname($site, 2);   // /home/<user>
$yes = fn ($p) => (file_exists($p) ? 'YES' : 'no');
echo "PROBE v3  " . gmdate('c') . "\nHome guess: $home\n\nExists? (names only)\n";
foreach (["$home/lsit-business-os", "$home/lsit-business-os/.env", "$home/lsit-business-os/artisan", "$home/lsit-business-os/storage/app/private",
          "$home/wp-old-plush-20261208", "$site/lsit-data", "$site/lsit-data/.env", "$site/public_html/index.php"] as $p) { printf("  %-3s %s\n", $yes($p), $p); }
echo "\nFolders in $home: " . implode(', ', array_values(array_diff(@scandir($home) ?: ['(cannot list)'], ['.', '..']))) . "\n";
echo "Folders in $site/lsit-data: " . implode(', ', array_values(array_diff(@scandir("$site/lsit-data") ?: ['(cannot list)'], ['.', '..']))) . "\n";
echo "\nLines of public_html/index.php that mention a path (no secrets live in this file):\n";
foreach (@file("$site/public_html/index.php") ?: [] as $l) { if (preg_match('/(require|include|lsit|__DIR__|base)/i', $l)) echo '  ' . trim($l) . "\n"; }
