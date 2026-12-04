<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact stock quantities without floating point.
 *
 * In PHP a quantity is an integer number of thousandths of the base unit ("milli"): 1.5 kg = 1 500 g = 1 500 000.
 * In the database it is DECIMAL(15,3) in the base unit ("1500.000"). Additions and multiplications are plain
 * integer arithmetic, so 0.1 + 0.2 is exactly 0.3 and a balance always equals the sum of its movements.
 */
final class Qty
{
    /** Largest whole part accepted from a person (keeps every calculation far inside 64-bit integers). */
    private const MAX_DIGITS = 9;

    /** "1500.000" (database, base unit) → 1 500 000 */
    public static function fromDb(string|int|null $value): int
    {
        return self::scale((string) ($value ?? '0'), 3);
    }

    /** 1 500 000 → "1500.000" (database, base unit) */
    public static function toDb(int $milli): string
    {
        return self::digits($milli, 1000, 3);
    }

    /**
     * What a person typed, in a unit → milli of the base unit. Accepts "2.5" and "2,5".
     * Throws when the text is not a number or is finer than the base unit allows (e.g. 0.0000001 kg).
     */
    public static function parse(string $input, string $unit): int
    {
        $text = str_replace(',', '.', trim($input));
        if (! preg_match('/^-?\d{1,'.self::MAX_DIGITS.'}(\.\d{1,6})?$/', $text)) {
            throw new InvalidArgumentException('not_a_quantity');
        }
        $micro = self::scale($text, 6) * StockUnits::factor($unit); // millionths of the unit × factor
        if ($micro % 1000 !== 0) {
            throw new InvalidArgumentException('too_precise');
        }

        return intdiv($micro, 1000);
    }

    /** milli of the base unit → text in $unit, without useless zeros: 1 250 000 in kg → "1.25" */
    public static function format(int $milli, string $unit): string
    {
        $per = 1000 * StockUnits::factor($unit);
        $text = self::digits($milli, $per, strlen((string) $per) - 1);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** "12.5" with 3 places → 12 500 (exact, string based) */
    private static function scale(string $text, int $places): int
    {
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '-+')), 2, '');
        $fraction = substr(str_pad($fraction, $places, '0'), 0, $places);
        $value = (int) $whole * 10 ** $places + (int) $fraction;

        return $negative ? -$value : $value;
    }

    private static function digits(int $value, int $per, int $places): string
    {
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);
        $fraction = $places > 0 ? '.'.str_pad((string) ($abs % $per), $places, '0', STR_PAD_LEFT) : '';

        return $sign.intdiv($abs, $per).$fraction;
    }
}
