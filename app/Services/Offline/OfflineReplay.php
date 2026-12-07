<?php

namespace App\Services\Offline;

use App\Exceptions\PosConflict;
use App\Models\Agent;
use App\Models\Bill;
use App\Models\Device;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\BillingService;
use App\Services\Billing\PaymentService;
use App\Services\Orders\OrderService;
use App\Services\Orders\PriceResolver;
use App\Services\Orders\TableAccess;
use App\Services\Orders\VoidService;
use App\Support\BusinessDay;
use App\Support\ReplayContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Replays what the venue agent recorded during an internet outage, through the same services the online POS uses.
 *
 * - Exactly once: op_id is unique. The SyncOperation row is written in the same database transaction as the
 *   operation, so "applied" is only ever reported after the commit; a retried (lost-answer) request gets the
 *   stored result back and changes nothing.
 * - Original time, business date and person: ReplayContext sets the clock to occurred_at and the audit actor to
 *   the user who did it. The business date must match the one recorded offline.
 * - Nothing is forced and no price is changed to make it fit: anything that cannot be applied safely is kept as a
 *   "conflict" with its full payload, for a manager to retry, apply anyway (where that is allowed) or dismiss.
 */
final class OfflineReplay
{
    public const TYPES = ['order.open', 'order.add_line', 'order.update_line', 'order.remove_line', 'order.send', 'order.void_sent', 'order.transfer',
        'bill.create', 'payment.cash', 'auth.login', 'auth.login_failed'];

    private const PERMISSION = [
        'order.open' => 'orders.create', 'order.add_line' => 'orders.create', 'order.update_line' => 'orders.edit_draft',
        'order.remove_line' => 'orders.void_draft', 'order.send' => 'orders.send', 'order.void_sent' => 'orders.void_sent', 'order.transfer' => 'orders.transfer',
        'bill.create' => 'bills.print', 'payment.cash' => 'payments.take',
    ];

    /** Conflicts a manager may override ("apply anyway"): the sale happened at the venue. */
    public const FORCEABLE = ['actor_revoked', 'device_revoked', 'permission', 'table_access', 'item_unavailable', 'table_busy'];

    public function __construct(
        private readonly OrderService $orders,
        private readonly BillingService $billing,
        private readonly PaymentService $payments,
        private readonly TableAccess $access,
        private readonly PriceResolver $prices,
        private readonly AuditLogger $audit,
        private readonly VoidService $voids,
    ) {}

