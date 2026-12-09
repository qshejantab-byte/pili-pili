<?php

namespace App\Services\Orders;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Department;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\VoidReason;
use App\Services\AuditLogger;
use App\Services\Billing\BillingService;
use App\Services\Printing\PrinterRouter;
use App\Services\Stock\StockLedger;
use App\Support\BusinessDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Voids of SENT items (POS_REBUILD_PLAN.md §5 step 7; orders.void_sent).
 *
 * - The sent line is never changed except its voided_qty counter (a CHECK keeps it ≤ qty, so the same
 *   units can never be voided twice). Each void is a permanent record: item, units, price, reason,
 *   return-to-stock or waste, who and when.
 * - The reason is one from Settings, or typed by the staff member when none fits (2026-12-07).
 * - "Back to stock" or "Wasted" is required only when the line took counted stock when it was sent;
 *   for anything else (most dishes) it is left empty, because nothing moves in the stock.
 * - Units still not billed are taken first. Units on an open bill come off it as a new bill version,
 *   credited with what was already paid. Units on a paid bill can only be voided during an amendment.
 * - The kitchen/bar is told: the original ticket is cancelled if it has not been picked up for printing
 *   and every unit on it is now voided; otherwise a CANCEL ticket prints on the department's printer.
 * - Review (2026-12-09): the void takes effect at once and waits for a second person (VoidReview). The Owner's
 *   own voids are approved automatically: nobody is above the Owner.
 */
