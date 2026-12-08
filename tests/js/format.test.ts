import { describe, expect, it } from 'vitest';
import { formatDateTime, formatMoneyMinor, localName } from '../../resources/js/lib/format';

describe('formatters', () => {
    it('shows BDT 3,000 from integer minor units without floats', () => {
        expect(formatMoneyMinor(300000, 'BDT', 'en')).toBe('৳ 3,000');
        expect(formatMoneyMinor(300050, 'BDT', 'en')).toBe('৳ 3,000.50');
    });

    it('renders UTC timestamps in Asia/Dhaka (UTC+6)', () => {
        const text = formatDateTime('2026-01-01T18:30:00Z', 'en'); // 00:30 next day in Dhaka
        expect(text).toMatch(/Jan/);
        expect(text).toMatch(/02/);
    });

    it('prefers the Bangla name when the locale is bn and a name exists', () => {
        expect(localName({ name: 'A', name_bn: 'ক' }, 'bn')).toBe('ক');
        expect(localName({ name: 'A', name_bn: null }, 'bn')).toBe('A');
        expect(localName({ name: 'A', name_bn: 'ক' }, 'en')).toBe('A');
    });
});
