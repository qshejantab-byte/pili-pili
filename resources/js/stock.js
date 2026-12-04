/**
 * Exact stock quantities on screen (phase 8). The server does the real arithmetic (App\Support\Qty); this only
 * previews a count difference, without floating point: "9,5" kg → 9 500 000n millionths of a kg.
 */
const SCALE = 1_000_000n;

/** Text ("2.5" or "2,5") → BigInt millionths, or null when it is not a number. */
export function toMicro(text) {
    const s = String(text ?? '').trim().replace(',', '.');
    if (!/^-?\d{1,12}(\.\d{1,6})?$/.test(s)) return null;
    const negative = s.startsWith('-');
    const [whole, fraction = ''] = s.replace('-', '').split('.');
    const value = BigInt(whole) * SCALE + BigInt(fraction.padEnd(6, '0'));
    return negative ? -value : value;
}

/** BigInt millionths → shortest text ("-0.4"). */
export function fromMicro(value) {
    const negative = value < 0n;
    const abs = negative ? -value : value;
    const fraction = (abs % SCALE).toString().padStart(6, '0').replace(/0+$/, '');
    return `${negative ? '-' : ''}${abs / SCALE}${fraction ? `.${fraction}` : ''}`;
}

/**
 * Converts a typed quantity from one unit to another of the same kind (g → kg), using the factors the server
 * sends with the stock list ({ g: { factor: 1 }, kg: { factor: 1000 } }). Result in millionths of `to`.
 */
export function convert(text, from, to, units) {
    const micro = toMicro(text);
    if (micro === null) return null;
    return (micro * BigInt(units[from].factor)) / BigInt(units[to].factor);
}
