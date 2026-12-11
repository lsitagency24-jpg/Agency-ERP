<?php

namespace App\Services\Education\Certificates;

use Carbon\CarbonImmutable;

/** Display formats of the original certificate (kept in one place so preview, PDF and register agree). */
class CertificateFormat
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = [2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty', 6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety'];

    public static function issueDate(string $ymd): string
    {
        return CarbonImmutable::parse($ymd)->format('d-m-Y');
    }

    public static function birthDate(string $ymd): string
    {
        return CarbonImmutable::parse($ymd)->format('d/m/Y');
    }

    public static function words(int $n): string
    {
        if ($n < 1 || $n > 99) {
            return (string) $n;
        }
        if ($n < 20) {
            return self::ONES[$n];
        }

        return self::TENS[intdiv($n, 10)].($n % 10 ? ' '.self::ONES[$n % 10] : '');
    }

    /** "Three Month", "One Year", "Twelve Week" as on the original. Null when the course has no configured duration. */
    public static function duration(?int $value, ?string $unit): ?string
    {
        if (! $value || ! $unit || ! in_array($unit, ['days', 'weeks', 'months', 'hours'], true)) {
            return null;
        }
        if ($unit === 'months' && $value % 12 === 0) {
            return self::words(intdiv($value, 12)).' Year';
        }

        return self::words($value).' '.ucfirst(rtrim($unit, 's'));
    }

    /** The certificate font set supports Latin text only; complex scripts (Bangla) are not shaped by the PDF engine. */
    public static function isSupportedName(string $s): bool
    {
        return $s !== '' && (bool) preg_match('/^[\p{Latin}\p{M}\p{N}\s.\'’\-,()\/&]+$/u', $s);
    }
}
