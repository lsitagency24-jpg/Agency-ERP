<?php
// Converts the bundled TrueType fonts into TCPDF font definitions (subset embedding at render time).
// Run once: php scripts/certificate/build_fonts.php
require __DIR__.'/../../vendor/autoload.php';
$out = __DIR__.'/../../resources/certificate/tcpdf-fonts/';
@mkdir($out, 0775, true);
define('K_PATH_FONTS', $out);
class_exists('TCPDF');
foreach (['Tinos-Regular', 'Tinos-Bold', 'Roboto-Medium', 'Roboto-Bold'] as $f) {
    $name = TCPDF_FONTS::addTTFfont(__DIR__.'/../../resources/certificate/fonts/'.$f.'.ttf', 'TrueTypeUnicode', '', 96, $out);
    echo $f.' => '.$name."\n";
}
