<?php

namespace App\Services\Reports;

use App\Models\Payment;
use App\Models\PaymentReversal;
use Illuminate\Support\Collection;

/**
 * MONEY moved during one or more business days (business_date on payments and reversals). The single source of
 * the money formulas, used by day close and the reports:
 *   received per method (confirmed payments: amount, tips), reversed per method, net = received − reversed.
 * A partly reversed payment counts its amount once as received and its reversal once as reversed.
 */
final class MoneyPeriod
{
    /**
     * @param  Collection<int, Payment>  $payments  confirmed payments
     * @param  Collection<int, PaymentReversal>  $reversals
     */
    private function __construct(public readonly Collection $payments, public readonly Collection $reversals) {}

    public static function between(string $from, string $to): self
    {
        return new self(
            Payment::query()->whereBetween('business_date', [$from, $to])->where('status', 'confirmed')->get(),
            PaymentReversal::query()->whereBetween('business_date', [$from, $to])->get(),
        );
    }

    /** @return array<string, array{received: int, tips: int, count: int, reversed: int, net: int}> */
    public function byMethod(): array
    {
        return collect(Payment::METHODS)->mapWithKeys(fn ($m) => [$m => [
            'received' => (int) $this->payments->where('method', $m)->sum('amount'),
            'tips' => (int) $this->payments->where('method', $m)->sum('tip'),
            'count' => $this->payments->where('method', $m)->count(),
            'reversed' => (int) $this->reversals->where('method', $m)->sum('amount'),
            'net' => (int) $this->payments->where('method', $m)->sum('amount') - (int) $this->reversals->where('method', $m)->sum('amount'),
        ]])->all();
    }

    /** @return array{by_method: array, received: int, tips: int, reversed: int, net: int, refunds_due: int, refunds_requested: int} */
    public function totals(): array
    {
        $received = (int) $this->payments->sum('amount');
        $reversed = (int) $this->reversals->sum('amount');

        return [
            'by_method' => $this->byMethod(), 'received' => $received, 'tips' => (int) $this->payments->sum('tip'),
            'reversed' => $reversed, 'net' => $received - $reversed,
            // Still owed to customers: not sent yet, requested from the provider (not refunded until it confirms), or
            // refused by it. Only "refunded" and cash handed back are settled.
            'refunds_due' => (int) $this->reversals->whereIn('refund_status', PaymentReversal::REFUND_OPEN)->sum('amount'),
            'refunds_requested' => (int) $this->reversals->where('refund_status', 'refund_requested')->sum('amount'),
        ];
    }
}
