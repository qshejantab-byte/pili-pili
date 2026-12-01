<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Menu;
use App\Models\OrderItem;
use App\Models\VoidReason;
use App\Services\Orders\PriceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only data for the waiter screens: the tables I may serve, and the menu I can sell from. */
class PosController extends Controller
{
    public function tables(Request $request): JsonResponse
    {
        $user = $request->user();
        $seeAll = $user->hasPermission('tables.view_all');

        $tables = DiningTable::query()
            ->where('active', true)
            ->with(['currentAssignment.user:id,name', 'activeOrder.waiter:id,name'])
            ->orderBy('area')->orderBy('name')
            ->get()
            ->filter(fn (DiningTable $t) => $seeAll
                || $t->currentAssignment?->user_id === $user->id
                || $t->activeOrder?->waiter_id === $user->id)
            ->values();

        $orderIds = $tables->pluck('activeOrder.id')->filter()->all();
        $sums = OrderItem::query()
            ->whereIn('order_id', $orderIds)
            ->where('status', '!=', 'void')
            ->groupBy('order_id')
            ->select('order_id', DB::raw('SUM((qty - voided_qty) * unit_price) AS total'), DB::raw("SUM(status = 'draft') AS drafts"))
            ->get()
            ->keyBy('order_id');

        return response()->json(['data' => $tables->map(function (DiningTable $t) use ($user, $sums) {
            $order = $t->activeOrder;
            $sum = $order ? $sums->get($order->id) : null;

            return [
                'id' => $t->id,
                'name' => $t->name,
                'area' => $t->area,
                'seats' => $t->seats,
                'status' => $t->status,
                'waiter' => $t->currentAssignment?->user?->only(['id', 'name']),
                'mine' => $t->currentAssignment?->user_id === $user->id || $order?->waiter_id === $user->id,
                'order' => $order ? [
                    'id' => $order->id,
                    'number' => $order->number,
                    'status' => $order->status,
                    'waiter' => $order->waiter->only(['id', 'name']),
                    'opened_at' => $order->opened_at->toIso8601String(),
                    'total' => (int) ($sum->total ?? 0),
                    'draft_count' => (int) ($sum->drafts ?? 0),
                ] : null,
            ];
        })]);
    }

    /** Active void reasons, for voiding sent items. */
    public function voidReasons(): JsonResponse
    {
        return response()->json(['data' => VoidReason::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])]);
    }

    /** Only what can be sold now: active menus, categories, items and departments, at the price right now (rules included). */
    public function menu(PriceResolver $prices): JsonResponse
    {
        $now = now();
        $menus = Menu::query()
            ->where('active', true)
            ->with(['categories' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->orderBy('name'),
                'categories.items' => fn ($q) => $q->where('active', true)
                    ->whereHas('department', fn ($d) => $d->where('active', true))
                    ->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')
            ->get();

        $prices = $prices->resolveMany($menus->flatMap(fn (Menu $m) => $m->categories->flatMap->items), $now);

        $data = $menus->map(fn (Menu $m) => [
            'id' => $m->id,
            'name' => $m->name,
            'categories' => $m->categories->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $c->items->map(fn (Item $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    ...$prices[$i->id]->forMenu(),
                    'department_id' => $i->department_id,
                ])->values(),
            ])->filter(fn ($c) => $c['items']->isNotEmpty())->values(),
        ])->filter(fn ($m) => $m['categories']->isNotEmpty())->values();

        // Prices depend on the time: the client refreshes the menu regularly and the server prices every line itself.
        return response()->json(['data' => $data, 'priced_at' => $now->toIso8601String()]);
    }
}
