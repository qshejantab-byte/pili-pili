<?php

namespace App\Services\Orders;

use App\Exceptions\PosConflict;
use App\Models\Department;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTransfer;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\SendBatch;
use App\Models\User;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use App\Services\Printing\PrinterRouter;
use App\Services\Stock\StockLedger;
use App\Support\BusinessDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The order workflow (POS_REBUILD_PLAN.md §5, steps 2–3): open → draft lines → Send.
 *
 * Reliability rules:
 * - Every change locks the order row first, so two devices acting on one order run one after the other.
 * - Every create carries a client-generated UUID. A retried request (double tap, lost answer) finds the
 *   first result instead of recording twice; the database's unique index is the final guard.
 * - Each step writes an audit row.
 */
final class OrderService
{
    public function __construct(
        private readonly PriceResolver $prices,
        private readonly TicketBuilder $tickets,
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
        private readonly StockLedger $stock,
    ) {}

    /**
     * Returns the table's active order, or opens a new one.
     *
     * @return array{0: Order, 1: bool} the order and whether it was created now
     */
    public function open(User $actor, DiningTable $table, ?string $clientUuid): array
    {
        if ($clientUuid !== null && ($existing = Order::where('client_uuid', $clientUuid)->first())) {
            if ($existing->dining_table_id !== $table->id) {
                throw PosConflict::because('duplicate_request');
            }

            return [$existing, false];
        }

        try {
            return DB::transaction(function () use ($actor, $table, $clientUuid) {
                $table = DiningTable::query()->lockForUpdate()->findOrFail($table->id);

                if ($active = $table->activeOrder()->first()) {
                    return [$active, false];
                }
                if (! $table->active) {
                    throw PosConflict::because('table_inactive');
                }

                $now = now();
                $order = Order::create([
                    'business_date' => $businessDate = BusinessDay::today(),
                    'number' => $this->nextNumber($businessDate),
                    'dining_table_id' => $table->id,
                    'waiter_id' => $actor->id,
                    'opened_by' => $actor->id,
                    'status' => 'open',
                    'client_uuid' => $clientUuid,
                    'opened_at' => $now,
                ]);
                $table->forceFill(['status' => 'occupied'])->save();

                $this->audit->record('order.opened', $order, after: [
                    'number' => $order->number, 'table' => $table->name, 'waiter_id' => $actor->id,
                ]);

                return [$order, true];
            });
        } catch (UniqueConstraintViolationException) {
            // Another device opened this table (or this request was replayed) at the same moment.
            $order = $table->activeOrder()->first()
                ?? ($clientUuid ? Order::where('client_uuid', $clientUuid)->first() : null);
            if ($order === null) {
                throw PosConflict::because('try_again');
            }

            return [$order, false];
        }
    }

