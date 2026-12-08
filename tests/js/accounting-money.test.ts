import { describe, expect, it } from 'vitest';
import { groupMoney, minorToString, sumMinor, toMinor } from '../../resources/js/lib/money';

describe('accounting money helpers (exact, no floats)', () => {
    it('parses decimal strings to integer minor units', () => {
        expect(toMinor('1234.5')).toBe(123450n);
        expect(toMinor('0.07')).toBe(7n);
        expect(toMinor('1,000')).toBe(100000n);
        expect(toMinor('')).toBe(0n);
    });
    it('rejects invalid amounts', () => {
        for (const bad of ['-5', '1.234', 'abc', '1e3', '12345678901234567']) expect(toMinor(bad)).toBeNull();
    });
    it('never loses precision on large values', () => {
        expect(minorToString(toMinor('99999999999999.99')!)).toBe('99999999999999.99');
        expect(sumMinor(['0.1', '0.2'])).toBe(30n);
    });
    it('formats with digit grouping and sign', () => {
        expect(groupMoney('1234567.5')).toBe('1,234,567.50');
        expect(groupMoney('-1000.00')).toBe('-1,000.00');
        expect(minorToString(-5n)).toBe('-0.05');
    });
});
