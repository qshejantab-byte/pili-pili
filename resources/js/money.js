/** Whole-number amounts (RWF has no cents), formatted for the current language: 1 500 RWF / 1,500 RWF. */
export function formatMoney(amount, currency = 'RWF', locale = 'en') {
    const n = Number.isFinite(Number(amount)) ? Math.round(Number(amount)) : 0;
    return `${new Intl.NumberFormat(locale === 'fr' ? 'fr-FR' : 'en-US', { maximumFractionDigits: 0 }).format(n)} ${currency}`;
}

/** Natural order for table names: T2 before T10. */
export const naturalCompare = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }).compare;
