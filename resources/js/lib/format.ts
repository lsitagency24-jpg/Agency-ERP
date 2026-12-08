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