final class VoidService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly AuditLogger $audit,
        private readonly StockLedger $stock,
    ) {}

    /**
     * @param  array{qty: int, void_reason_id?: ?int, reason_text?: ?string, note?: ?string, disposition?: ?string, client_uuid: string}  $data
     * @return array{0: OrderItemVoid, 1: bool}
     */
    public function voidSent(User $actor, Order $order, OrderItem $line, array $data, ?OrderAmendment $amendment = null): array
    {
        if ($existing = $this->replayed($line, $data['client_uuid'])) {
            return [$existing, false];
        }
        $reason = $this->reason($data);
        $hasStock = self::tookStock($line->id);
        if ($hasStock && ! in_array($data['disposition'] ?? null, ['return_to_stock', 'waste'], true)) {
            throw ValidationException::withMessages(['disposition' => __('pos.voids.disposition_required')]);
        }
        $disposition = $hasStock ? $data['disposition'] : null;

        try {
            return DB::transaction(function () use ($actor, $order, $line, $data, $reason, $disposition, $amendment) {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($order->status === 'paid') {
                    throw PosConflict::because('void_needs_amendment');
                }
                if (! in_array($order->status, ['open', 'billed', 'amending'], true)) {
                    throw PosConflict::because('order_not_open');
                }
                if ($order->status === 'amending' && $amendment === null) {
                    throw PosConflict::because('order_being_amended');
                }

                $line = OrderItem::query()->lockForUpdate()->findOrFail($line->id);
                if ($line->order_id !== $order->id) {
                    abort(404);
                }
                if ($line->status !== 'sent') {
                    throw PosConflict::because('line_not_sent');
                }
                $qty = $data['qty'];
                if ($qty < 1 || $qty > $line->activeQty()) {
                    throw ValidationException::withMessages(['qty' => __('pos.voids.qty_too_big', ['max' => $line->activeQty()])]);
                }

                $this->takeOffBills($actor, $order, $line, $qty, $amendment);

                $void = OrderItemVoid::create([
                    'order_item_id' => $line->id,
                    'order_id' => $order->id,
                    'department_id' => $line->department_id,
                    'item_name' => $line->item_name,
                    'qty' => $qty,
                    'unit_price' => $line->unit_price,
                    'amount' => $qty * $line->unit_price,
                    'void_reason_id' => $reason['id'],
                    'reason' => $reason['name'],
                    'note' => isset($data['note']) && trim($data['note']) !== '' ? trim($data['note']) : null,
                    'disposition' => $disposition,
                    'amendment_id' => $amendment?->id,
                    'voided_by' => $actor->id,
                    ...($actor->is_owner
                        ? ['review_status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => 'Owner: approved automatically.']
                        : ['review_status' => 'pending']),
                    'business_date' => BusinessDay::today(),
                    'client_uuid' => $data['client_uuid'],
                    'created_at' => now(),
                ]);
                $before = ['voided_qty' => $line->voided_qty, 'active_qty' => $line->activeQty()];
                $line->forceFill(['voided_qty' => $line->voided_qty + $qty])->save();
                $this->stock->voided($void, $line); // back to stock or recorded as waste (phase 8)

                $job = $amendment ? null : $this->tellTheKitchen($actor, $order, $line, $void);
                if ($job) {
                    $void->forceFill(['print_job_id' => $job->id])->save();
                }

                $this->audit->record('order_item.voided_sent', $line, $before, [
                    'voided_qty' => $line->voided_qty, 'active_qty' => $line->activeQty(),
                    'void_id' => $void->id, 'qty' => $qty, 'amount' => $void->amount, 'reason' => $reason['name'], 'typed_reason' => $reason['id'] === null,
                    'disposition' => $void->disposition,
                ], ['order_id' => $order->id, 'amendment_id' => $amendment?->id]);

                if ($amendment === null) {
                    $this->billing->closeOrderIfSettled($order);
                    $this->settleOpenBills($actor, $order);
                }

                return [$void, true];
            });
        } catch (UniqueConstraintViolationException) {
            if ($existing = $this->replayed($line, $data['client_uuid'])) {
                return [$existing, false];
            }
            throw PosConflict::because('try_again');
        }
    }

    /** True when the line took counted stock when it was sent (so its units go back to stock or are wasted). */
    public static function tookStock(int $lineId): bool
    {
        return StockMovement::query()->where('order_item_id', $lineId)->where('type', 'sale')->exists();
    }

    /**
     * A reason from Settings, or the one the staff member typed (3 to 80 characters).
     *
     * @return array{id: ?int, name: string}
     */
    private function reason(array $data): array
    {
        if (! empty($data['void_reason_id'])) {
            $listed = VoidReason::query()->where('active', true)->find($data['void_reason_id'])
                ?? throw ValidationException::withMessages(['void_reason_id' => __('pos.voids.reason_required')]);

            return ['id' => $listed->id, 'name' => $listed->name];
        }
        $typed = trim((string) ($data['reason_text'] ?? ''));
        if (mb_strlen($typed) < 3 || mb_strlen($typed) > 80) {
            throw ValidationException::withMessages(['void_reason_id' => __('pos.voids.reason_required')]);
        }

        return ['id' => null, 'name' => $typed];
    }

    /** Takes units off the order's bills: first what is not billed, then open bills (newest first). */
    private function takeOffBills(User $actor, Order $order, OrderItem $line, int $qty, ?OrderAmendment $amendment): void
    {
        $active = Bill::query()->where('order_id', $order->id)->whereIn('status', ['open', 'paid'])->orderByDesc('id')->lockForUpdate()->get();
        $onBills = BillLine::query()->whereIn('bill_id', $active->modelKeys())->where('order_item_id', $line->id)->get()->keyBy('bill_id');
        $unbilled = $line->activeQty() - (int) $onBills->sum('qty');
        $need = $qty - max(0, $unbilled);

        foreach ($active as $bill) {
            if ($need <= 0) {
                break;
            }
            $onThis = $onBills->get($bill->id)?->qty ?? 0;
            if ($onThis === 0) {
                continue;
            }
            if ($bill->status !== 'open') {
                throw PosConflict::because('void_needs_amendment'); // those units were paid for
            }
            if ($this->billing->hasPendingPayments($bill)) {
                throw PosConflict::because('bill_has_pending');
            }
            $take = min($need, $onThis);
            $bill->setRelation('order', $order);
            $this->billing->removeUnits($actor, $bill, [$line->id => $take], ['order_item_id' => $line->id, 'amendment_id' => $amendment?->id]);
            $need -= $take;
        }

        if ($need > 0) {
            throw new \LogicException('Could not take the voided units off the bills.'); // guarded above; rolls back
        }
    }

    /** After a void, an open bill already covered by what was paid is settled (e.g. the unpaid item was voided). */
    private function settleOpenBills(User $actor, Order $order): void
    {
        foreach (Bill::query()->where('order_id', $order->id)->where('status', 'open')->get() as $bill) {
            $this->billing->settle($actor, $order->refresh(), $bill);
        }
    }

    /**
     * The original ticket is cancelled when nobody printed it yet and all of its units are voided;
     * otherwise a CANCEL ticket goes to the department's printer.
     */
    private function tellTheKitchen(User $actor, Order $order, OrderItem $line, OrderItemVoid $void): ?PrintJob
    {
        if ($line->send_batch_id !== null) {
            $original = PrintJob::query()
                ->where('send_batch_id', $line->send_batch_id)->whereNull('origin_job_id')->where('copy_no', 0)
                ->where('status', 'queued')->lockForUpdate()->get()
                ->first(fn (PrintJob $job) => collect($job->payload['sections'] ?? [])->contains(fn ($s) => collect($s['lines'])->contains('name', $line->item_name)));
            if ($original) {
                $batchLines = OrderItem::query()->where('send_batch_id', $line->send_batch_id)->get();
                $allVoided = $batchLines
                    ->filter(fn (OrderItem $l) => collect($original->payload['sections'])->contains(fn ($s) => collect($s['lines'])->contains('name', $l->item_name)))
                    ->every(fn (OrderItem $l) => $l->activeQty() === 0);
                if ($allVoided) {
                    $original->forceFill(['status' => 'cancelled', 'last_error' => 'all items voided before printing'])->save();
                    $this->audit->record('print_job.cancelled', $original, ['status' => 'queued'], ['status' => 'cancelled'], ['reason' => 'void before printing', 'void_id' => $void->id]);

                    return null;
                }
            }
        }

        $department = Department::query()->with(['printer.status', 'printer.fallback.status'])->find($line->department_id);
        $printer = PrinterRouter::usable($department?->printer);
        if ($printer === null) {
            return null;
        }
        $order->loadMissing(['table', 'waiter']);
        $settings = Setting::current();

        return PrintJob::create([
            'printer_id' => $printer->id,
            'kind' => 'order',
            'order_id' => $order->id,
            'copy_no' => 0,
            'payload' => [
                'type' => 'void',
                'copy' => 0,
                'locale' => $settings?->ticket_locale ?? 'en',
                'paper_mm' => $printer->paper_mm,
                'chars_per_line' => Printer::PAPER_SIZES[$printer->paper_mm] ?? 48,
                'printer' => $printer->name,
                'department' => $department->name,
                'order' => ['id' => $order->id, 'number' => $order->number],
                'table' => ['name' => $order->table->name, 'area' => $order->table->area],
                'waiter' => $order->waiter->name,
                'voided_by' => $actor->name,
                'voided_at' => now()->toIso8601String(),
                'lines' => [['qty' => $void->qty, 'name' => $void->item_name]],
                'reason' => $void->reason,
            ],
            'status' => 'queued',
            'created_by' => $actor->id,
        ]);
    }

    private function replayed(OrderItem $line, string $uuid): ?OrderItemVoid
    {
        $existing = OrderItemVoid::where('client_uuid', $uuid)->first();
        if ($existing && $existing->order_item_id !== $line->id) {
            throw PosConflict::because('duplicate_request');
        }

        return $existing;
    }
}
