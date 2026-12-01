<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Receipt;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Printing\PrinterRouter;
use App\Support\BusinessDay;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bills (POS_REBUILD_PLAN.md §5 step 5). Rules:
 * - A bill is made from the order's sent lines at their snapshotted prices. Menu prices are never read.
 * - Every sent quantity is on exactly one active (open or paid) bill: never twice, never missing.
 * - A bill never changes. While nobody has paid anything on it, a change (more items, discount, service
 *   charge, split) replaces it: same number, version + 1, or new bills for a split. Once a payment is
 *   pending or confirmed the bill is locked, and later items go on an extra ("supplement") bill.
 * - Locks: order row first, then its bills, then payments (same order everywhere, so no deadlocks).
 */
final class BillingService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BillTicketBuilder $tickets,
    ) {}

    /**
     * "Print bill": bills everything sent and not yet billed. Returns the order's active bills.
     *
     * @param  array{client_uuid?: ?string, locale?: ?string, print?: bool, printer_id?: ?int}  $options
     * @return array{0: Collection<int, Bill>, 1: list<Bill>} active bills, and the bills created now
     */
    public function bill(User $actor, Order $order, array $options): array
    {
        $uuid = $options['client_uuid'] ?? null;
        if ($uuid !== null && ($existing = Bill::where('client_uuid', $uuid)->first())) {
            if ($existing->order_id !== $order->id) {
                throw PosConflict::because('duplicate_request');
            }

            return [$this->activeBills($order), []];
        }

        try {
            return DB::transaction(function () use ($actor, $order, $options, $uuid) {
                $order = $this->lockBillableOrder($order);
                if ($order->lines()->where('status', 'draft')->exists()) {
                    throw PosConflict::because('unsent_items');
                }
                $sent = $order->lines()->where('status', 'sent')->orderBy('id')->get();
                if ($sent->isEmpty()) {
                    throw PosConflict::because('nothing_to_bill');
                }

                $active = Bill::query()->where('order_id', $order->id)->whereIn('status', ['open', 'paid'])->orderBy('id')->lockForUpdate()->get();
                $unbilled = $this->unbilled($sent, $active);
                $created = [];

                if ($unbilled !== []) {
                    $replaceable = $active->count() === 1 && $active->first()->status === 'open' && ! $this->hasEngagedPayments($active->first())
                        ? $active->first() : null;
                    $locale = $options['locale'] ?? $replaceable?->locale ?? Setting::current()?->default_locale ?? 'en';

                    if ($replaceable) {
                        $replaceable->setRelation('order', $order);
                        $lines = $this->mergeLines($this->linesOf($replaceable), $unbilled);
                        $created[] = $this->reissue($actor, $replaceable, $lines, [
                            'locale' => $locale, 'client_uuid' => $uuid,
                        ], 'bill.versioned', ['reason' => 'items added']);
                    } else {
                        $created[] = $this->createBill($actor, $order, $unbilled, [
                            'origin' => $active->isEmpty() ? 'new' : 'supplement',
                            'locale' => $locale,
                            'client_uuid' => $uuid,
                            'service_charge_bp' => $this->currentServiceChargeBp(),
                        ]);
                    }
                }

                $this->markOrderBilled($order);
                $this->closeOrderIfSettled($order); // e.g. reopened, then the new items were removed
                if ($options['print'] ?? true) {
                    foreach ($created as $bill) {
                        $this->queueBillPrint($actor, $bill, $options['printer_id'] ?? null);
                    }
                }

                return [$this->activeBills($order), $created];
            });
        } catch (UniqueConstraintViolationException) {
            if ($uuid !== null && Bill::where('client_uuid', $uuid)->exists()) {
                return [$this->activeBills($order), []];
            }
            throw PosConflict::because('try_again');
        }
    }

    /** New version with a discount, or without one when $type is null. */
    public function discount(User $actor, Bill $bill, ?string $type, ?int $value, ?string $reason, bool $print, ?int $printerId): Bill
    {
        return DB::transaction(function () use ($actor, $bill, $type, $value, $reason, $print, $printerId) {
            $bill = $this->lockReplaceable($bill);
            $lines = $this->linesOf($bill);
            $subtotal = array_sum(array_map(fn ($l) => $l['qty'] * $l['unit_price'], $lines));

            if ($type === 'amount' && ($value < 1 || $value > $subtotal)) {
                throw ValidationException::withMessages(['value' => __('pos.billing.discount_too_big', ['max' => $subtotal])]);
            }

            $new = $this->reissue($actor, $bill, $lines, [
                'discount_type' => $type,
                'discount_value' => $type ? $value : null,
                'discount_reason' => $type ? $reason : null,
                'discount_by' => $type ? $actor->id : null,
            ], $type ? 'bill.discounted' : 'bill.discount_removed', ['reason' => $reason]);

            if ($print) {
                $this->queueBillPrint($actor, $new, $printerId);
            }

            return $new;
        });
    }

    /** New version with the service charge removed (only if the Owner allows it) or restored. */
    public function serviceCharge(User $actor, Bill $bill, bool $waived, bool $print, ?int $printerId): Bill
    {
        if ($waived && ! (Setting::current()?->service_charge_optional ?? false)) {
            throw PosConflict::because('service_charge_required');
        }

        return DB::transaction(function () use ($actor, $bill, $waived, $print, $printerId) {
            $bill = $this->lockReplaceable($bill);
            if ($bill->service_charge_waived === $waived) {
                return $bill;
            }
            $new = $this->reissue($actor, $bill, $this->linesOf($bill), ['service_charge_waived' => $waived],
                $waived ? 'bill.service_charge_removed' : 'bill.service_charge_restored');
            if ($print) {
                $this->queueBillPrint($actor, $new, $printerId);
            }

            return $new;
        });
    }

    /**
     * Splits an unpaid bill into separate customer bills. Every quantity of every line must go to exactly one
     * part; the discount and service charge are shared out so the parts add up to the original total exactly.
     *
     * @param  list<list<array{line_id: int, qty: int}>>  $parts
     * @return list<Bill>
     */
    public function split(User $actor, Bill $bill, array $parts, ?string $uuid, bool $print, ?int $printerId): array
    {
        if ($uuid !== null && ($first = Bill::where('client_uuid', $uuid)->first())) {
            if ($first->origin_bill_id !== $bill->id) {
                throw PosConflict::because('duplicate_request');
            }

            return Bill::where('origin_bill_id', $bill->id)->where('origin', 'split')->orderBy('id')->get()->all();
        }

        return DB::transaction(function () use ($actor, $bill, $parts, $uuid, $print, $printerId) {
            $bill = $this->lockReplaceable($bill);
            $lines = $bill->lines()->get()->keyBy('id');

            if (count($parts) < 2) {
                throw ValidationException::withMessages(['parts' => __('pos.billing.split_two_parts')]);
            }
            $allocated = [];
            $partLines = [];
            foreach ($parts as $p => $part) {
                $byLine = [];
                foreach ($part as $entry) {
                    $line = $lines->get($entry['line_id']) ?? throw ValidationException::withMessages(['parts' => __('pos.billing.split_unknown_line')]);
                    if ($entry['qty'] < 1) {
                        throw ValidationException::withMessages(['parts' => __('pos.billing.split_bad_qty')]);
                    }
                    $byLine[$line->id] = ($byLine[$line->id] ?? 0) + $entry['qty'];
                    $allocated[$line->id] = ($allocated[$line->id] ?? 0) + $entry['qty'];
                }
                if ($byLine === []) {
                    throw ValidationException::withMessages(['parts' => __('pos.billing.split_empty_part')]);
                }
                $partLines[$p] = $byLine;
            }
            foreach ($lines as $line) {
                if (($allocated[$line->id] ?? 0) !== $line->qty) {
                    throw ValidationException::withMessages(['parts' => __('pos.billing.split_mismatch', ['item' => $line->item_name])]);
                }
            }

            // Shares of the discount and service charge, proportional and exact.
            $subtotals = array_map(fn (array $byLine) => array_sum(array_map(fn ($id, $qty) => $qty * $lines[$id]->unit_price, array_keys($byLine), $byLine)), $partLines);
            $discounts = Money::allocate($bill->discount, array_values($subtotals));
            $charges = Money::allocate($bill->service_charge, array_map(fn ($s, $d) => $s - $d, array_values($subtotals), $discounts));

            $created = [];
            foreach (array_values($partLines) as $i => $byLine) {
                $billLines = array_map(fn ($id, $qty) => [
                    'order_item_id' => $lines[$id]->order_item_id, 'item_name' => $lines[$id]->item_name, 'note' => $lines[$id]->note,
                    'qty' => $qty, 'unit_price' => $lines[$id]->unit_price,
                ], array_keys($byLine), $byLine);

                $created[] = $this->createBill($actor, $bill->order, $billLines, [
                    'origin' => 'split',
                    'origin_bill_id' => $bill->id,
                    'locale' => $bill->locale,
                    'client_uuid' => $i === 0 ? $uuid : null,
                    'discount_type' => $discounts[$i] > 0 ? 'amount' : null,
                    'discount_value' => $discounts[$i] > 0 ? $discounts[$i] : null,
                    'discount_reason' => $discounts[$i] > 0 ? $bill->discount_reason : null,
                    'discount_by' => $discounts[$i] > 0 ? $bill->discount_by : null,
                    'service_charge_bp' => $bill->service_charge_bp,
                    'service_charge_waived' => $bill->service_charge_waived,
                    'service_charge_fixed' => $charges[$i], // the share, not a recalculation, so the parts add up exactly
                ], audit: false);
            }

            $sum = array_sum(array_map(fn (Bill $b) => $b->total, $created));
            if ($sum !== $bill->total) {
                throw new \LogicException("Split total {$sum} differs from bill total {$bill->total}."); // never expected; rolls back
            }

            $this->supersede($bill);
            $this->audit->record('bill.split', $bill, ['total' => $bill->total], [
                'bills' => array_map(fn (Bill $b) => ['id' => $b->id, 'number' => $b->number, 'total' => $b->total], $created),
            ]);
            if ($print) {
                foreach ($created as $part) {
                    $this->queueBillPrint($actor, $part, $printerId);
                }
            }

            return $created;
        });
    }

    /** Prints a bill (bills.print) or a copy of it (bills.reprint, checked by the caller). */
    public function queueBillPrint(User $actor, Bill $bill, ?int $printerId): ?PrintJob
    {
        $printer = PrinterRouter::cashier($printerId);
        if ($printer === null) {
            return null;
        }
        $copy = PrintJob::where('bill_id', $bill->id)->where('kind', 'bill')->count();
        $job = PrintJob::create([
            'printer_id' => $printer->id,
            'kind' => 'bill',
            'order_id' => $bill->order_id,
            'bill_id' => $bill->id,
            'copy_no' => $copy,
            'payload' => $this->tickets->forPrinter($this->tickets->content($bill->refresh(), false), $printer, $copy),
            'status' => 'queued',
            'created_by' => $actor->id,
        ]);
        $this->audit->record($copy === 0 ? 'bill.printed' : 'bill.reprinted', $bill, context: ['print_job_id' => $job->id, 'copy' => $copy, 'printer' => $printer->name]);

        return $job;
    }

    public function queueReceiptPrint(User $actor, Bill $bill, ?int $printerId, ?Printer $printer = null): ?PrintJob
    {
        $receipt = $bill->receipt ?? throw PosConflict::because('no_receipt');
        $printer ??= PrinterRouter::cashier($printerId);
        if ($printer === null) {
            return null;
        }
        $copy = PrintJob::where('receipt_id', $receipt->id)->count();
        $job = PrintJob::create([
            'printer_id' => $printer->id,
            'kind' => 'receipt',
            'order_id' => $bill->order_id,
            'bill_id' => $bill->id,
            'receipt_id' => $receipt->id,
            'copy_no' => $copy,
            'payload' => $this->tickets->forPrinter($receipt->payload, $printer, $copy),
            'status' => 'queued',
            'created_by' => $actor->id,
        ]);
        $this->audit->record($copy === 0 ? 'receipt.printed' : 'receipt.reprinted', $bill, context: ['print_job_id' => $job->id, 'copy' => $copy, 'printer' => $printer->name]);

        return $job;
    }

    /**
     * Called after a payment is confirmed, inside the payment transaction (order and bill already locked).
     * A fully paid bill gets its receipt; a fully paid and fully billed order is closed and its table freed.
     */
    public function settle(User $actor, Order $order, Bill $bill, ?int $printerId = null): void
    {
        // During an amendment the manager finishes explicitly (AmendmentService::finish), even if the amounts already match.
        if ($order->status === 'amending') {
            return;
        }
        if ($bill->status === 'open' && $bill->netPaid() === $bill->total && ! $this->hasPendingPayments($bill)) {
            $this->markPaid($actor, $bill, $printerId);
        }

        $this->closeOrderIfSettled($order);
    }

    /** Bill paid: its receipt (content fixed now) is created and printed. Caller holds the locks. */
    public function markPaid(User $actor, Bill $bill, ?int $printerId = null, array $context = []): void
    {
        $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $receipt = Receipt::create(['bill_id' => $bill->id, 'payload' => $this->tickets->content($bill->refresh(), true), 'created_at' => now()]);
        $bill->setRelation('receipt', $receipt);
        $this->audit->record('bill.paid', $bill, ['status' => 'open'], ['status' => 'paid', 'total' => $bill->total, 'net_paid' => $bill->netPaid()], $context ?: null);
        $this->queueReceiptPrint($actor, $bill, null, $printerId ? PrinterRouter::cashier($printerId) : null);
    }

    public function hasPendingPayments(Bill $bill): bool
    {
        return $bill->payments()->where('status', 'pending')->where('expires_at', '>', now())->exists();
    }

    /**
     * A billed order whose every remaining sent unit is on a paid bill is closed, and its table freed.
     * An order whose every sent unit was voided, with nothing billed or paid, is cancelled.
     */
    public function closeOrderIfSettled(Order $order): void
    {
        $order->refresh();
        $openBills = Bill::where('order_id', $order->id)->where('status', 'open')->exists();
        $sent = $order->lines()->where('status', 'sent')->get();
        $active = Bill::where('order_id', $order->id)->whereIn('status', ['open', 'paid'])->get();
        $fullyBilled = $this->unbilled($sent, $active) === [] && ! $order->lines()->where('status', 'draft')->exists();

        if (in_array($order->status, ['open', 'billed'], true) && $active->isEmpty() && ! $order->lines()->where('status', 'draft')->exists()
            && $sent->isNotEmpty() && $sent->every(fn (OrderItem $l) => $l->activeQty() === 0)) {
            $order->forceFill(['status' => 'void', 'closed_at' => now()])->save();
            DiningTable::whereKey($order->dining_table_id)->update(['status' => 'free']);
            $this->audit->record('order.cancelled', $order, ['status' => 'open'], ['status' => 'void'], ['reason' => 'every sent item was voided']);

            return;
        }

        if ($order->status === 'billed' && ! $openBills && $fullyBilled) {
            $order->forceFill(['status' => 'paid', 'closed_at' => now()])->save();
            DiningTable::whereKey($order->dining_table_id)->update(['status' => 'free']);
            $this->audit->record('order.paid', $order, ['status' => 'billed'], ['status' => 'paid'], [
                'bills' => $active->map(fn (Bill $b) => ['id' => $b->id, 'label' => $b->label(), 'total' => $b->total])->all(),
            ]);
        }
    }

    /**
     * Takes voided units off an open bill: a new version without them (credited with what was already paid,
     * through the bill number lineage). Called with the order and bill locked, and no pending payment on the bill.
     *
     * @param  array<int, int>  $remove  order_item_id => qty
     */
    public function removeUnits(User $actor, Bill $bill, array $remove, array $context): Bill
    {
        $lines = [];
        foreach ($this->linesOf($bill) as $line) {
            $line['qty'] -= $remove[$line['order_item_id']] ?? 0;
            if ($line['qty'] < 0) {
                throw new \LogicException('Removing more units than the bill holds.');
            }
            if ($line['qty'] > 0) {
                $lines[] = $line;
            }
        }
        $changes = [];
        if ($bill->discount_type === 'amount') {
            $subtotal = array_sum(array_map(fn ($l) => $l['qty'] * $l['unit_price'], $lines));
            $changes['discount_value'] = min((int) $bill->discount_value, $subtotal) ?: null;
            $changes['discount_type'] = $changes['discount_value'] ? 'amount' : null;
        }

        return $this->reissue($actor, $bill, $lines, $changes, 'bill.versioned', [...$context, 'reason' => 'units voided']);
    }

    // ── Helpers ──

    /** @return Collection<int, Bill> */
    public function activeBills(Order $order): Collection
    {
        return Bill::query()->where('order_id', $order->id)->whereIn('status', ['open', 'paid'])->orderBy('id')->get();
    }

    /**
     * Quantities of sent lines not yet on an active bill.
     *
     * @param  Collection<int, OrderItem>  $sent
     * @param  Collection<int, Bill>  $active
     * @return list<array{order_item_id: int, item_name: string, note: ?string, qty: int, unit_price: int}>
     */
    public function unbilled(Collection $sent, Collection $active): array
    {
        $billed = BillLine::query()->whereIn('bill_id', $active->modelKeys())
            ->selectRaw('order_item_id, SUM(qty) AS qty')->groupBy('order_item_id')->pluck('qty', 'order_item_id');

        $out = [];
        foreach ($sent as $line) {
            $left = $line->activeQty() - (int) ($billed[$line->id] ?? 0);
            if ($left < 0) {
                throw new \LogicException("Order line {$line->id} is billed more than ordered."); // guarded everywhere; never expected
            }
            if ($left > 0) {
                $out[] = ['order_item_id' => $line->id, 'item_name' => $line->item_name, 'note' => $line->note, 'qty' => $left, 'unit_price' => $line->unit_price];
            }
        }

        return $out;
    }

    private function hasEngagedPayments(Bill $bill): bool
    {
        return $bill->payments()->whereIn('status', ['pending', 'confirmed'])->exists();
    }

    private function lockBillableOrder(Order $order): Order
    {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        if (! in_array($locked->status, ['open', 'billed'], true)) {
            throw PosConflict::because($locked->status === 'paid' ? 'order_paid' : 'order_not_open');
        }

        return $locked;
    }

    /** Locks the order and bill; the bill must be open with no pending or confirmed payment. */
    private function lockReplaceable(Bill $bill): Bill
    {
        $order = $this->lockBillableOrder(Order::findOrFail($bill->order_id));
        $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
        $bill->setRelation('order', $order);
        if ($bill->status !== 'open') {
            throw PosConflict::because($bill->status === 'paid' ? 'bill_paid' : 'bill_superseded');
        }
        if ($this->hasEngagedPayments($bill)) {
            throw PosConflict::because('bill_has_payments');
        }

        return $bill;
    }

    /** @return list<array{order_item_id: int, item_name: string, note: ?string, qty: int, unit_price: int}> */
    public function linesOf(Bill $bill): array
    {
        return $bill->lines()->orderBy('id')->get()->map(fn (BillLine $l) => [
            'order_item_id' => $l->order_item_id, 'item_name' => $l->item_name, 'note' => $l->note, 'qty' => $l->qty, 'unit_price' => $l->unit_price,
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function mergeLines(array $lines, array $more): array
    {
        $byItem = [];
        foreach ([...$lines, ...$more] as $line) {
            $id = $line['order_item_id'];
            $byItem[$id] = isset($byItem[$id]) ? [...$byItem[$id], 'qty' => $byItem[$id]['qty'] + $line['qty']] : $line;
        }

        return array_values($byItem);
    }

    /**
     * Replaces an open bill by its next version (same number). The old one becomes superseded.
     *
     * @param  array<string, mixed>  $changes
     */
    public function reissue(User $actor, Bill $old, array $lines, array $changes, string $action, array $context = []): Bill
    {
        $new = $this->createBill($actor, $old->order, $lines, [
            'number' => $old->number,
            'version' => $old->version + 1,
            'business_date' => $old->business_date->toDateString(),
            'origin' => 'version',
            'origin_bill_id' => $old->id,
            'locale' => $old->locale,
            'discount_type' => $old->discount_type,
            'discount_value' => $old->discount_value,
            'discount_reason' => $old->discount_reason,
            'discount_by' => $old->discount_by,
            'service_charge_bp' => $old->service_charge_bp,
            'service_charge_waived' => $old->service_charge_waived,
            ...$changes,
        ], audit: false);
        $this->supersede($old);

        $this->audit->record($action, $new, $this->auditTotals($old), $this->auditTotals($new), [...$context, 'replaces_bill_id' => $old->id]);

        return $new;
    }

    private function supersede(Bill $bill): void
    {
        $bill->forceFill(['status' => 'superseded', 'superseded_at' => now()])->save();
    }

    /** @param array<string, mixed> $options */
    private function createBill(User $actor, Order $order, array $lines, array $options, bool $audit = true): Bill
    {
        $type = $options['discount_type'] ?? null;
        $value = $options['discount_value'] ?? null;
        $bp = (int) ($options['service_charge_bp'] ?? 0);
        $waived = (bool) ($options['service_charge_waived'] ?? false);
        $totals = BillCalculator::totals($lines, $type, $value, $bp, $waived);
        if (array_key_exists('service_charge_fixed', $options)) {
            $totals['service_charge'] = $options['service_charge_fixed'];
            $totals['total'] = $totals['subtotal'] - $totals['discount'] + $totals['service_charge'];
        }

        $businessDate = $options['business_date'] ?? BusinessDay::today();
        $bill = Bill::create([
            'order_id' => $order->id,
            'number' => $options['number'] ?? $this->nextNumber($businessDate),
            'version' => $options['version'] ?? 1,
            'business_date' => $businessDate,
            'origin' => $options['origin'] ?? 'new',
            'origin_bill_id' => $options['origin_bill_id'] ?? null,
            'status' => 'open',
            'locale' => $options['locale'] ?? 'en',
            'subtotal' => $totals['subtotal'],
            'discount_type' => $type,
            'discount_value' => $value,
            'discount_reason' => $options['discount_reason'] ?? null,
            'discount_by' => $options['discount_by'] ?? null,
            'discount' => $totals['discount'],
            'service_charge_bp' => $bp,
            'service_charge_waived' => $waived,
            'service_charge' => $totals['service_charge'],
            'total' => $totals['total'],
            'paid_total' => 0,
            'created_by' => $actor->id,
            'client_uuid' => $options['client_uuid'] ?? null,
        ]);

        foreach ($lines as $line) {
            BillLine::create([
                'bill_id' => $bill->id, 'order_item_id' => $line['order_item_id'], 'item_name' => $line['item_name'],
                'note' => $line['note'] ?? null, 'qty' => $line['qty'], 'unit_price' => $line['unit_price'],
                'line_total' => $line['qty'] * $line['unit_price'],
            ]);
        }

        if ($audit) {
            $this->audit->record('bill.created', $bill, after: [...$this->auditTotals($bill), 'origin' => $bill->origin, 'lines' => count($lines)]);
        }

        return $bill;
    }

    /** Bill numbers: B + business date (yymmdd) + daily sequence, e.g. B261130-0007. */
    private function nextNumber(string $businessDate): string
    {
        DB::table('bill_counters')->insertOrIgnore(['business_date' => $businessDate, 'last_number' => 0]);
        $last = (int) DB::table('bill_counters')->where('business_date', $businessDate)->lockForUpdate()->value('last_number');
        DB::table('bill_counters')->where('business_date', $businessDate)->update(['last_number' => $last + 1]);

        return sprintf('B%s-%04d', date('ymd', strtotime($businessDate)), $last + 1);
    }

    private function markOrderBilled(Order $order): void
    {
        if ($order->status !== 'billed') {
            $order->forceFill(['status' => 'billed'])->save();
            DiningTable::whereKey($order->dining_table_id)->update(['status' => 'billed']);
        }
    }

    private function currentServiceChargeBp(): int
    {
        $settings = Setting::current();

        return $settings?->service_charge_enabled ? Money::percentToBasisPoints($settings->service_charge_percent) : 0;
    }

    /** @return array<string, int|string> */
    private function auditTotals(Bill $bill): array
    {
        return [
            'bill' => $bill->label(), 'subtotal' => $bill->subtotal, 'discount' => $bill->discount,
            'service_charge' => $bill->service_charge, 'total' => $bill->total,
        ];
    }
}
