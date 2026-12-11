<?php

namespace App\Services\Education\Certificates;

use App\Exceptions\RuleViolation;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * Renders one certificate: the locked master PDF (original artwork, sample text removed) is imported as a page
 * template and ONLY the mapped student fields and the QR code are drawn over it. Same code for preview and final PDF.
 */
class CertificatePdf
{
    public function __construct()
    {
        if (! defined('K_PATH_FONTS')) {
            define('K_PATH_FONTS', resource_path('certificate/tcpdf-fonts').'/');
        }
        if (! defined('K_TCPDF_EXTERNAL_CONFIG')) {
            define('K_TCPDF_EXTERNAL_CONFIG', true);
            define('K_PATH_MAIN', resource_path('certificate').'/');
            define('K_PATH_URL', '');
            define('K_PATH_CACHE', sys_get_temp_dir().'/');
            define('K_PATH_IMAGES', resource_path('certificate').'/');
            define('K_BLANK_IMAGE', resource_path('certificate').'/');
            define('PDF_PAGE_FORMAT', 'A4');
            define('PDF_PAGE_ORIENTATION', 'L');
            define('PDF_CREATOR', 'LSIT Business OS');
            define('PDF_AUTHOR', 'LSIT Business OS');
            define('PDF_UNIT', 'pt');
            define('PDF_MARGIN_HEADER', 0);
            define('PDF_MARGIN_FOOTER', 0);
            define('PDF_MARGIN_TOP', 0);
            define('PDF_MARGIN_BOTTOM', 0);
            define('PDF_MARGIN_LEFT', 0);
            define('PDF_MARGIN_RIGHT', 0);
            define('PDF_FONT_NAME_MAIN', 'helvetica');
            define('PDF_FONT_SIZE_MAIN', 10);
            define('PDF_FONT_NAME_DATA', 'helvetica');
            define('PDF_FONT_SIZE_DATA', 8);
            define('PDF_FONT_MONOSPACED', 'courier');
            define('PDF_IMAGE_SCALE_RATIO', 1.25);
            define('HEAD_MAGNIFICATION', 1.1);
            define('K_CELL_HEIGHT_RATIO', 1.25);
            define('K_TITLE_MAGNIFICATION', 1.3);
            define('K_SMALL_RATIO', 2 / 3);
            define('K_THAI_TOPCHARS', true);
            define('K_TCPDF_CALLS_IN_HTML', false);
            define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
            define('K_TIMEZONE', 'Asia/Dhaka');
        }
    }

    /**
     * @param  array  $d  name, course, duration, father, mother, dob (Y-m-d), issue_date (Y-m-d), code (null for a preview), qr_url (null for a preview)
     * @return array{pdf: string, warnings: array, fitted: array}
     */
    public function render(string $masterPath, array $layout, array $d, bool $preview = false): array
    {
        if (! is_file($masterPath)) {
            throw new RuleViolation('template_missing', 'The certificate template file is missing.', 500);
        }
        [$w, $h] = [$layout['page']['width'], $layout['page']['height']];
        $pdf = new Fpdi($layout['page']['orientation'], 'pt', [$w, $h], true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0, true);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setCompression(true);
        $pdf->SetCreator('LSIT Business OS');
        $pdf->SetAuthor('Life Support IT Institute');
        $pdf->SetTitle($preview ? 'Certificate preview (not issued)' : 'Certificate '.($d['code'] ?? ''));
        $pdf->SetSubject('Certificate of Achievement');
        $pdf->setSourceFile($masterPath);
        $tpl = $pdf->importPage(1);
        $pdf->AddPage($layout['page']['orientation'], [$w, $h]);
        $pdf->useTemplate($tpl, 0, 0, $w, $h, false);

        $warnings = [];
        $fitted = [];
        $f = $layout['fields'];
        $name = (string) $d['name'];
        $name = ($f['name']['uppercase'] ?? false) ? mb_strtoupper($name) : $name;

        $this->field($pdf, $f['verify'], ($f['verify']['prefix']).($preview ? 'DRAFT' : (string) $d['code']), 'verify', $warnings, $fitted);
        $this->field($pdf, $f['issue'], ($f['issue']['prefix']).CertificateFormat::issueDate($d['issue_date']), 'issue', $warnings, $fitted);
        $this->field($pdf, $f['name'], $name, 'name', $warnings, $fitted);
        $this->course($pdf, $f['course'], (string) $d['course'], (string) $d['duration'], $warnings, $fitted);
        $this->field($pdf, $f['father'], (string) $d['father'], 'father', $warnings, $fitted);
        $this->field($pdf, $f['mother'], (string) $d['mother'], 'mother', $warnings, $fitted);
        $this->field($pdf, $f['dob'], CertificateFormat::birthDate($d['dob']), 'dob', $warnings, $fitted);

        if ($preview) {
            $this->previewMark($pdf, $w, $h);
        } else {
            $this->qr($pdf, $layout['qr'], (string) $d['qr_url']);
        }

        return ['pdf' => $pdf->Output('certificate.pdf', 'S'), 'warnings' => $warnings, 'fitted' => $fitted];
    }

    private function color(Fpdi $pdf, array $c): void
    {
        $pdf->SetTextColor($c[0], $c[1], $c[2], $c[3]);
    }

    private function width(Fpdi $pdf, string $font, float $size, string $text, float $spacing): float
    {
        return $pdf->GetStringWidth($text, $font, '', $size, false) + $spacing * max(0, mb_strlen($text) - 1);
    }

