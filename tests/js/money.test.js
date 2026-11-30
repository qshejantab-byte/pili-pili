import { describe, expect, it } from 'vitest';
import { formatMoney, naturalCompare } from '../../resources/js/money';

describe('formatMoney', () => {
    it('formats whole amounts with the currency', () => {
        expect(formatMoney(1500, 'RWF', 'en')).toBe('1,500 RWF');
        expect(formatMoney(0)).toBe('0 RWF');
        expect(formatMoney(1500, 'RWF', 'fr').replace(/\s/g, ' ')).toBe('1 500 RWF');
    });

    it('never shows decimals or NaN', () => {
        expect(formatMoney(1499.6)).toBe('1,500 RWF');
        expect(formatMoney('abc')).toBe('0 RWF');
        expect(formatMoney(null)).toBe('0 RWF');
    });
});

describe('naturalCompare', () => {
    it('sorts table numbers naturally', () => {
        expect(['T10', 'T2', 'T1', 'Bar 3'].sort(naturalCompare)).toEqual(['Bar 3', 'T1', 'T2', 'T10']);
    });
});
