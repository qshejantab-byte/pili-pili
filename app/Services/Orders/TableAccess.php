<?php

namespace App\Services\Orders;

use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Who may work on which table (POS_REBUILD_PLAN.md §5.1):
 * - tables.view_all: every table;
 * - tables.view_assigned: only tables currently assigned to the user.
 * The waiter of an order keeps access to it. orders.view_all can see (not change) any order.
 */
final class TableAccess
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function canServe(User $user, DiningTable $table): bool
    {
        if ($user->hasPermission('tables.view_all')) {
            return true;
        }

        return $user->hasPermission('tables.view_assigned')
            && $table->currentAssignment()->where('user_id', $user->id)->exists();
    }

    public function canWork(User $user, Order $order): bool
    {
        return ($order->waiter_id === $user->id && $user->active) || $this->canServe($user, $order->table);
    }

    public function canView(User $user, Order $order): bool
    {
        return $user->hasPermission('orders.view_all') || $this->canWork($user, $order);
    }

    public function assertServe(User $user, DiningTable $table): void
    {
        if (! $this->canServe($user, $table)) {
            $this->deny($user, ['dining_table_id' => $table->id]);
        }
    }

    public function assertWork(User $user, Order $order): void
    {
        if (! $this->canWork($user, $order)) {
            $this->deny($user, ['order_id' => $order->id, 'dining_table_id' => $order->dining_table_id]);
        }
    }

    public function assertView(User $user, Order $order): void
    {
        if (! $this->canView($user, $order)) {
            $this->deny($user, ['order_id' => $order->id]);
        }
    }

    /** @param array<string, mixed> $context */
    private function deny(User $user, array $context): never
    {
        $this->audit->record('access.denied', context: ['reason' => 'not_your_table', ...$context], actor: $user);

        throw new HttpException(403, __('pos.errors.not_your_table'));
    }
}
