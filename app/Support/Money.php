<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact money handling for BDT-style 2-decimal currencies. Amounts are integer minor units (paisa);
 * decimal strings are parsed with a strict pattern (never via float) and formatted back from integers.
 */
final class Money
{
    /** Largest single amount accepted: BDT 99,999,999,999.99 (keeps every sum far below the 64-bit limit). */
    public const MAX_MINOR = 9_999_999_999_999;

    /** Parses "1234", "1,234.5" or "1234.50" into minor units. Rejects floats, negatives and more than 2 decimals. */
    public static function parse(string|int|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            throw new InvalidArgumentException('Amounts must be sent as decimal strings.');
        }
        $clean = str_replace(',', '', trim($value));
        if (! preg_match('/^(\d{1,14})(?:\.(\d{1,2}))?$/', $clean, $m)) {
            throw new InvalidArgumentException('Invalid amount.');
        }
        $minor = ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        if ($minor > self::MAX_MINOR) {
            throw new InvalidArgumentException('Amount is too large.');
        }

        return $minor;
    }

    /** Reads a value produced by format(), including negative balances ("-12.50"). */
    public static function parseSigned(string $value): int
    {
        return str_starts_with($value, '-') ? -self::parse(substr($value, 1)) : self::parse($value);
    }

    /** 123456 -> "1234.56". Handles negative values (for balances). */
    public static function format(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
