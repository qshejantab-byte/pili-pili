<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Menu;
use App\Support\Qty;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Menus and their categories (menu.manage). The full tree is readable by menu.manage or prices.manage. */
class MenuController extends Controller
{
    use ManagesRecords;

    /** Menus → categories → items in display order, in one request for the back-office screen. */
    public function tree(): JsonResponse
    {
        $menus = Menu::query()
            ->with(['categories' => fn ($q) => $q->orderBy('sort_order')->orderBy('name'),
                'categories.items' => fn ($q) => $q->orderBy('sort_order')->orderBy('name'), 'categories.items.stockItem', 'categories.items.recipe.lines'])
            ->orderBy('sort_order')->orderBy('name')
            ->get();
        // Each item says whether it counts its stock, and how much is left (items sold as they are).
        foreach ($menus as $menu) {
            foreach ($menu->categories as $category) {
                foreach ($category->items as $item) {
                    $s = $item->track_stock ? $item->stockItem : null;
                    $line = $s ? $item->recipe?->lines->firstWhere('stock_item_id', $s->id) : null;
                    $item->setAttribute('stock', $s ? [
                        'per_sale' => $line ? Qty::format(Qty::fromDb($line->quantity), $line->unit) : '1',
                        'unit' => $s->unit, 'balance' => Qty::format($s->balanceMilli(), $s->unit), 'status' => $s->status(),
                        'min_level' => $s->min_level === null ? null : Qty::format(Qty::fromDb($s->min_level), $s->unit),
                    ] : null);
                    $item->unsetRelation('stockItem')->unsetRelation('recipe');
                }
            }
        }

        return response()->json(['data' => $menus]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->menuRules());
        $data['sort_order'] = (int) Menu::max('sort_order') + 1;

        return response()->json($this->createRecord(Menu::class, $data), 201);
    }

    public function update(Request $request, Menu $menu): JsonResponse
    {
        return response()->json($this->updateRecord($menu, $request->validate($this->menuRules($menu))));
    }

    public function destroy(Menu $menu): JsonResponse
    {
        return $this->deleteRecord($menu);
    }

    public function reorder(Request $request): JsonResponse
    {
        return $this->reorderRecords($request, Menu::query(), 'menu');
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate($this->categoryRules($request));
        $data['menu_id'] ??= Menu::defaultId(); // families are not grouped in menus any more
        $data['sort_order'] = (int) Category::where('menu_id', $data['menu_id'])->max('sort_order') + 1;

        return response()->json($this->createRecord(Category::class, $data), 201);
    }

    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        $data = $request->validate($this->categoryRules($request, $category));
        if (isset($data['menu_id']) && $data['menu_id'] !== $category->menu_id) {
            $data['sort_order'] = (int) Category::where('menu_id', $data['menu_id'])->max('sort_order') + 1;
        }

        return response()->json($this->updateRecord($category, $data));
    }

    public function destroyCategory(Category $category): JsonResponse
    {
        return $this->deleteRecord($category);
    }

    public function reorderCategories(Request $request, Menu $menu): JsonResponse
    {
        return $this->reorderRecords($request, Category::query()->where('menu_id', $menu->id), 'category');
    }

    /** @return array<string, mixed> */
    private function menuRules(?Menu $menu = null): array
    {
        return [
            'name' => [$menu ? 'sometimes' : 'required', 'string', 'max:60', Rule::unique('menus', 'name')->ignore($menu?->id)],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function categoryRules(Request $request, ?Category $category = null): array
    {
        $menuId = $request->input('menu_id', $category?->menu_id ?? Menu::defaultId());

        return [
            'menu_id' => ['sometimes', 'integer', Rule::exists('menus', 'id')],
            'name' => [
                $category ? 'sometimes' : 'required', 'string', 'max:60',
                Rule::unique('categories', 'name')->where('menu_id', $menuId)->ignore($category?->id),
            ],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
