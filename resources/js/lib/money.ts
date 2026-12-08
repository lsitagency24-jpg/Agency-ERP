/**
 * Exact decimal-string money helpers for accounting screens. The server is authoritative; these only
 * format server strings and give a live (non-authoritative) debit/credit difference using BigInt, never floats.
 */

/** "1234.5" -> 123450n, or null when it is not a valid non-negative amount with at most 2 decimals. */
export function toMinor(input: string): bigint | null {
    const clean = input.trim().replace(/,/g, '');
    if (clean === '') return 0n;
    const m = /^(\d{1,14})(?:\.(\d{1,2}))?$/.exec(clean);
    if (!m) return null;
    return BigInt(m[1]) * 100n + BigInt((m[2] ?? '').padEnd(2, '0') || '0');
}

export function minorToString(minor: bigint): string {
    const neg = minor < 0n;
    const abs = neg ? -minor : minor;
    return `${neg ? '-' : ''}${abs / 100n}.${String(abs % 100n).padStart(2, '0')}`;
}

/** "-1234567.5" / "1234567.50" -> "-1,234,567.50" (digit grouping on the string, no number conversion). */
export function groupMoney(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') return '';
    const m = /^(-?)(\d+)(?:\.(\d+))?$/.exec(value);
    if (!m) return value;
    return `${m[1]}${m[2].replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${(m[3] ?? '').padEnd(2, '0')}`;
}

export function sumMinor(values: string[]): bigint | null {
    let total = 0n;
    for (const v of values) {
        const n = toMinor(v);
        if (n === null) return null;
        total += n;
    }
    return total;
}

export const todayDhaka = (): string => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dhaka' }).format(new Date());
