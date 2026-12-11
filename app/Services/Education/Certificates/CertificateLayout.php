<?php

namespace App\Services\Education\Certificates;

/**
 * Field map of the locked master certificate (LSIT-010F-02).
 * Coordinates are PDF points on the original A4 landscape page (841.9 x 595.3 pt), origin at the TOP-LEFT corner,
 * y is the text BASELINE measured downward. They were read from the original PDF content stream (Tm operators),
 * not from screenshots. Colours are CMYK (0-100) exactly as in the original file.
 */
class CertificateLayout
{
    public const PAGE = [841.9, 595.3];

    public static function default(): array
    {
        $black = [0, 0, 0, 100];

        return [
            'page' => ['width' => 841.9, 'height' => 595.3, 'orientation' => 'L'],
            'fields' => [
                'verify' => ['label' => 'Verification code', 'x' => 62.9995, 'y' => 68.7326, 'max_width' => 190, 'max_height' => 22, 'font' => 'robotob', 'size' => 16.3106, 'min_size' => 11, 'weight' => 'bold', 'spacing' => 0, 'align' => 'L', 'color' => $black, 'prefix' => 'VERIFY: ', 'overflow' => 'shrink'],
                'issue' => ['label' => 'Issue date', 'x' => 629.9995, 'y' => 68.7326, 'max_width' => 156, 'max_height' => 22, 'font' => 'robotob', 'size' => 16.3106, 'min_size' => 11, 'weight' => 'bold', 'spacing' => 0, 'align' => 'L', 'color' => $black, 'prefix' => 'ISSUE: ', 'format' => 'DD-MM-YYYY', 'overflow' => 'shrink'],
                'name' => ['label' => 'Student full name', 'x' => 421.0, 'y' => 272.676, 'max_width' => 336, 'max_height' => 34, 'font' => 'robotomedium', 'size' => 24.6033, 'min_size' => 14, 'weight' => 'medium', 'spacing' => 3.94, 'align' => 'C', 'color' => [63.8, 54.3, 54.6, 55.9], 'uppercase' => true, 'overflow' => 'block'],
                'course' => ['label' => 'Course name and duration', 'x' => 421.0, 'y' => 327.83, 'max_width' => 640, 'max_height' => 24, 'font' => 'tinos', 'bold_font' => 'tinosb', 'size' => 16, 'min_size' => 11, 'weight' => 'bold name', 'spacing' => 0, 'align' => 'C', 'color' => $black, 'overflow' => 'shrink'],
                'father' => ['label' => "Father's name", 'x' => 421.4738, 'y' => 356.7329, 'max_width' => 330, 'max_height' => 22, 'font' => 'tinos', 'size' => 16, 'min_size' => 11, 'weight' => 'regular', 'spacing' => 0, 'align' => 'L', 'color' => $black, 'overflow' => 'shrink'],
                'mother' => ['label' => "Mother's name", 'x' => 427.701, 'y' => 375.9329, 'max_width' => 324, 'max_height' => 22, 'font' => 'tinos', 'size' => 16, 'min_size' => 11, 'weight' => 'regular', 'spacing' => 0, 'align' => 'L', 'color' => $black, 'overflow' => 'shrink'],
                'dob' => ['label' => 'Date of birth', 'x' => 415.1122, 'y' => 395.1329, 'max_width' => 200, 'max_height' => 22, 'font' => 'tinos', 'size' => 16, 'min_size' => 11, 'weight' => 'regular', 'spacing' => 0, 'align' => 'L', 'color' => $black, 'format' => 'DD/MM/YYYY', 'overflow' => 'shrink'],
            ],
            // QR: blank area below the ISSUE date (top-right of the white card); 62 pt = about 21.9 mm, quiet zone 6 pt white.
            'qr' => ['x' => 712.0, 'y' => 84.0, 'size' => 62.0, 'quiet' => 6.0, 'ecc' => 'Q'],
        ];
    }
}
