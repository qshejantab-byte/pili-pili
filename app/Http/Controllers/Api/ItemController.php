<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Item;
use App\Services\AccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Menu items. Two separate permissions (plan §3.1):
 * - menu.manage: name, category, department, stock tracking, on/off, order.
 * - prices.manage: the base price. Creating an item sets a price, so it needs both.
 */
class ItemController extends Controller
{
    use ManagesRecords;

    private const MENU_FIELDS = ['category_id', 'department_id', 'name', 'track_stock', 'active'];

    public function __construct(private readonly AccessGuard $guard) {}

    public function store(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), 'prices.manage');
        $data = $request->validate($this->rules($request));
        $data['sort_order'] = (int) Item::where('category_id', $data['category_id'])->max('sort_order') + 1;

        return response()->json($this->createRecord(Item::class, $data), 201);
    }

    public function update(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate($this->rules($request, $item));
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

        return response()->json($this->updateRecord($item, $data));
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
            'track_stock' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
