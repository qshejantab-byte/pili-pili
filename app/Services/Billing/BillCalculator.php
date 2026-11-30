<?php

namespace App\Services\Billing;

use App\Support\Money;
use InvalidArgumentException;

/**
 * Bill totals, integers only (plan §5 step 6): total = items − discount + service charge.
 * The service charge is calculated on the amount after discount.
 */
final class BillCalculator
{
    /**
     * @param  list<array{qty: int, unit_price: int}>  $lines
     * @return array{subtotal: int, discount: int, service_charge: int, total: int}
     */
    public static function totals(array $lines, ?string $discountType, ?int $discountValue, int $serviceChargeBp, bool $waived): array
    {
        $subtotal = 0;
        foreach ($lines as $line) {
            if ($line['qty'] < 1 || $line['unit_price'] < 0) {
                throw new InvalidArgumentException('Invalid bill line.');
            }
            $subtotal += $line['qty'] * $line['unit_price'];
        }

        $discount = self::discount($subtotal, $discountType, $discountValue);
        $serviceCharge = $waived ? 0 : Money::percentOf($subtotal - $discount, $serviceChargeBp);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'service_charge' => $serviceCharge,
            'total' => $subtotal - $discount + $serviceCharge,
        ];
    }

    public static function discount(int $subtotal, ?string $type, ?int $value): int
    {
        return match ($type) {
            null => 0,
            'amount' => min((int) $value, $subtotal),
            'percent' => min($subtotal, Money::percentOf($subtotal, ((int) $value) * 100)),
            default => throw new InvalidArgumentException("Unknown discount type {$type}."),
        };
    }

    /** "10 %" style label from basis points, without floats: 1250 → "12.5". */
    public static function percentLabel(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = $basisPoints % 100;

        return $fraction === 0 ? (string) $whole : $whole.'.'.rtrim(sprintf('%02d', $fraction), '0');
    }
}
