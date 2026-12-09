<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\BusinessDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Front office "Orders" (owner decision, 2026-12-09): the orders of one business day, live.
 * - With orders.view_all (Manager, Cashier, the Owner): everyone's orders, with the waiter's name.
 * - Otherwise: only the orders the person serves (orders.waiter_id), the same attribution as Reports → By staff.
 */
class DayOrdersController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);
        $today = BusinessDay::today();
        $date = $data['date'] ?? $today;
        $user = $request->user();
        $all = $user->hasPermission('orders.view_all');

        $orders = Order::query()
            ->with(['table:id,name', 'waiter:id,name', 'lines' => fn ($q) => $q->where('status', '!=', 'void')->orderBy('id')])
            ->whereDate('business_date', $date)
            ->when(! $all, fn ($q) => $q->where('waiter_id', $user->id))
            ->orderByDesc('opened_at')->orderByDesc('id')
            ->get();
        $bills = Bill::query()->whereIn('order_id', $orders->modelKeys())->whereIn('status', ['open', 'paid'])
            ->selectRaw('order_id, SUM(total) as total')->groupBy('order_id')->pluck('total', 'order_id');

        return response()->json([
            'date' => $date,
            'today' => $today,
            'all' => $all,
            'orders' => $orders->map(function (Order $o) use ($bills) {
                $sent = $o->lines->where('status', 'sent')->filter(fn (OrderItem $l) => $l->activeQty() > 0);

                return [
                    'id' => $o->id,
                    'number' => $o->number,
                    'status' => $o->status,
                    'table' => $o->table?->name,
                    'waiter' => ['id' => $o->waiter_id, 'name' => $o->waiter?->name],
                    'opened_at' => $o->opened_at->toIso8601String(),
                    'closed_at' => $o->closed_at?->toIso8601String(),
                    'items' => $sent->map(fn (OrderItem $l) => ['name' => $l->item_name, 'qty' => $l->activeQty()])->values(),
                    'not_sent' => $o->lines->where('status', 'draft')->count(),
                    'amount' => $sent->sum(fn (OrderItem $l) => $l->lineTotal()),
                    'bill_total' => isset($bills[$o->id]) ? (int) $bills[$o->id] : null,
                ];
            })->values(),
        ]);
    }
}
