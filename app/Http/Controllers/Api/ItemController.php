<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Item;
use App\Services\AccessGuard;
use App\Services\Stock\ProductStock;
use App\Support\StockUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Items of a family. Separate permissions (plan §3.1):
 * - menu.manage: name, family, department, on/off, order;
 * - prices.manage: the base price (creating an item sets a price, so it needs both);
 * - stock.manage: the stock part, for items sold as they are (quantity, unit, alert level; see ProductStock).
 */
class ItemController extends Controller
{
    use ManagesRecords;

    private const MENU_FIELDS = ['category_id', 'department_id', 'name', 'active'];

    public function __construct(private readonly AccessGuard $guard, private readonly ProductStock $stock) {}

    public function store(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), 'prices.manage');
        $data = $request->validate($this->rules($request));
        $stock = $this->stockPart($request, $data);
        $data['sort_order'] = (int) Item::where('category_id', $data['category_id'])->max('sort_order') + 1;
        // One transaction: an item whose stock part is refused is not created either.
        $item = DB::transaction(function () use ($request, $data, $stock) {
            $item = $this->createRecord(Item::class, $data);
            if ($stock !== null) {
                $this->stock->apply($request->user(), $item, $stock);
            }

            return $item;
        });

        return response()->json($item->refresh(), 201);
    }

    public function update(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate($this->rules($request, $item));
        $stock = $this->stockPart($request, $data);
        $actor = $request->user();

        $menuChanges = array_filter(
            array_intersect_key($data, array_flip(self::MENU_FIELDS)),
            fn ($value, $key) => $value !== $item->{$key},
            ARRAY_FILTER_USE_BOTH,
        );
        if ($menuChanges !== []) {
            $this->guard->assertPermission($actor, 'menu.manage');
        }
        if (array_key_exists('base_price', $data) && $data['base_price'] !== $item->base_price) {
            $this->guard->assertPermission($actor, 'prices.manage');
        }
        if (isset($menuChanges['category_id'])) {
            $data['sort_order'] = (int) Item::where('category_id', $data['category_id'])->max('sort_order') + 1;
        }

        $item = DB::transaction(function () use ($actor, $item, $data, $stock) {
            $item = $this->updateRecord($item, $data);
            $this->stock->rename($item);
            if ($stock !== null) {
                $this->stock->apply($actor, $item, $stock);
            }

            return $item;
        });

        return response()->json($item->refresh());
    }

    public function destroy(Item $item): JsonResponse
    {
        return $this->deleteRecord($item);
    }

    public function reorder(Request $request, Category $category): JsonResponse
    {
        return $this->reorderRecords($request, Item::query()->where('category_id', $category->id), 'item');
    }

    /** @return array<string, mixed> */
    private function rules(Request $request, ?Item $item = null): array
    {
        $required = $item ? 'sometimes' : 'required';
        $categoryId = $request->input('category_id', $item?->category_id);

        return [
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')],
            'department_id' => [$required, 'integer', Rule::exists('departments', 'id')],
            'name' => [
                $required, 'string', 'max:80',
                Rule::unique('items', 'name')->where('category_id', $categoryId)->ignore($item?->id),
            ],
            'base_price' => [$required, 'integer', 'min:0', 'max:'.Item::MAX_PRICE],
            'active' => ['sometimes', 'boolean'],
            'stock' => ['sometimes', 'array'],
            'stock.track' => ['required_with:stock', 'boolean'],
            'stock.unit' => ['nullable', Rule::in(StockUnits::all())],
            'stock.per_sale' => ['nullable', 'string', 'max:20'],
            'stock.quantity' => ['nullable', 'string', 'max:20'],
            'stock.min_level' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** The stock part of the form (needs stock.manage), taken out of the item's own fields. */
    private function stockPart(Request $request, array &$data): ?array
    {
        $stock = $data['stock'] ?? null;
        unset($data['stock']);
        if ($stock !== null) {
            $this->guard->assertPermission($request->user(), 'stock.manage');
        }

        return $stock;
    }
}
