<?php

namespace App\Services\Offline;

use App\Models\Agent;
use App\Models\Bill;
use App\Models\Category;
use App\Models\DayClose;
use App\Models\Department;
use App\Models\Device;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\PriceRule;
use App\Models\Printer;
use App\Models\RecipeVersion;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\StockItem;
use App\Models\User;
use App\Models\VoidReason;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\PriceResolver;
use App\Support\BusinessDay;
use App\Support\Money;
use App\Support\Qty;
use App\Support\StockUnits;
use Carbon\CarbonImmutable;

/**
 * What the venue agent keeps so the venue can work through an internet outage (POS_REBUILD_PLAN.md §2.1):
 * settings, active users (PIN hashes and effective permissions, never plain PINs), registered devices, tables
 * and assignments, the menu with prices computed here by PriceResolver for the next 72 hours, printers and
 * routing, open till shifts, void reasons, and the open orders with their bills.
 *
 * Users who are switched off are simply absent, so the agent refuses them once it has this snapshot.
 */
final class OfflineSnapshot
{
    public const HORIZON_HOURS = 72;

    public function __construct(private readonly PriceResolver $prices) {}

    /** @return array<string, mixed> */
    public function build(?Agent $agent = null): array
    {
        $now = CarbonImmutable::now(BusinessDay::TIMEZONE);
        $settings = Setting::current();

        $data = [
            'settings' => [
                'venue_name' => $settings?->venue_name, 'phone' => $settings?->phone, 'receipt_footer' => $settings?->receipt_footer,
                'currency' => $settings?->currency ?? 'RWF', 'ticket_locale' => $settings?->ticket_locale ?? 'en', 'default_locale' => $settings?->default_locale ?? 'en',
                'service_charge_bp' => $settings?->service_charge_enabled ? Money::percentToBasisPoints($settings->service_charge_percent) : 0,
                'tips_enabled' => (bool) $settings?->tips_enabled, 'idle_timeout_minutes' => (int) ($settings?->idle_timeout_minutes ?? 15),
                'day_starts_hour' => (int) ($settings?->day_starts_hour ?? 5), 'timezone' => BusinessDay::TIMEZONE,
                'last_closed_date' => DayClose::max('business_date'),
            ],
            'users' => User::query()->where('active', true)->with('role:id,name')->orderBy('id')->get()->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'pin_hash' => $u->pin_hash, 'locale' => $u->locale,
                'is_owner' => $u->is_owner, 'role' => $u->role?->only(['id', 'name']), 'permissions' => $u->effectivePermissions(),
                'locked_until' => $u->locked_until?->toIso8601String(),
            ])->values(),
            'devices' => Device::query()->where('active', true)->get(['id', 'name', 'key_hash'])->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->name, 'key_hash' => $d->key_hash])->values(),
            'tables' => DiningTable::query()->where('active', true)->with('currentAssignment:id,dining_table_id,user_id')->orderBy('area')->orderBy('name')->get()
                ->map(fn (DiningTable $t) => ['id' => $t->id, 'name' => $t->name, 'area' => $t->area, 'seats' => $t->seats, 'assigned_user_id' => $t->currentAssignment?->user_id])->values(),
            // 'here': this print service can reach it (a network printer, or USB/Bluetooth on this PC). The others are
            // printed by another PC or by a phone/tablet, so while the internet is down their tickets go to the backup.
            'printers' => Printer::query()->orderBy('id')->get(['id', 'name', 'transport', 'ip', 'port', 'address', 'baud_rate', 'agent_id', 'paper_mm', 'codepage', 'active', 'is_cashier', 'fallback_printer_id'])
                ->map(fn (Printer $p) => [...$p->toArray(), 'here' => $p->transport === 'network' || ($agent !== null && $p->agent_id === $agent->id && ! $p->isDevicePrinter())])->values(),
            'departments' => Department::query()->orderBy('id')->get(['id', 'name', 'printer_id', 'active']),
            'menu' => $this->menu($now),
            'stock' => $this->stock(),
            'shifts' => Shift::query()->where('status', 'open')->get(['id', 'user_id', 'opening_float'])->values(),
            'void_reasons' => VoidReason::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])->values(),
            'orders' => Order::query()->whereIn('status', ['open', 'billed'])->orderBy('id')->get()->map(fn (Order $o) => [
                ...OrderPresenter::present($o),
                'bills' => Bill::query()->where('order_id', $o->id)->whereIn('status', ['open', 'paid'])->with('lines')->orderBy('id')->get()->map(fn (Bill $b) => [
                    'id' => $b->id, 'number' => $b->number, 'version' => $b->version, 'label' => $b->label(), 'status' => $b->status, 'locale' => $b->locale,
                    'subtotal' => $b->subtotal, 'discount' => $b->discount, 'service_charge' => $b->service_charge, 'service_charge_bp' => $b->service_charge_bp,
                    'total' => $b->total, 'net_paid' => $b->netPaid(), 'balance' => $b->balance(),
                    'has_pending' => $b->payments()->reserving()->exists(),
                    'lines' => $b->lines->map(fn ($l) => $l->only(['order_item_id', 'item_name', 'qty', 'unit_price', 'line_total']))->values(),
                ])->values(),
            ])->values(),
        ];

        return [
            'version' => hash('sha256', json_encode($data)),
            'generated_at' => $now->toIso8601String(),
            'valid_until' => $now->addHours(self::HORIZON_HOURS)->toIso8601String(),
            ...$data,
        ];
    }

    /**
     * Phase 8: current recipes (so an offline Send knows what it uses and tells the cloud which version) and the
     * stock balances as they are now. The agent shows them only as "last known at <time>", never as current.
     * Quantities are integers in thousandths of the base unit (see App\Support\Qty).
     *
     * @return array<string, mixed>
     */
    private function stock(): array
    {
        $recipes = RecipeVersion::query()->whereIn('id', Item::whereNotNull('recipe_version_id')->pluck('recipe_version_id'))->with('lines')->get();

        return [
            'as_of' => now()->toIso8601String(),
            'items' => StockItem::query()->where('active', true)->orderBy('name')->get()->map(fn (StockItem $s) => [
                'id' => $s->id, 'name' => $s->name, 'unit' => $s->unit, 'factor' => StockUnits::factor($s->unit),
                'balance' => $s->balanceMilli(), 'min_level' => $s->min_level === null ? null : Qty::fromDb($s->min_level), 'status' => $s->status(),
            ])->values()->all(),
            'recipes' => $recipes->mapWithKeys(fn (RecipeVersion $v) => [$v->item_id => [
                'version_id' => $v->id,
                'lines' => $v->lines->map(fn ($l) => ['stock_item_id' => $l->stock_item_id, 'quantity' => Qty::fromDb($l->quantity)])->values()->all(),
            ]])->all(),
        ];
    }

    /**
     * The menu the POS shows, plus each item's price over the next 72 hours as time segments
     * [{from, base_price, unit_price, price_rule_id, sponsor_id, pricing}], computed by the authoritative resolver.
     *
     * @return list<array<string, mixed>>
     */
    private function menu(CarbonImmutable $now): array
    {
        $menus = Menu::query()->where('active', true)
            ->with(['categories' => fn ($q) => $q->where('active', true)->orderBy('sort_order')->orderBy('name'),
                'categories.items' => fn ($q) => $q->where('active', true)->whereHas('department', fn ($d) => $d->where('active', true))->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get();
        $items = $menus->flatMap(fn (Menu $m) => $m->categories->flatMap->items);

        // Every moment a price can change in the horizon: rule periods starting and ending.
        $end = $now->addHours(self::HORIZON_HOURS);
        $moments = collect([$now]);
        PriceRule::query()->where('active', true)->with('event', 'sponsor')->get()->each(function (PriceRule $r) use (&$moments, $now, $end) {
            foreach ($r->occurrences($now, $end) as [$from, $to]) {
                $moments->push($from, $to);
            }
        });
        $moments = $moments->filter(fn ($m) => $m->gte($now) && $m->lt($end))->unique(fn ($m) => $m->getTimestamp())->sortBy(fn ($m) => $m->getTimestamp())->values();

        $timeline = [];
        foreach ($moments as $at) {
            foreach ($this->prices->resolveMany($items, $at) as $itemId => $price) {
                $segment = ['from' => $at->toIso8601String(), ...$price->lineAttributes()];
                unset($segment['sponsor_share']);
                $last = isset($timeline[$itemId]) ? end($timeline[$itemId]) : null;
                if (! $last || $last['unit_price'] !== $segment['unit_price'] || $last['price_rule_id'] !== $segment['price_rule_id']) {
                    $timeline[$itemId][] = $segment;
                }
            }
        }

        return $menus->map(fn (Menu $m) => [
            'id' => $m->id, 'name' => $m->name,
            'categories' => $m->categories->map(fn (Category $c) => [
                'id' => $c->id, 'name' => $c->name,
                'items' => $c->items->map(fn (Item $i) => [
                    'id' => $i->id, 'name' => $i->name, 'department_id' => $i->department_id, 'base_price' => $i->base_price,
                    'prices' => $timeline[$i->id] ?? [],
                ])->values(),
            ])->filter(fn ($c) => $c['items']->isNotEmpty())->values(),
        ])->filter(fn ($m) => $m['categories']->isNotEmpty())->values()->all();
    }
}
