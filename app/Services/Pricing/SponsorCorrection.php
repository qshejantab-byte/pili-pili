<?php

namespace App\Services\Pricing;

use Illuminate\Support\Facades\DB;

/**
 * The phase 4b correction of the phase 6 sponsor assumption. Phase 6 treated the discount on sponsored prices as
 * owed by the sponsor (order_items.sponsor_share). The venue absorbs it: nothing is owed.
 *
 * Order lines and closed day snapshots are never rewritten. Each business day that carries legacy sponsor
 * amounts gets one documented correction (accounting_corrections), shown next to its figures. Idempotent.
 */
final class SponsorCorrection
{
    public const KIND = 'sponsor_not_receivable';

    /** @return int corrections recorded now */
    public function record(): int
    {
        $byDay = DB::table('order_items AS l')->join('orders AS o', 'o.id', '=', 'l.order_id')
            ->where('l.sponsor_share', '>', 0)->where('l.status', 'sent')
            ->groupBy('o.business_date')
            ->selectRaw('o.business_date, COUNT(*) AS lines_count, SUM((l.qty - l.voided_qty) * l.sponsor_share) AS legacy_total')
            ->get();
        $closed = DB::table('day_closes')->pluck('business_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();

        $recorded = 0;
        foreach ($byDay as $day) {
            $date = substr((string) $day->business_date, 0, 10);
            $recorded += DB::table('accounting_corrections')->insertOrIgnore([
                'kind' => self::KIND,
                'business_date' => $date,
                'summary' => 'Sponsored discounts are absorbed by the venue; the sponsor amounts recorded for this day are not owed.',
                'details' => json_encode([
                    'legacy_sponsor_total' => (int) $day->legacy_total,
                    'lines' => (int) $day->lines_count,
                    'day_closed_before_correction' => in_array($date, $closed, true),
                    'treatment' => 'Figures kept as recorded; not a receivable and never counted as income.',
                ]),
                'created_at' => now(),
            ]);
        }

        return $recorded;
    }
}