    /** One text line at a baseline position. Shrinks within the approved limits; never clips or abbreviates. */
    private function field(Fpdi $pdf, array $cfg, string $text, string $key, array &$warnings, array &$fitted): void
    {
        $size = (float) $cfg['size'];
        $sp = (float) $cfg['spacing'];
        while ($this->width($pdf, $cfg['font'], $size, $text, $sp) > $cfg['max_width'] && $size > $cfg['min_size']) {
            $size -= 0.25;
            $sp = (float) $cfg['spacing'] * ($size / (float) $cfg['size']);
        }
        $wd = $this->width($pdf, $cfg['font'], $size, $text, $sp);
        if ($wd > $cfg['max_width'] + 0.01) {
            $warnings[] = $key.'_too_long';
        }
        $fitted[$key] = round($size, 2);
        $x = $cfg['align'] === 'C' ? $cfg['x'] - $wd / 2 : ($cfg['align'] === 'R' ? $cfg['x'] - $wd : $cfg['x']);
        $this->color($pdf, $cfg['color']);
        $pdf->setFontSpacing($sp);
        $this->draw($pdf, $cfg['font'], $size, $x, (float) $cfg['y'], $text);
        $pdf->setFontSpacing(0);
    }

    private function draw(Fpdi $pdf, string $font, float $size, float $x, float $baseline, string $text): void
    {
        $pdf->SetFont($font, '', $size, '', false);
        $ascent = $pdf->getFontAscent($font, '', $size);
        $pdf->SetXY($x, $baseline - $ascent);
        $pdf->Cell(0, 0, $text, 0, 0, 'L', false, '', 0, false, 'T', 'T');
    }

    /** Width of a run drawn word by word with letter spacing (the original adds 0.06 em per letter and removes it again on spaces). */
    private function run(Fpdi $pdf, string $font, float $size, string $text, float $ls): float
    {
        $sp = $pdf->GetStringWidth(' ', $font, '', $size, false);
        $w = 0.0;
        foreach (explode(' ', $text) as $i => $word) {
            $w += ($i ? $sp : 0) + ($word === '' ? 0 : $pdf->GetStringWidth($word, $font, '', $size, false) + $ls * mb_strlen($word));
        }

        return $w;
    }

    private function drawRun(Fpdi $pdf, string $font, float $size, float $x, float $baseline, string $text, float $ls): float
    {
        $sp = $pdf->GetStringWidth(' ', $font, '', $size, false);
        foreach (explode(' ', $text) as $i => $word) {
            $x += $i ? $sp : 0;
            if ($word === '') {
                continue;
            }
            $pdf->setFontSpacing($ls);
            $this->draw($pdf, $font, $size, $x, $baseline, $word);
            $pdf->setFontSpacing(0);
            $x += $pdf->GetStringWidth($word, $font, '', $size, false) + $ls * mb_strlen($word);
        }

        return $x;
    }

    /** Line 2 of the achievement statement: “Course” (bold) (Duration) Course Certification. centred as on the original. */
    private function course(Fpdi $pdf, array $cfg, string $course, string $duration, array &$warnings, array &$fitted): void
    {
        $a = '“'.$course.'”';
        $b = ' ('.$duration.') Course Certification.';
        $size = (float) $cfg['size'];
        $ls = fn (float $s) => 0.06 * $s;
        $total = fn (float $s) => $this->run($pdf, $cfg['bold_font'], $s, $a, $ls($s)) + $this->run($pdf, $cfg['font'], $s, $b, $ls($s));
        while ($total($size) > $cfg['max_width'] && $size > $cfg['min_size']) {
            $size -= 0.25;
        }
        if ($total($size) > $cfg['max_width'] + 0.01) {
            $warnings[] = 'course_too_long';
        }
        $fitted['course'] = round($size, 2);
        $x = $cfg['x'] - $total($size) / 2;
        $this->color($pdf, $cfg['color']);
        $x = $this->drawRun($pdf, $cfg['bold_font'], $size, $x, (float) $cfg['y'], $a, $ls($size));
        $this->drawRun($pdf, $cfg['font'], $size, $x + $pdf->GetStringWidth(' ', $cfg['font'], '', $size, false) * 0, (float) $cfg['y'], $b, $ls($size));
    }

    /** Real, vector, scannable QR code on a white quiet zone. The URL carries only the public random token. */
    private function qr(Fpdi $pdf, array $q, string $url): void
    {
        $pad = (float) $q['quiet'];
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect($q['x'] - $pad, $q['y'] - $pad, $q['size'] + 2 * $pad, $q['size'] + 2 * $pad, 'F');
        $style = ['border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => [255, 255, 255], 'module_width' => 1, 'module_height' => 1];
        $pdf->write2DBarcode($url, 'QRCODE,'.($q['ecc'] ?? 'Q'), $q['x'], $q['y'], $q['size'], $q['size'], $style, 'N');
    }

    private function previewMark(Fpdi $pdf, float $w, float $h): void
    {
        $pdf->SetAlpha(0.22);
        $pdf->SetTextColor(200, 0, 0);
        $pdf->SetFont('robotob', '', 44, '', false);
        $pdf->StartTransform();
        $pdf->Rotate(24, $w / 2, $h / 2);
        $pdf->SetXY($w / 2 - 300, $h / 2 - 22);
        $pdf->Cell(600, 44, 'PREVIEW - NOT AN ISSUED CERTIFICATE', 0, 0, 'C');
        $pdf->StopTransform();
        $pdf->SetAlpha(1);
    }
}
