<?php

namespace App\Support;

/** Canonical phone numbers: Bangladeshi mobiles become 8801XXXXXXXXX; other valid international numbers keep their digits. */
final class Phone
{
    /** @return string|null canonical digits, or null when the input is not a plausible phone number */
    public static function normalize(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $intl = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $d = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($raw, '00')) {
            $d = substr($d, 2);
        }
        if (preg_match('/^01[3-9]\d{8}$/', $d)) {
            return '88'.$d;
        }
        if (preg_match('/^8801[3-9]\d{8}$/', $d)) {
            return $d;
        }
        if ($intl && preg_match('/^[1-9]\d{7,14}$/', $d) && ! str_starts_with($d, '880')) {
            return $d;
        }

        return null;
    }

    /** Local display form for Bangladeshi numbers (01XXXXXXXXX); other numbers get a leading plus. */
    public static function display(string $norm): string
    {
        return preg_match('/^8801\d{9}$/', $norm) ? '0'.substr($norm, 3) : '+'.$norm;
    }

    public static function whatsappUrl(string $norm): string
    {
        return 'https://wa.me/'.$norm;
    }
}
