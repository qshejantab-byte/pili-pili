<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\RecipeVersion;
use App\Services\Stock\RecipeService;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Recipes of menu items (phase 8): the current one for each item, its history, and saving a new version. */
class RecipeController extends Controller
{
    public function __construct(private readonly RecipeService $recipes) {}

    public function index(): JsonResponse
    {
        $items = Item::query()->with(['category:id,name', 'recipe.lines.stockItem', 'recipe.author:id,name'])->orderBy('name')->get();

        return response()->json(['items' => $items->map(fn (Item $i) => [
            'id' => $i->id, 'name' => $i->name, 'category' => $i->category?->name, 'active' => $i->active,
            'recipe' => $i->recipe ? $this->version($i->recipe) : null,
        ])->values()]);
    }

    public function versions(Item $item): JsonResponse
    {
        $versions = RecipeVersion::query()->where('item_id', $item->id)->with(['lines.stockItem', 'author:id,name'])->orderByDesc('version')->get();

        return response()->json(['current_id' => $item->recipe_version_id, 'versions' => $versions->map(fn ($v) => $this->version($v))->values()]);
    }

    public function save(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['present', 'array', 'max:30'],
            'lines.*.stock_item_id' => ['required', 'integer', 'distinct'], // one line per ingredient
            'lines.*.quantity' => ['required', 'string', 'max:20'],
            'lines.*.unit' => ['required', Rule::in(StockUnits::all())],
        ]);
        $version = $this->recipes->save($request->user(), $item, $data['lines']);

        return response()->json(['recipe' => $version ? $this->version($version->load('lines.stockItem', 'author:id,name')) : null]);
    }

    /** @return array<string, mixed> */
    private function version(RecipeVersion $v): array
    {
        return [
            'id' => $v->id, 'version' => $v->version, 'created_at' => $v->created_at?->toIso8601String(), 'author' => $v->author?->name,
            'lines' => $v->lines->map(fn ($l) => [
                'stock_item_id' => $l->stock_item_id, 'name' => $l->stockItem->name, 'unit' => $l->unit,
                'quantity' => Qty::format(Qty::fromDb($l->quantity), $l->unit),
            ])->values(),
        ];
    }
}
