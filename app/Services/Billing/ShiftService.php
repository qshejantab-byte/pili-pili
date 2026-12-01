<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Agent;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Shift;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash drawer shifts (POS_REBUILD_PLAN.md §5 step 8, simplified from BarMS):
 * expected cash = opening float + confirmed cash payments (amount + tip). Change handed back is not
 * in the drawer, so it is already excluded. On closing, counted − expected = variance; a variance needs a note.
 */
final class ShiftService
{
    public const MAX_FLOAT = 10_000_000;

    public function __construct(private readonly AuditLogger $audit) {}

    public function current(User $user): ?Shift
    {
        return Shift::query()->where('user_id', $user->id)->where('status', 'open')->first();
    }

    public function open(User $actor, int $openingFloat): Shift
    {
        try {
            $shift = Shift::create(['user_id' => $actor->id, 'status' => 'open', 'opening_float' => $openingFloat, 'opened_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw PosConflict::because('shift_already_open');
        }
        $this->audit->record('shift.opened', $shift, after: ['opening_float' => $openingFloat]);

        return $shift;
    }

    public function close(User $actor, Shift $shift, int $counted, ?string $note): Shift
    {
        return DB::transaction(function () use ($actor, $shift, $counted, $note) {
            $shift = Shift::query()->lockForUpdate()->findOrFail($shift->id);
            if ($shift->status !== 'open') {
                throw PosConflict::because('shift_closed');
            }
            // Phase 7: cash taken offline is not in the expected cash until the venue agent has sent it.
            if (Agent::query()->whereNull('revoked_at')->where('offline_pending', '>', 0)->exists()) {
                throw PosConflict::because('offline_sync_pending');
            }
            $expected = $this->expectedCash($shift);
            $variance = $counted - $expected;
            if ($variance !== 0 && trim((string) $note) === '') {
                throw ValidationException::withMessages(['note' => __('pos.billing.variance_note', ['variance' => $variance])]);
            }

            $shift->forceFill([
                'status' => 'closed', 'closed_at' => now(), 'closed_by' => $actor->id,
                'expected_cash' => $expected, 'counted_cash' => $counted, 'variance' => $variance, 'note' => $note ? trim($note) : null,
            ])->save();
            $this->audit->record('shift.closed', $shift, ['status' => 'open'], $shift->only(['expected_cash', 'counted_cash', 'variance', 'note']));

            return $shift;
        });
    }

    public function expectedCash(Shift $shift): int
    {
        $cash = $shift->payments()->where('method', 'cash')->where('status', 'confirmed')->selectRaw('COALESCE(SUM(amount + tip), 0) AS total')->value('total');

        return $shift->opening_float + (int) $cash - $this->cashReversed($shift);
    }

    /** Cash handed back to customers from this drawer (phase 5 reversals). */
    public function cashReversed(Shift $shift): int
    {
        return (int) PaymentReversal::query()->where('shift_id', $shift->id)->where('method', 'cash')->sum('amount');
    }

    /** @return array<string, mixed> */
    public function summary(Shift $shift): array
    {
        $byMethod = $shift->payments()->select('method', 'status', DB::raw('COUNT(*) AS n'), DB::raw('SUM(amount) AS amount'), DB::raw('SUM(tip) AS tip'))
            ->groupBy('method', 'status')->get();
        $confirmed = $byMethod->where('status', 'confirmed');

        return [
            'id' => $shift->id,
            'user' => $shift->loadMissing('user')->user->only(['id', 'name']),
            'status' => $shift->status,
            'opened_at' => $shift->opened_at->toIso8601String(),
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'opening_float' => $shift->opening_float,
            'expected_cash' => $shift->status === 'open' ? $this->expectedCash($shift) : $shift->expected_cash,
            'counted_cash' => $shift->counted_cash,
            'variance' => $shift->variance,
            'note' => $shift->note,
            'totals' => collect(Payment::METHODS)->mapWithKeys(fn ($m) => [$m => [
                'amount' => (int) ($confirmed->firstWhere('method', $m)->amount ?? 0),
                'tip' => (int) ($confirmed->firstWhere('method', $m)->tip ?? 0),
                'count' => (int) ($confirmed->firstWhere('method', $m)->n ?? 0),
            ]]),
            'pending' => (int) $byMethod->where('status', 'pending')->sum('n'),
            'cash_reversed' => $this->cashReversed($shift),
        ];
    }
}
