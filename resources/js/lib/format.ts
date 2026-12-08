export type Locale = 'en' | 'bn';

export const BUSINESS_TZ = 'Asia/Dhaka';

const numberLocale = (l: Locale) => (l === 'bn' ? 'bn-BD' : 'en-BD');

export function formatNumber(value: number, locale: Locale): string {
    return new Intl.NumberFormat(numberLocale(locale)).format(value);
}

/** Timestamps are stored in UTC and always shown in Bangladesh time. */
export function formatDateTime(iso: string, locale: Locale): string {
    return new Intl.DateTimeFormat(numberLocale(locale), {
        timeZone: BUSINESS_TZ,
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    }).format(new Date(iso));
}

/** Money is held as integer minor units (paisa); never floats. */
export function formatMoneyMinor(minor: number, currency: string, locale: Locale): string {
    const major = Math.trunc(minor / 100);
    const fraction = Math.abs(minor % 100);
    const symbol = currency === 'BDT' ? '৳' : currency;
    const grouped = new Intl.NumberFormat(numberLocale(locale)).format(major);
    return `${symbol} ${grouped}${fraction ? '.' + String(fraction).padStart(2, '0') : ''}`;
}

export function localName(item: { name: string; name_bn?: string | null }, locale: Locale): string {
    return locale === 'bn' && item.name_bn ? item.name_bn : item.name;
}

/** "1250.5" -> 125050. Exact integer maths on the digits; never parseFloat. Returns null when invalid. */
export function parseMajorToMinor(input: string): number | null {
    const m = /^(\d{1,12})(?:\.(\d{1,2}))?$/.exec(input.trim().replace(/,/g, ''));
    if (!m) return null;
    return Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0') || '0');
}

export function minorToMajorString(minor: number | null | undefined): string {
    if (minor === null || minor === undefined) return '';
    const major = Math.trunc(minor / 100);
    const fraction = Math.abs(minor % 100);
    return fraction ? `${major}.${String(fraction).padStart(2, '0')}` : String(major);
}

const FALLBACK_ZONES = ['Asia/Dhaka', 'Asia/Kolkata', 'Asia/Dubai', 'Asia/Riyadh', 'Asia/Kuala_Lumpur', 'Europe/London', 'America/New_York', 'UTC'];

/** IANA zones the browser knows, with Bangladesh first. */
export function timezones(): string[] {
    const all = (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf?.('timeZone');
    const list = all && all.length ? all : FALLBACK_ZONES;
    return ['Asia/Dhaka', ...list.filter((z) => z !== 'Asia/Dhaka')];
}
