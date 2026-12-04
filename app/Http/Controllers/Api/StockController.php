<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Services\AccessGuard;
use App\Services\Stock\StockLedger;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stock (phase 8, docs/STOCK.md): levels, stock items, manual movements, history and the stock report.
 * Quantities travel as text in the stock item's unit ("1.25" kg) and are converted exactly by App\Support\Qty.
 */
class StockController extends Controller
{
    use ManagesRecords;

    /** Which permission each kind of manual movement needs. */
    private const MOVEMENT_PERMISSIONS = ['receive' => 'stock.receive', 'adjust' => 'stock.adjust', 'waste' => 'stock.adjust', 'count' => 'stock.count', 'opening' => 'stock.count'];

    public function __construct(private readonly StockLedger $ledger, private readonly AccessGuard $guard) {}

    public function index(): JsonResponse
    {
        $items = StockItem::query()->withMax('movements', 'occurred_at')->orderBy('name')->get();

        return response()->json([
            'units' => StockUnits::UNITS,
            'items' => $items->map(fn (StockItem $s) => $this->present($s))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('stock_items', 'name')],
            'unit' => ['required', Rule::in(StockUnits::all())],
            'min_level' => ['nullable', 'string', 'max:20'],
            'opening' => ['nullable', 'string', 'max:20'],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $minLevel = $this->quantity($data['min_level'] ?? null, $data['unit'], 'min_level');
        $this->quantity($data['opening'] ?? null, $data['unit'], 'opening');

        $item = DB::transaction(function () use ($request, $data, $minLevel) {
            $item = $this->createRecord(StockItem::class, [
                'name' => $data['name'], 'unit' => $data['unit'], 'min_level' => $minLevel === null ? null : Qty::toDb($minLevel), 'created_by' => $request->user()->id,
            ]);
            if (($data['opening'] ?? null) !== null) { // the first count, entered while setting the item up
                $this->ledger->record($request->user(), $item, ['type' => 'opening', 'quantity' => $data['opening'], 'unit' => $data['unit'], 'client_uuid' => $data['client_uuid']]);
            }

            return $item;
        });

        return response()->json($this->present($item->refresh()), 201);
    }

    public function update(Request $request, StockItem $stockItem): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('stock_items', 'name')->ignore($stockItem->id)],
            // Another unit of the same kind only (kg ↔ g): the stored quantities stay valid.
            'unit' => ['sometimes', Rule::in(StockUnits::compatible($stockItem->unit))],
            'min_level' => ['sometimes', 'nullable', 'string', 'max:20'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('min_level', $data)) {
            $min = $this->quantity($data['min_level'], $data['unit'] ?? $stockItem->unit, 'min_level');
            $data['min_level'] = $min === null ? null : Qty::toDb($min);
        }