    /**
     * @param  array<string, mixed>  $op
     * @return array{op_id: string, status: string, conflict?: ?string, message?: ?string, result?: ?array}
     */
    public function apply(Agent $agent, array $op): array
    {
        $opId = (string) ($op['op_id'] ?? '');
        if ($existing = SyncOperation::where('op_id', $opId)->first()) {
            return $this->answer($existing); // already received: same answer, nothing done again
        }
        $v = Validator::make($op, [
            'op_id' => ['required', 'uuid'], 'sequence' => ['required', 'integer', 'min:1'], 'type' => ['required', Rule::in(self::TYPES)],
            'occurred_at' => ['required', 'date'], 'business_date' => ['required', 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer'], 'device_id' => ['nullable', 'integer'], 'payload' => ['present', 'array'],
        ]);
        if ($v->fails()) {
            if (! $v->errors()->has('op_id') && ! $v->errors()->has('sequence') && ! $v->errors()->has('occurred_at') && ! $v->errors()->has('business_date')) {
                return $this->answer($this->record($agent, $op, 'rejected', 'invalid', $v->errors()->first()));
            }

            return ['op_id' => $opId, 'status' => 'rejected', 'message' => $v->errors()->first()]; // cannot even be stored
        }

        return $this->answer($this->attempt($agent, $op, null, []));
    }

    /** A manager retries a conflict, optionally overriding the forceable checks listed in $force. */
    public function resolve(User $manager, SyncOperation $op, bool $force, ?string $note): SyncOperation
    {
        if ($op->status !== 'conflict') {
            throw PosConflict::because('sync_not_conflict');
        }
        $kinds = $force && in_array($op->conflict, self::FORCEABLE, true) ? [$op->conflict] : [];
        $done = $this->attempt(Agent::findOrFail($op->agent_id), $this->asArray($op), $op, $kinds);
        $this->audit->record($done->status === 'applied' ? 'sync.conflict_applied' : 'sync.conflict_retried', $done,
            ['status' => 'conflict', 'conflict' => $op->conflict], ['status' => $done->status, 'conflict' => $done->conflict, 'forced' => $kinds],
            ['note' => $note], $manager);

        // Operations that waited on this one (e.g. lines of an order that was in conflict) can go through now.
        if ($done->status === 'applied') {
            SyncOperation::query()->where('agent_id', $op->agent_id)->where('status', 'conflict')->where('conflict', 'missing_reference')
                ->where('sequence', '>', $op->sequence)->orderBy('sequence')->get()
                ->each(fn (SyncOperation $next) => $this->attempt(Agent::findOrFail($next->agent_id), $this->asArray($next), $next, []));
        }

        return $done;
    }

    public function dismiss(User $manager, SyncOperation $op, string $note): SyncOperation
    {
        return DB::transaction(function () use ($manager, $op, $note) {
            $op = SyncOperation::query()->lockForUpdate()->findOrFail($op->id);
            if ($op->status !== 'conflict') {
                throw PosConflict::because('sync_not_conflict');
            }
            $op->forceFill(['status' => 'dismissed', 'resolved_by' => $manager->id, 'resolved_at' => now(), 'resolution_note' => $note])->save();
            $this->audit->record('sync.conflict_dismissed', $op, ['status' => 'conflict'], ['status' => 'dismissed'], ['note' => $note, 'type' => $op->type], $manager);

            return $op;
        });
    }

    /** @param list<string> $force */
    private function attempt(Agent $agent, array $op, ?SyncOperation $existing, array $force): SyncOperation
    {
        try {
            return DB::transaction(function () use ($agent, $op, $existing, $force) {
                $notes = [];
                $result = $this->run($op, $force, $notes);

                return $this->record($agent, $op, 'applied', null, null, $result, $notes, $existing);
            });
        } catch (OfflineConflict $e) {
            return $this->record($agent, $op, 'conflict', $e->kind, $e->getMessage(), null, [], $existing);
        } catch (PosConflict $e) {
            return $this->record($agent, $op, 'conflict', 'pos_'.$e->reason, $e->getMessage(), null, [], $existing);
        } catch (ValidationException $e) {
            return $this->record($agent, $op, 'conflict', 'invalid', collect($e->errors())->flatten()->first(), null, [], $existing);
        } catch (AuthorizationException|HttpException $e) {
            return $this->record($agent, $op, 'conflict', 'permission', $e->getMessage() ?: 'Not allowed', null, [], $existing);
        } catch (QueryException $e) {
            // The same operation delivered twice at the same moment: this copy's work was rolled back, the first one counts.
            if (($e->errorInfo[1] ?? null) === 1062 && ($first = SyncOperation::where('op_id', $op['op_id'])->first())) {
                return $first;
            }
            throw $e;
        }
        // Anything else (lost database connection, deadlock…) is not recorded: the agent sends it again later.
    }

    /**
     * @param  list<string>  $force
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private function run(array $op, array $force, array &$notes): array
    {
        $p = $op['payload'];
        $at = CarbonImmutable::parse($op['occurred_at'])->setTimezone(BusinessDay::TIMEZONE);
        if (in_array($op['type'], ['auth.login', 'auth.login_failed'], true)) {
            return $this->authEvent($op, $at);
        }

        $user = User::find($op['user_id']) ?? throw new OfflineConflict('unknown_user', 'The person who did this is not known here.');
        $check = fn (string $kind, bool $ok, string $message) => $ok || in_array($kind, $force, true) ? null : throw new OfflineConflict($kind, $message);
        $check('actor_revoked', $user->active, "{$user->name} was switched off before this was synchronised.");
        if (! $user->active) {
            // A manager chose to apply it anyway: replay as the person was when they did it. In memory only:
            // the attribute is marked unchanged, so the account itself stays switched off.
            $user->forceFill(['active' => true])->syncOriginalAttribute('active');
        }
        $device = $op['device_id'] ? Device::find($op['device_id']) : null;
        $check('device_revoked', $device !== null && $device->active, 'The device was removed or switched off.');
        // The role's permissions, whether or not the person is still active (that is the actor_revoked check above).
        $check('permission', in_array(self::PERMISSION[$op['type']], $user->effectivePermissions(), true), "{$user->name} is no longer allowed to do this.");

        return ReplayContext::run($at, $user, $op['op_id'], array_map('intval', $p['printed_printer_ids'] ?? []), function () use ($op, $p, $user, $check, &$notes) {
            if (BusinessDay::today() !== $op['business_date']) {
                throw new OfflineConflict('business_date', "Recorded on business day {$op['business_date']}, which can no longer take entries.");
            }

            return match ($op['type']) {
                'order.open' => $this->openOrder($user, $p, $check),
                'order.add_line' => $this->addLine($user, $p, $check, $notes),
                'order.update_line' => $this->updateLine($user, $p),
                'order.remove_line' => $this->removeLine($user, $p),
                'order.send' => $this->send($user, $p, $notes),
                'order.void_sent' => $this->voidSent($user, $p, $check),
                'order.transfer' => $this->transfer($user, $p, $check),
                'bill.create' => $this->createBill($user, $p),
                'payment.cash' => $this->payCash($user, $p),
            };
        });
    }

    private function openOrder(User $user, array $p, callable $check): array
    {
        $table = DiningTable::find($p['table_id'] ?? 0) ?? throw new OfflineConflict('missing_reference', 'The table no longer exists.');
        $check('table_access', $this->access->canServe($user, $table), "{$user->name} no longer serves {$table->name}.");
        $active = $table->activeOrder()->first();
        if ($active && $active->client_uuid !== $p['order_uuid']) {
            // Someone opened this table in the cloud during the outage. Applying anyway adds the offline items to it.
            $check('table_busy', false, "{$table->name} already has order #{$active->number}.");
            $this->ref('order', $p['order_uuid'], $active->id);

            return ['order_id' => $active->id, 'number' => $active->number, 'merged' => true];
        }
        [$order] = $this->orders->open($user, $table, $p['order_uuid']);
        $this->ref('order', $p['order_uuid'], $order->id);

        return ['order_id' => $order->id, 'number' => $order->number];
    }

    /** @param list<string> $notes */
    private function addLine(User $user, array $p, callable $check, array &$notes): array
    {
        $order = $this->order($p['order'] ?? []);
        $item = Item::find($p['item_id'] ?? 0) ?? throw new OfflineConflict('missing_reference', 'The item no longer exists.');
        $check('item_unavailable', $item->active, "{$item->name} is no longer on sale.");
        $check('table_access', $this->access->canWork($user, $order), "{$user->name} no longer serves this table.");
        $data = Validator::validate($p, [
            'line_uuid' => ['required', 'uuid'], 'qty' => ['required', 'integer', 'between:1,'.OrderItem::MAX_QTY], 'note' => ['nullable', 'string', 'max:120'],
            'department_id' => ['required', 'integer'], 'item_name' => ['required', 'string', 'max:80'],
            'base_price' => ['required', 'integer', 'min:0'], 'unit_price' => ['required', 'integer', 'min:0'],
            'price_rule_id' => ['nullable', 'integer', 'exists:price_rules,id'], 'sponsor_id' => ['nullable', 'integer', 'exists:sponsors,id'], 'pricing' => ['nullable', 'array'],
        ]);
        $line = $this->orders->addOfflineLine($user, $order, [...$data, 'item_id' => $item->id]);
        $this->ref('line', $data['line_uuid'], $line->id);

        // The price is the one shown and charged offline. If the cloud would price it differently now, say so.
        $now = $this->prices->resolve($item, now())->unitPrice;
        if ($now !== $data['unit_price']) {
            $notes[] = "Price kept as charged offline: {$data['unit_price']} (the cloud price at that moment is {$now}).";
        }

        return ['order_id' => $order->id, 'line_id' => $line->id];
    }

    private function updateLine(User $user, array $p): array
    {
        $line = $this->line($p['line'] ?? []);
        $data = Validator::validate($p, ['qty' => ['sometimes', 'integer', 'between:1,'.OrderItem::MAX_QTY], 'note' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $this->orders->updateLine($user, Order::findOrFail($line->order_id), $line, $data);

        return ['line_id' => $line->id];
    }

    private function removeLine(User $user, array $p): array
    {
        $line = $this->line($p['line'] ?? []);
        $this->orders->voidDraftLine($user, Order::findOrFail($line->order_id), $line);

        return ['line_id' => $line->id];
    }

    /**
     * Phase 8: the agent says which recipe version each line used offline ("recipes": line uuid => version id or
     * null). Stock is deducted with exactly that version, so the cloud records what the venue really used even if
     * the recipe was edited during the outage. An older agent sends no map: the current recipe is used.
     */
    private function send(User $user, array $p, array &$notes): array
    {
        $order = $this->order($p['order'] ?? []);
        $recipes = array_map(fn ($v) => $v === null ? null : (int) $v, is_array($p['recipes'] ?? null) ? $p['recipes'] : []);
        foreach (OrderItem::with('item:id,recipe_version_id')->whereIn('client_uuid', array_keys($recipes))->get() as $line) {
            if ($line->item?->recipe_version_id !== $recipes[$line->client_uuid]) {
                $notes[] = "Stock for {$line->item_name} used the recipe in force offline; the recipe has changed since.";
            }
        }
        $note = is_string($p['note'] ?? null) ? mb_substr(trim($p['note']), 0, 200) : null;
        [$batch] = $this->orders->send($user, $order, (string) ($p['send_uuid'] ?? ''), $recipes, $note);

        return ['order_id' => $order->id, 'batch_id' => $batch->id];
    }

    /** A void of sent units made at the venue: the same rules as online (reason, stock choice only for counted stock). */
    private function voidSent(User $user, array $p, callable $check): array
    {
        $line = $this->line($p['line'] ?? []);
        $order = Order::findOrFail($line->order_id);
        $data = Validator::validate($p, [
            'void_uuid' => ['required', 'uuid'], 'qty' => ['required', 'integer', 'min:1', 'max:999'],
            'void_reason_id' => ['nullable', 'integer'], 'reason_text' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'], 'disposition' => ['nullable', Rule::in(['return_to_stock', 'waste'])],
        ]);
        $check('table_access', $this->access->canWork($user, $order), "{$user->name} no longer serves this table.");
        [$void] = $this->voids->voidSent($user, $order, $line, [...$data, 'client_uuid' => $data['void_uuid']]);

        return ['order_id' => $order->id, 'void_id' => $void->id];
    }

    /**
     * A move to a free table made at the venue. If someone opened that table in the cloud during the outage the
     * move is a conflict (orders are never merged); a manager decides.
     */
    private function transfer(User $user, array $p, callable $check): array
    {
        $order = $this->order($p['order'] ?? []);
        $to = DiningTable::find($p['table_id'] ?? 0) ?? throw new OfflineConflict('missing_reference', 'The table no longer exists.');
        $data = Validator::validate($p, ['transfer_uuid' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $check('table_access', $this->access->canWork($user, $order) && $this->access->canServe($user, $to), "{$user->name} no longer serves one of the tables.");
        $this->orders->transfer($user, $order, $to, trim($data['reason']), $data['transfer_uuid']);

        return ['order_id' => $order->id, 'table_id' => $to->id];
    }

    private function createBill(User $user, array $p): array
    {
        $order = $this->order($p['order'] ?? []);
        [, $created] = $this->billing->bill($user, $order, ['client_uuid' => $p['bill_uuid'], 'locale' => $p['locale'] ?? null, 'print' => true]);
        $bill = $created[0] ?? Bill::where('client_uuid', $p['bill_uuid'])->first() ?? throw new OfflineConflict('bill_differs', 'The bill could not be made the same way as offline.');
        if (count($created) > 1 || $bill->total !== (int) ($p['total'] ?? -1)) {
            throw new OfflineConflict('bill_differs', "The bill printed offline came to {$p['total']}; the cloud makes it {$bill->total}. Check the order before applying.");
        }
        $this->ref('bill', $p['bill_uuid'], $bill->id);

        return ['bill_id' => $bill->id, 'number' => $bill->number];
    }

    private function payCash(User $user, array $p): array
    {
        $bill = $this->bill($p['bill'] ?? []);
        $data = Validator::validate($p, [
            'payment_uuid' => ['required', 'uuid'], 'amount' => ['required', 'integer', 'min:1'], 'tendered' => ['required', 'integer', 'min:1'], 'tip' => ['sometimes', 'integer', 'min:0'],
        ]);
        [$payment] = $this->payments->record($user, $bill, [
            'method' => 'cash', 'amount' => $data['amount'], 'tendered' => $data['tendered'], 'tip' => $data['tip'] ?? 0, 'client_uuid' => $data['payment_uuid'],
        ]);
        $this->ref('payment', $data['payment_uuid'], $payment->id);

        return ['payment_id' => $payment->id, 'bill_id' => $bill->id];
    }

    private function authEvent(array $op, CarbonImmutable $at): array
    {
        $user = isset($op['user_id']) ? User::find($op['user_id']) : null;
        $this->audit->record($op['type'] === 'auth.login' ? 'auth.offline_login' : 'auth.offline_login_failed', $user, null,
            ['at' => $at->toIso8601String(), 'username' => mb_substr((string) ($op['payload']['username'] ?? ''), 0, 60), 'locked' => (bool) ($op['payload']['locked'] ?? false)],
            ['device_id' => $op['device_id'] ?? null, 'offline_op' => $op['op_id']], $user);

        return [];
    }

    // ── References: an offline record is found by the uuid it was given at the venue ──

    private function order(array $ref): Order
    {
        $id = $ref['id'] ?? (isset($ref['uuid']) ? ($this->refId('order', $ref['uuid']) ?? Order::where('client_uuid', $ref['uuid'])->value('id')) : null);

        return ($id ? Order::find($id) : null) ?? throw new OfflineConflict('missing_reference', 'The order this belongs to is not in the cloud (it may itself be in conflict).');
    }

    private function line(array $ref): OrderItem
    {
        $id = $ref['id'] ?? (isset($ref['uuid']) ? ($this->refId('line', $ref['uuid']) ?? OrderItem::where('client_uuid', $ref['uuid'])->value('id')) : null);

        return ($id ? OrderItem::find($id) : null) ?? throw new OfflineConflict('missing_reference', 'The item line this changes is not in the cloud.');
    }

    private function bill(array $ref): Bill
    {
        $id = $ref['id'] ?? (isset($ref['uuid']) ? ($this->refId('bill', $ref['uuid']) ?? Bill::where('client_uuid', $ref['uuid'])->value('id')) : null);

        return ($id ? Bill::find($id) : null) ?? throw new OfflineConflict('missing_reference', 'The bill this pays is not in the cloud.');
    }

    private function ref(string $kind, string $uuid, int $id): void
    {
        DB::table('sync_refs')->insertOrIgnore(['kind' => $kind, 'uuid' => $uuid, 'cloud_id' => $id, 'created_at' => now()]);
    }

    private function refId(string $kind, string $uuid): ?int
    {
        return DB::table('sync_refs')->where('kind', $kind)->where('uuid', $uuid)->value('cloud_id');
    }

    // ── Recording ──

    /** @param list<string> $notes */
    private function record(Agent $agent, array $op, string $status, ?string $conflict, ?string $message, ?array $result = null, array $notes = [], ?SyncOperation $existing = null): SyncOperation
    {
        $values = ['status' => $status, 'conflict' => $conflict, 'message' => $message ? mb_substr($message, 0, 255) : null, 'result' => $result, 'notes' => $notes ?: null];
        if ($existing) {
            $existing->forceFill([...$values, 'attempts' => $existing->attempts + 1])->save();

            return $existing;
        }

        try {
            return SyncOperation::create([
                ...$values,
                'op_id' => $op['op_id'], 'agent_id' => $agent->id, 'device_id' => Device::whereKey($op['device_id'] ?? 0)->exists() ? $op['device_id'] : null,
                'user_id' => $op['user_id'] ?? null, 'sequence' => $op['sequence'], 'type' => mb_substr((string) $op['type'], 0, 30),
                'payload' => $op['payload'] ?? [], 'occurred_at' => CarbonImmutable::parse($op['occurred_at'])->setTimezone(BusinessDay::TIMEZONE),
                'business_date' => $op['business_date'],
            ]);
        } catch (QueryException $e) {
            // Two deliveries of the same operation at the same moment: the first one's row wins. When this copy was
            // applied, the error must reach attempt() so the transaction (and its work) is rolled back.
            if ($status === 'applied') {
                throw $e;
            }

            return SyncOperation::where('op_id', $op['op_id'])->first() ?? throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function asArray(SyncOperation $op): array
    {
        return ['op_id' => $op->op_id, 'sequence' => $op->sequence, 'type' => $op->type, 'occurred_at' => $op->occurred_at->toIso8601String(),
            'business_date' => $op->business_date->toDateString(), 'user_id' => $op->user_id, 'device_id' => $op->device_id, 'payload' => $op->payload];
    }

    /** @return array{op_id: string, status: string, conflict: ?string, message: ?string, result: ?array} */
    private function answer(SyncOperation $op): array
    {
        return ['op_id' => $op->op_id, 'status' => $op->status, 'conflict' => $op->conflict, 'message' => $op->message, 'result' => $op->result, 'notes' => $op->notes];
    }
}
