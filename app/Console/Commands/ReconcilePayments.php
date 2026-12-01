<?php

namespace App\Console\Commands;

use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;
use App\Services\Payments\ProviderRefunds;
use App\Services\Payments\ProviderVerifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scheduled every minute. Callbacks can be lost (MTN may send one only once), so every attempt that is not
 * settled is checked against the provider on a back-off schedule. Each attempt is claimed with a conditional
 * update first, so two workers never query the same one at the same time; applying the answer is idempotent
 * anyway (ProviderVerifier locks and checks the current state).
 */
#[Signature('payments:reconcile {--limit=50 : attempts per run}')]
#[Description('Check pending MTN MoMo / Pesapal payments and refunds with the provider')]
class ReconcilePayments extends Command
{
    /** Closed-on-our-side attempts are still watched this long, to catch a late success. */
    private const WATCH_CLOSED_HOURS = 24;

    public function handle(ProviderVerifier $verifier, ProviderRefunds $refunds): int
    {
        $due = ProviderTransaction::query()
            ->whereNotIn('state', ['successful', 'failed', 'reversed', 'mismatch'])
            ->whereNotNull('next_check_at')->where('next_check_at', '<=', now())
            ->where('created_at', '>=', now()->subHours(self::WATCH_CLOSED_HOURS))
            ->orderBy('next_check_at')->limit((int) $this->option('limit'))->get();

        $checked = 0;
        foreach ($due as $transaction) {
            // Claim: only the worker that moves next_check_at forward checks this attempt now.
            $claimed = ProviderTransaction::query()->whereKey($transaction->id)->where('next_check_at', $transaction->next_check_at)
                ->update(['next_check_at' => now()->addMinutes(2)]);
            if ($claimed !== 1) {
                continue;
            }
            $verifier->verify($transaction->refresh(), 'reconcile');
            $checked++;
        }

        $refundChecks = 0;
        ProviderRefund::query()->where('state', 'requested')->where('updated_at', '<=', now()->subMinute())->limit(20)->get()
            ->each(function (ProviderRefund $request) use ($refunds, &$refundChecks) {
                $refunds->verify($request);
                $request->touch();
                $refundChecks++;
            });

        $this->info("Checked {$checked} payment attempt(s) and {$refundChecks} refund request(s).");

        return self::SUCCESS;
    }
}
