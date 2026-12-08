import { describe, expect, it } from 'vitest';
import { bn, en, translate } from '../../resources/js/i18n';

describe('translations', () => {
    it('English and Bangla have exactly the same keys', () => {
        const a = Object.keys(en).sort();
        const b = Object.keys(bn).sort();
        expect(b).toEqual(a);
    });

    it('no Bangla value is empty', () => {
        for (const [k, v] of Object.entries(bn)) expect(v.trim(), k).not.toBe('');
    });

    it('placeholders match between languages', () => {
        const names = (s: string) => (s.match(/\{\w+\}/g) ?? []).sort();
        for (const k of Object.keys(en) as (keyof typeof en)[]) expect(names(bn[k]), k).toEqual(names(en[k]));
    });

    it('interpolates parameters', () => {
        expect(translate('en', 'common.pageOf', { page: 2, total: 5 })).toBe('Page 2 of 5');
    });
});
