import { describe, expect, it } from 'vitest';
import { minorToMajorString, parseMajorToMinor, timezones } from '../../resources/js/lib/format';

describe('money input', () => {
    it('parses whole and fractional amounts to integer minor units without floats', () => {
        expect(parseMajorToMinor('3000')).toBe(300000);
        expect(parseMajorToMinor('3,000')).toBe(300000);
        expect(parseMajorToMinor('3000.5')).toBe(300050);
        expect(parseMajorToMinor('0.07')).toBe(7);
        expect(parseMajorToMinor('1234567.89')).toBe(123456789);
    });
    it('rejects invalid input', () => {
        for (const bad of ['', 'abc', '-5', '1.234', '1e3', '12.', '.5', '3000 BDT']) expect(parseMajorToMinor(bad), bad).toBeNull();
    });
    it('round-trips', () => {
        for (const m of [0, 7, 100, 300000, 300050, 123456789]) expect(parseMajorToMinor(minorToMajorString(m))).toBe(m);
        expect(minorToMajorString(null)).toBe('');
    });
    it('lists Dhaka first', () => {
        expect(timezones()[0]).toBe('Asia/Dhaka');
    });
});