        return response()->json($this->present($this->updateRecord($stockItem, $data)));
    }

    /** Receive, adjust, waste, count or opening balance. The permission depends on the type. */
    public function move(Request $request, StockItem $stockItem): JsonResponse
    {
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(self::MOVEMENT_PERMISSIONS))]])['type'];
        $this->guard->assertPermission($request->user(), self::MOVEMENT_PERMISSIONS[$type]);
        $data = $request->validate([
            'quantity' => ['required', 'string', 'max:20'],
            'unit' => ['required', Rule::in(StockUnits::compatible($stockItem->unit))],
            'reason' => [in_array($type, ['adjust', 'waste', 'count'], true) ? 'required' : 'nullable', 'string', 'min:3', 'max:255'],
            'reference' => ['nullable', 'string', 'max:80'],
            'seen_balance' => ['nullable', 'numeric'],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $this->quantity($data['quantity'], $data['unit'], 'quantity'); // a readable 422 before the ledger runs

        $movement = $this->ledger->record($request->user(), $stockItem, ['type' => $type, ...$data]);

        return response()->json(['item' => $this->present($stockItem->refresh()), 'movement' => $this->movement($movement->load('user:id,name', 'stockItem'))], 201);
    }

    /** The ledger, newest first, filtered by business date, stock item and type. */
    public function movements(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'stock_item_id' => ['nullable', 'integer'], 'type' => ['nullable', Rule::in(StockMovement::TYPES)],
        ]);
        $page = StockMovement::query()->with(['user:id,name', 'stockItem'])
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('business_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('business_date', '<=', $d))
            ->when($filters['stock_item_id'] ?? null, fn ($q, $id) => $q->where('stock_item_id', $id))
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->orderByDesc('id')->paginate(50);

        return response()->json(['data' => collect($page->items())->map(fn ($m) => $this->movement($m)), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    /**
     * Per stock item, between two business dates: what was sent, given back, wasted, received, adjusted and the
     * count differences; plus a check that every balance equals the sum of its movements.
     */
    public function report(Request $request): JsonResponse
    {
        $range = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $sums = StockMovement::query()->whereBetween('business_date', [$range['from'], $range['to']])
            ->selectRaw('stock_item_id, type, order_item_void_id IS NOT NULL AS from_void, SUM(quantity) AS total, COUNT(*) AS n')
            ->groupBy('stock_item_id', 'type', 'from_void')->get()->groupBy('stock_item_id');

        $rows = StockItem::query()->orderBy('name')->get()->map(function (StockItem $s) use ($sums) {
            $sum = fn (string $type, ?bool $fromVoid = null) => ($sums[$s->id] ?? collect())
                ->filter(fn ($r) => $r->type === $type && ($fromVoid === null || (bool) $r->from_void === $fromVoid))
                ->sum(fn ($r) => Qty::fromDb($r->total));
            $sent = -$sum('sale');
            $returned = $sum('void_return');
            $wastedAfterSend = -$sum('waste', true);
            $f = fn (int $milli) => Qty::format($milli, $s->unit);

            return [
                'id' => $s->id, 'name' => $s->name, 'unit' => $s->unit, 'status' => $s->status(), 'balance' => $f($s->balanceMilli()),
                'sent' => $f($sent), 'returned' => $f($returned), 'wasted_after_send' => $f($wastedAfterSend),
                'consumed' => $f($sent - $returned - $wastedAfterSend), // served to customers
                'wasted' => $f($wastedAfterSend - $sum('waste', false)), 'received' => $f($sum('receive')),
                'adjusted' => $f($sum('adjust')), 'count_variance' => $f($sum('count') + $sum('opening')),
                'moved' => isset($sums[$s->id]), // had any movement in the period
            ];
        });

        return response()->json(['from' => $range['from'], 'to' => $range['to'], 'items' => $rows->values(), 'mismatches' => StockLedger::mismatches()]);
    }

    // ── Helpers ──

    /** Text in a unit → milli of the base unit, or a 422 naming the field. */
    private function quantity(?string $text, string $unit, string $field): ?int
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        try {
            return Qty::parse($text, $unit);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => __('pos.stock.'.($e->getMessage() === 'too_precise' ? 'too_precise' : 'quantity_invalid'))]);
        }
    }

    /** @return array<string, mixed> */
    private function present(StockItem $s): array
    {
        $last = $s->getAttributes()['movements_max_occurred_at'] ?? $s->movements()->max('occurred_at');

        return [
            'id' => $s->id, 'name' => $s->name, 'unit' => $s->unit, 'units' => StockUnits::compatible($s->unit), 'active' => $s->active,
            'balance' => Qty::format($s->balanceMilli(), $s->unit), 'balance_base' => $s->balance,
            'min_level' => $s->min_level === null ? null : Qty::format(Qty::fromDb($s->min_level), $s->unit),
            'status' => $s->status(), 'counted_at' => $s->counted_at?->toIso8601String(),
            'last_movement_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
        ];
    }

    /** @return array<string, mixed> */
    private function movement(StockMovement $m): array
    {
        $unit = $m->stockItem->unit;
        $f = fn ($db) => Qty::format(Qty::fromDb($db), $unit);

        return [
            'id' => $m->id, 'stock_item_id' => $m->stock_item_id, 'stock_item' => $m->stockItem->name, 'unit' => $unit, 'type' => $m->type,
            'quantity' => $f($m->quantity), 'balance_change' => $f($m->balance_change), 'balance_after' => $f($m->balance_after),
            'entered' => $m->entered, 'reason' => $m->reason, 'reference' => $m->reference, 'user' => $m->user?->name,
            'order_id' => $m->order_id, 'void_id' => $m->order_item_void_id, 'recipe_version_id' => $m->recipe_version_id,
            'counted_in_id' => $m->counted_in_id, 'business_date' => $m->business_date->toDateString(), 'occurred_at' => $m->occurred_at->toIso8601String(),
        ];
    }
}
