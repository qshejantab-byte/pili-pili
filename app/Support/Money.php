<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer money arithmetic (RWF has no cents). No floating point is used for any amount.
 * Percentages are handled as basis points (1 % = 100 bp).
 */
final class Money
{
    /** Converts a percentage setting (e.g. 10 or 12.5) to basis points without float drift. */
    public static function percentToBasisPoints(float|int|string $percent): int
    {
        return (int) round(((float) $percent) * 100);
    }

    /** $amount × bp / 10 000, rounded half up. */
    public static function percentOf(int $amount, int $basisPoints): int
    {
        if ($amount < 0 || $basisPoints < 0) {
            throw new InvalidArgumentException('Amounts and rates must not be negative.');
        }

        return intdiv($amount * $basisPoints + 5_000, 10_000);
    }

    /**
     * Splits $total into parts proportional to $weights, so the parts always add up to exactly $total
     * (largest remainder method; ties go to the earlier part).
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        if ($total < 0) {
            throw new InvalidArgumentException('Cannot allocate a negative amount.');
        }
        $sum = array_sum($weights);
        if ($sum <= 0) {
            // Nothing to weigh by: everything on the first part.
            return array_map(fn (int $i) => $i === 0 ? $total : 0, array_keys($weights));
        }

        $parts = [];
        $remainders = [];
        foreach ($weights as $i => $weight) {
            $exact = $total * $weight;
            $parts[$i] = intdiv($exact, $sum);
            $remainders[$i] = $exact % $sum;
        }

        $left = $total - array_sum($parts);
        arsort($remainders, SORT_NUMERIC);
        // arsort keeps equal values in original order on PHP 8, so ties go to the earlier part.
        foreach (array_keys($remainders) as $i) {
            if ($left <= 0) {
                break;
            }
            $parts[$i]++;
            $left--;
        }

        return array_values($parts);
    }
}
