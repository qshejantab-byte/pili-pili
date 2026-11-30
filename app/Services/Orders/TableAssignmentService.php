<?php

namespace App\Services\Orders;

use App\Models\DiningTable;
use App\Models\Order;
use App\Models\TableAssignment;
use App\Models\User;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives tables to waiters (POS_REBUILD_PLAN.md §5.1).
 * - tables.assign: give a table nobody serves, or take a table back.
 * - tables.transfer: move a table that another waiter serves; its open order moves with it.
 * Each table has at most one current waiter (enforced by the database).
 */
final class TableAssignmentService
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** Users who can be given tables: active, can take orders and see assigned tables. */
    public static function eligibleWaiters(): Collection
    {
        return User::query()->where('active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $u->hasPermission('orders.create')
                && ($u->hasPermission('tables.view_assigned') || $u->hasPermission('tables.view_all')))
            ->values();
    }

    /** @param list<int> $tableIds */
    public function assign(User $actor, User $waiter, array $tableIds): void
    {
        if (! self::eligibleWaiters()->contains('id', $waiter->id)) {
            throw ValidationException::withMessages(['user_id' => __('pos.orders.not_a_waiter')]);
        }

        // Permission checks happen before the transaction so an audited denial is kept.
        $current = TableAssignment::query()->whereIn('dining_table_id', $tableIds)->whereNull('ended_at')->get()->keyBy('dining_table_id');
        if ($current->contains(fn (TableAssignment $a) => $a->user_id !== $waiter->id)) {
            $this->guard->assertPermission($actor, 'tables.transfer');
        } else {
            $this->guard->assertPermission($actor, 'tables.assign');
        }

        DB::transaction(function () use ($actor, $waiter, $tableIds) {
            $tables = DiningTable::query()->whereKey($tableIds)->orderBy('id')->lockForUpdate()->get();
            if ($tables->count() !== count(array_unique($tableIds))) {
                throw ValidationException::withMessages(['table_ids' => __('validation.exists', ['attribute' => 'table_ids'])]);
            }

            foreach ($tables as $table) {
                $current = $table->currentAssignment()->first();
                if ($current?->user_id === $waiter->id) {
                    continue;
                }

                if ($current) {
                    $this->end($current, $actor);
                }
                TableAssignment::create([
                    'dining_table_id' => $table->id,
                    'user_id' => $waiter->id,
                    'assigned_by' => $actor->id,
                    'started_at' => now(),
                ]);

                $order = Order::query()->where('dining_table_id', $table->id)->whereIn('status', Order::ACTIVE_STATUSES)->lockForUpdate()->first();
                if ($current && $order && $order->waiter_id !== $waiter->id) {
                    $before = $order->waiter_id;
                    $order->forceFill(['waiter_id' => $waiter->id])->save();
                    $this->audit->record('order.waiter_changed', $order, ['waiter_id' => $before], ['waiter_id' => $waiter->id], ['reason' => 'table_transfer']);
                }

                $this->audit->record($current ? 'table.transferred' : 'table.assigned', $table,
                    $current ? ['user_id' => $current->user_id] : null,
                    ['user_id' => $waiter->id],
                    ['table' => $table->name]);
            }
        });
    }

    /** @param list<int> $tableIds */
    public function release(User $actor, array $tableIds): void
    {
        DB::transaction(function () use ($actor, $tableIds) {
            $assignments = TableAssignment::query()->with('table')->whereIn('dining_table_id', $tableIds)->whereNull('ended_at')->lockForUpdate()->get();
            foreach ($assignments as $assignment) {
                $this->end($assignment, $actor);
                $this->audit->record('table.released', $assignment->table, ['user_id' => $assignment->user_id], ['user_id' => null]);
            }
        });
    }

    private function end(TableAssignment $assignment, User $actor): void
    {
        $assignment->forceFill(['ended_at' => now(), 'ended_by' => $actor->id])->save();
    }
}