    /** @param array{item_id: int, qty: int, note?: ?string, client_uuid: string, unit_price?: ?int} $data */
    public function addLine(User $actor, Order $order, array $data): Order
    {
        if ($this->lineReplayed($order, $data['client_uuid'])) {
            return $order;
        }
        // Checked before the transaction so the audited denial is not rolled back.
        if (isset($data['unit_price'])) {
            $item = Item::find($data['item_id']);
            if ($item && $data['unit_price'] !== $this->prices->resolve($item, now())->unitPrice) {
                $this->guard->assertPermission($actor, 'pricing.override');
            }
        }

        try {
            DB::transaction(function () use ($actor, $order, $data) {
                $order = $this->lockForNewItems($order);
                $item = $this->sellableItem($data['item_id']);
                $price = $this->prices->resolve($item, now());

                $manual = isset($data['unit_price']) && $data['unit_price'] !== $price->unitPrice ? $data['unit_price'] : null;
                if ($manual !== null) {
                    abort_unless($actor->hasPermission('pricing.override'), 403, __('pos.errors.forbidden'));
                }

                $line = OrderItem::create([
                    'order_id' => $order->id,
                    'item_id' => $item->id,
                    'department_id' => $item->department_id,
                    'item_name' => $item->name,
                    'qty' => $data['qty'],
                    'note' => $this->cleanNote($data['note'] ?? null),
                    ...$price->lineAttributes($manual),
                    'price_overridden_by' => $manual !== null ? $actor->id : null,
                    'status' => 'draft',
                    'added_by' => $actor->id,
                    'client_uuid' => $data['client_uuid'],
                ]);

                $this->audit->record('order_item.added', $line, after: $this->lineAudit($line), context: ['order_id' => $order->id]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same request arrived twice at once; the first one recorded it.
            if (! $this->lineReplayed($order, $data['client_uuid'])) {
                throw PosConflict::because('try_again');
            }
        }

        return $order;
    }

    /**
     * Phase 7: a line taken offline by the venue agent. It keeps the price the agent showed and charged (its
     * snapshot from the cloud's price timeline); it is never re-priced. OfflineReplay compares it with today's
     * resolver and notes any difference. Same locks and idempotency as addLine.
     *
     * @param  array{line_uuid: string, item_id: int, department_id: int, item_name: string, qty: int, note?: ?string, base_price: int, unit_price: int, price_rule_id?: ?int, sponsor_id?: ?int, pricing?: ?array}  $data
     */
    public function addOfflineLine(User $actor, Order $order, array $data): OrderItem
    {
        if ($existing = OrderItem::where('client_uuid', $data['line_uuid'])->first()) {
            return $existing;
        }

        return DB::transaction(function () use ($actor, $order, $data) {
            $order = $this->lockForNewItems($order);
            $line = OrderItem::create([
                'order_id' => $order->id, 'item_id' => $data['item_id'], 'department_id' => $data['department_id'], 'item_name' => $data['item_name'],
                'qty' => $data['qty'], 'note' => $this->cleanNote($data['note'] ?? null),
                'base_price' => $data['base_price'], 'unit_price' => $data['unit_price'], 'price_rule_id' => $data['price_rule_id'] ?? null,
                'sponsor_id' => $data['sponsor_id'] ?? null, 'sponsor_share' => 0, 'pricing' => $data['pricing'] ?? null,
                'status' => 'draft', 'added_by' => $actor->id, 'client_uuid' => $data['line_uuid'],
            ]);
            $this->audit->record('order_item.added', $line, after: $this->lineAudit($line), context: ['order_id' => $order->id, 'offline' => true], actor: $actor);

            return $line;
        });
    }

    /** @param array{qty?: int, note?: ?string, unit_price?: int} $data */
    public function updateLine(User $actor, Order $order, OrderItem $line, array $data): Order
    {
        if (array_key_exists('unit_price', $data) && $data['unit_price'] !== $line->unit_price) {
            $this->guard->assertPermission($actor, 'pricing.override');
        }

        DB::transaction(function () use ($actor, $order, $line, $data) {
            $this->lockOpen($order);
            $line = $this->lockDraft($order, $line);
            $before = $this->lineAudit($line);

            if (array_key_exists('qty', $data)) {
                $line->qty = $data['qty'];
            }
            if (array_key_exists('note', $data)) {
                $line->note = $this->cleanNote($data['note']);
            }
            if (array_key_exists('unit_price', $data) && $data['unit_price'] !== $line->unit_price) {
                abort_unless($actor->hasPermission('pricing.override'), 403, __('pos.errors.forbidden'));
                // A hand-set price replaces the rule's price; setting the line back to the price the system
                // offered restores the rule.
                $offered = $line->pricing['unit_price'] ?? $line->base_price;
                $line->unit_price = $data['unit_price'];
                $line->price_overridden_by = $data['unit_price'] === $offered ? null : $actor->id;

            }

            if ($line->isDirty()) {
                $line->save();
                $this->audit->record('order_item.updated', $line, $before, $this->lineAudit($line), ['order_id' => $order->id]);
            }
        });

        return $order;
    }

    public function voidDraftLine(User $actor, Order $order, OrderItem $line): Order
    {
        DB::transaction(function () use ($actor, $order, $line) {
            $this->lockOpen($order);
            $line = $this->lockDraft($order, $line);
            $before = $this->lineAudit($line);

            $line->forceFill(['status' => 'void', 'voided_by' => $actor->id, 'voided_at' => now()])->save();
            $this->audit->record('order_item.voided', $line, $before, ['status' => 'void'], ['order_id' => $order->id, 'was' => 'draft']);
        });

        return $order;
    }

    /**
     * Sends every draft line as one batch and creates one print job per printer.
     * Stock leaves now (phase 8): each line's recipe is deducted in the same transaction, so a retried or
     * replayed Send (same client_uuid) returns the first batch and deducts nothing more.
     *
     * @param  array<string, ?int>  $recipeVersions  offline replay only: line uuid => recipe version the venue agent used
     * @param  ?string  $note  optional note for the whole send ("serve together", "allergy at this table"), printed on every ticket
     * @param  ?list<int>  $lineIds  send only these draft lines ("send this item now"); null sends every draft line
     * @return array{0: SendBatch, 1: bool} the batch and whether it was created now (false = replay)
     */
    public function send(User $actor, Order $order, string $clientUuid, array $recipeVersions = [], ?string $note = null, ?array $lineIds = null): array
    {
        if ($batch = $this->batchReplayed($order, $clientUuid)) {
            return [$batch, false];
        }

        try {
            return DB::transaction(function () use ($actor, $order, $clientUuid, $recipeVersions, $note, $lineIds) {
                $order = $this->lockOpen($order);
                if ($batch = $this->batchReplayed($order, $clientUuid)) {
                    return [$batch, false]; // the same request ran at the same moment and finished first
                }
                $drafts = $order->lines()->where('status', 'draft')
                    ->when($lineIds !== null, fn ($q) => $q->whereKey(array_map('intval', $lineIds)))
                    ->orderBy('id')->lockForUpdate()->get();
                if ($drafts->isEmpty()) {
                    throw PosConflict::because('nothing_to_send');
                }

                $routes = $this->routeToPrinters($drafts);

                $batch = SendBatch::create([
                    'order_id' => $order->id,
                    'user_id' => $actor->id,
                    'client_uuid' => $clientUuid,
                    'note' => trim((string) $note) ?: null,
                    'sent_at' => now(),
                ]);
                OrderItem::query()->whereKey($drafts->modelKeys())->update([
                    'status' => 'sent',
                    'send_batch_id' => $batch->id,
                    'updated_at' => now(),
                ]);
                $this->stock->consumeSent($actor, $drafts, $batch, $recipeVersions);

                $order->load('table', 'waiter');
                $batch->load('user');
                $sequence = $order->batches()->count();
                $jobs = [];
                foreach ($routes as $route) {
                    $job = PrintJob::create([
                        'printer_id' => $route['printer']->id,
                        'kind' => 'order',
                        'order_id' => $order->id,
                        'send_batch_id' => $batch->id,
                        'copy_no' => 0,
                        'payload' => $this->tickets->orderTicket($order, $batch, $route['printer'], $route['lines'], $sequence),
                        'status' => 'queued',
                        'created_by' => $actor->id,
                    ]);
                    // Each item remembers its ticket, so the waiter sees its own print status and can reprint it alone.
                    OrderItem::query()->whereKey($route['lines']->pluck('id')->all())->update(['print_job_id' => $job->id]);
                    $jobs[] = ['print_job_id' => $job->id, 'printer' => $route['printer']->name, 'rerouted' => $route['rerouted']];
                }

                $this->audit->record('order.sent', $order, after: [
                    'batch_id' => $batch->id,
                    'note' => $batch->note,
                    'lines' => $drafts->map(fn (OrderItem $l) => ['id' => $l->id, 'name' => $l->item_name, 'qty' => $l->qty, 'unit_price' => $l->unit_price])->all(),
                ], context: ['print_jobs' => $jobs]);

                return [$batch, true];
            });
        } catch (UniqueConstraintViolationException) {
            if ($batch = $this->batchReplayed($order, $clientUuid)) {
                return [$batch, false];
            }
            throw PosConflict::because('try_again');
        }
    }

    /** Prints the tickets of a batch again, marked "COPY n". */
    public function reprint(User $actor, Order $order, SendBatch $batch): Collection
    {
        if ($batch->order_id !== $order->id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $order, $batch) {
            Order::query()->lockForUpdate()->findOrFail($order->id);
            $originals = $batch->printJobs()->where('copy_no', 0)->with(['printer.status', 'printer.fallback.status'])->get();

            $created = $originals->map(function (PrintJob $original) use ($actor, $batch) {
                $printer = $this->usablePrinter($original->printer)
                    ?? throw ValidationException::withMessages(['batch' => __('pos.orders.printer_unavailable', ['printer' => $original->printer->name])]);
                $copy = (int) PrintJob::where('send_batch_id', $batch->id)->where('printer_id', $printer->id)->max('copy_no') + 1;

                return PrintJob::create([
                    'printer_id' => $printer->id,
                    'kind' => 'order',
                    'order_id' => $batch->order_id,
                    'send_batch_id' => $batch->id,
                    'copy_no' => $copy,
                    'payload' => [...$original->payload, 'copy' => $copy, 'printer' => $printer->name],
                    'status' => 'queued',
                    'created_by' => $actor->id,
                ]);
            });

            $this->audit->record('order.reprinted', $order, context: [
                'batch_id' => $batch->id,
                'print_jobs' => $created->map(fn (PrintJob $j) => ['print_job_id' => $j->id, 'copy_no' => $j->copy_no])->all(),
            ]);

            return $created;
        });
    }

    /**
     * Prints one sent item again, alone, on the printer it went to (or that printer's backup), headed "REPRINT".
     * The same request id twice (a double tap, a retried request) creates one ticket.
     */
    public function reprintLine(User $actor, Order $order, OrderItem $line, string $requestUuid): PrintJob
    {
        if ($line->order_id !== $order->id) {
            abort(404);
        }
        if ($existing = PrintJob::where('request_uuid', $requestUuid)->first()) {
            if ($existing->order_item_id !== $line->id) {
                throw PosConflict::because('duplicate_request');
            }

            return $existing;
        }

        try {
            return DB::transaction(function () use ($actor, $order, $line, $requestUuid) {
                Order::query()->lockForUpdate()->findOrFail($order->id);
                $line = OrderItem::query()->with(['printJob.printer.status', 'printJob.printer.fallback.status'])->findOrFail($line->id);
                if ($line->status !== 'sent' || $line->send_batch_id === null) {
                    throw PosConflict::because('item_not_sent');
                }
                if ($line->activeQty() < 1) {
                    throw PosConflict::because('item_voided');
                }

                $batch = SendBatch::with('user')->findOrFail($line->send_batch_id);
                $department = Department::query()->with(['printer.status', 'printer.fallback.status'])->find($line->department_id);
                $wanted = $line->printJob?->printer ?? $department?->printer;
                $printer = $this->usablePrinter($wanted)
                    ?? throw ValidationException::withMessages(['line' => __('pos.orders.printer_unavailable', ['printer' => $wanted?->name ?? $department?->name ?? '?'])]);

                $order->load('table', 'waiter');
                $sequence = $order->batches()->where('id', '<=', $batch->id)->count();
                $ticket = $this->tickets->orderTicket($order, $batch, $printer, collect([[
                    'department_id' => $line->department_id,
                    'department_name' => $department?->name ?? '',
                    'qty' => $line->activeQty(),
                    'name' => $line->item_name,
                    'note' => $line->note,
                ]]), $sequence);
                $copy = (int) PrintJob::where('send_batch_id', $batch->id)->where('printer_id', $printer->id)->max('copy_no') + 1;

                $job = PrintJob::create([
                    'printer_id' => $printer->id,
                    'kind' => 'order',
                    'order_id' => $order->id,
                    'send_batch_id' => $batch->id,
                    'order_item_id' => $line->id,
                    'copy_no' => $copy,
                    'request_uuid' => $requestUuid,
                    'payload' => [...$ticket, 'copy' => $copy, 'reprint' => true],
                    'status' => 'queued',
                    'created_by' => $actor->id,
                ]);

                $this->audit->record('order.item_reprinted', $order, context: [
                    'line_id' => $line->id, 'item' => $line->item_name, 'qty' => $line->activeQty(),
                    'print_job_id' => $job->id, 'printer' => $printer->name,
                ]);

                return $job;
            });
        } catch (UniqueConstraintViolationException) {
            // The same request finished first at the same moment.
            return PrintJob::where('request_uuid', $requestUuid)->firstOr(fn () => throw PosConflict::because('try_again'));
        }
    }

    /**
     * Moves an open (or billed, not yet paid) order to another table. The destination must be active and free:
     * a table that already has an active order is refused, never merged. Only the order's table changes:
     * items, prices, bills, payments, tickets, stock and history stay exactly as they are. No ticket is printed.
     * Both tables are locked (in id order, so two moves cannot deadlock); the database's one-active-order-per-table
     * index is the final guard against two moves to the same table at once.
     */
    public function transfer(User $actor, Order $order, DiningTable $to, string $reason, string $clientUuid): Order
    {
        if ($done = OrderTransfer::where('client_uuid', $clientUuid)->first()) {
            if ($done->order_id !== $order->id || $done->to_table_id !== $to->id) {
                throw PosConflict::because('duplicate_request');
            }

            return $order->refresh(); // the same request again (double tap, lost answer)
        }

        try {
            return DB::transaction(function () use ($actor, $order, $to, $reason, $clientUuid) {
                $fromId = Order::query()->whereKey($order->id)->value('dining_table_id');
                $tables = DiningTable::query()->whereKey([$fromId, $to->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($order->dining_table_id !== $fromId) {
                    throw PosConflict::because('try_again'); // moved by someone else meanwhile
                }
                [$from, $to] = [$tables[$fromId], $tables[$to->id]];

                if (! in_array($order->status, Order::ACTIVE_STATUSES, true)) {
                    throw PosConflict::because('transfer_not_active');
                }
                if ($from->id === $to->id) {
                    throw PosConflict::because('transfer_same_table');
                }
                if (! $to->active) {
                    throw PosConflict::because('table_inactive');
                }
                if ($to->activeOrder()->exists()) {
                    throw PosConflict::because('transfer_table_busy', ['table' => $to->name]);
                }

                $order->forceFill(['dining_table_id' => $to->id])->save();
                $to->forceFill(['status' => $from->status === 'free' ? 'occupied' : $from->status])->save();
                $from->forceFill(['status' => 'free'])->save();
                $transfer = OrderTransfer::create([
                    'order_id' => $order->id, 'from_table_id' => $from->id, 'to_table_id' => $to->id, 'user_id' => $actor->id,
                    'reason' => $reason, 'business_date' => BusinessDay::today(), 'client_uuid' => $clientUuid,
                ]);
                $this->audit->record('order.transferred', $order, ['table' => $from->name, 'dining_table_id' => $from->id],
                    ['table' => $to->name, 'dining_table_id' => $to->id], ['reason' => $reason, 'transfer_id' => $transfer->id]);

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // Another device put an order on that table at the same moment (the one-order-per-table index).
            throw PosConflict::because('transfer_table_busy', ['table' => $to->name]);
        }
    }

    /** Closes an order that never sent anything (opened by mistake), freeing the table. */
    public function cancelEmpty(User $actor, Order $order): Order
    {
        return DB::transaction(function () use ($actor, $order) {
            $order = $this->lockOpen($order);
            if ($order->lines()->where('status', 'sent')->exists()) {
                throw PosConflict::because('order_has_sent_items');
            }

            $drafts = $order->lines()->where('status', 'draft')->get();
            foreach ($drafts as $line) {
                $line->forceFill(['status' => 'void', 'voided_by' => $actor->id, 'voided_at' => now()])->save();
            }
            $order->forceFill(['status' => 'void', 'closed_at' => now()])->save();
            DiningTable::whereKey($order->dining_table_id)->update(['status' => 'free']);

            $this->audit->record('order.cancelled', $order, ['status' => 'open'], ['status' => 'void'], [
                'voided_drafts' => $drafts->map(fn (OrderItem $l) => ['name' => $l->item_name, 'qty' => $l->qty])->all(),
            ]);

            return $order;
        });
    }

    // ── Helpers ──

    private function nextNumber(string $businessDate): int
    {
        DB::table('order_counters')->insertOrIgnore(['business_date' => $businessDate, 'last_number' => 0]);
        $last = (int) DB::table('order_counters')->where('business_date', $businessDate)->lockForUpdate()->value('last_number');
        DB::table('order_counters')->where('business_date', $businessDate)->update(['last_number' => $last + 1]);

        return $last + 1;
    }

    /**
     * Adding items is allowed on an open order and on a billed one (the customer orders more after the bill
     * was printed). A billed order goes back to open; billing it again makes a new bill version, or an extra
     * bill if payments have started (plan §5 step 5). Paid and cancelled orders stay closed.
     */
    private function lockForNewItems(Order $order): Order
    {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        if ($locked->status === 'billed') {
            $locked->forceFill(['status' => 'open'])->save();
            DiningTable::whereKey($locked->dining_table_id)->update(['status' => 'occupied']);
            $this->audit->record('order.reopened', $locked, ['status' => 'billed'], ['status' => 'open'], ['reason' => 'items added after billing']);
        } elseif (! $locked->isOpen()) {
            throw PosConflict::because('order_not_open');
        }

        return $locked;
    }

    private function lockOpen(Order $order): Order
    {
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        if (! $locked->isOpen()) {
            throw PosConflict::because('order_not_open');
        }

        return $locked;
    }

    private function lockDraft(Order $order, OrderItem $line): OrderItem
    {
        $locked = OrderItem::query()->lockForUpdate()->findOrFail($line->id);
        if ($locked->order_id !== $order->id) {
            abort(404);
        }
        if ($locked->status !== 'draft') {
            throw PosConflict::because($locked->status === 'sent' ? 'line_already_sent' : 'line_void');
        }

        return $locked;
    }

    private function sellableItem(int $itemId): Item
    {
        $item = Item::query()->with(['category.menu', 'department'])->find($itemId);

        if ($item === null || ! $item->active || ! $item->category->active || ! $item->category->menu->active || ! $item->department->active) {
            throw ValidationException::withMessages(['item_id' => __('pos.orders.item_unavailable')]);
        }

        return $item;
    }

    private function lineReplayed(Order $order, string $clientUuid): bool
    {
        $existing = OrderItem::where('client_uuid', $clientUuid)->first(['id', 'order_id']);
        if ($existing && $existing->order_id !== $order->id) {
            throw PosConflict::because('duplicate_request');
        }

        return $existing !== null;
    }

    private function batchReplayed(Order $order, string $clientUuid): ?SendBatch
    {
        $batch = SendBatch::where('client_uuid', $clientUuid)->first();
        if ($batch && $batch->order_id !== $order->id) {
            throw PosConflict::because('duplicate_request');
        }

        return $batch;
    }

    /**
     * Groups lines by the printer of their department. If that printer is turned off, its backup is used.
     * A department without a working printer stops the Send: a ticket must never be lost silently.
     *
     * @param  Collection<int, OrderItem>  $lines
     * @return list<array{printer: Printer, rerouted: bool, lines: Collection<int, array<string, mixed>>}>
     */
    private function routeToPrinters(Collection $lines): array
    {
        $departments = Department::query()->with(['printer.status', 'printer.fallback.status'])->findMany($lines->pluck('department_id')->unique())->keyBy('id');
        $routes = [];
        $unroutable = [];

        foreach ($lines as $line) {
            $department = $departments[$line->department_id];
            $printer = $this->usablePrinter($department->printer);
            if ($printer === null) {
                $unroutable[$department->id] = $department->name;

                continue;
            }

            $routes[$printer->id] ??= ['printer' => $printer, 'rerouted' => $printer->id !== $department->printer_id, 'lines' => collect()];
            $routes[$printer->id]['lines']->push([
                'id' => $line->id,
                'department_id' => $department->id,
                'department_name' => $department->name,
                'qty' => $line->qty,
                'name' => $line->item_name,
                'note' => $line->note,
            ]);
        }

        if ($unroutable !== []) {
            throw ValidationException::withMessages([
                'send' => __('pos.orders.no_printer', ['departments' => implode(', ', $unroutable)]),
            ]);
        }

        return array_values($routes);
    }

    private function usablePrinter(?Printer $printer): ?Printer
    {
        return PrinterRouter::usable($printer);
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }

    /** @return array<string, mixed> */
    private function lineAudit(OrderItem $line): array
    {
        return $line->only(['item_id', 'item_name', 'qty', 'note', 'base_price', 'unit_price', 'price_overridden_by', 'price_rule_id', 'status']);
    }
}
