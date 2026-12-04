<?php

namespace App\Services\Setup;

use App\Models\Category;
use App\Models\Department;
use App\Models\Item;
use App\Models\Menu;
use App\Models\StockItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Stock\RecipeService;
use App\Services\Stock\StockLedger;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * First set-up from the PILI templates (Phase 9, docs/SETUP.md): menu items, stock items, recipes.
 * Not a BarMS import: the venue types its confirmed data into the templates.
 *
 * Two steps, the same code: check() reads every row and lists every problem; import() runs the same checks and
 * creates everything in ONE transaction only when there is no problem at all. It never changes existing records
 * (an item or stock item that already exists is reported, not overwritten), except that a recipe row replaces
 * that menu item's current recipe with a new version.
 */
final class SetupImport
{
    public const KINDS = ['menu' => ['menu', 'category', 'item', 'department', 'price'], 'stock' => ['name', 'unit', 'min_level', 'opening'], 'recipes' => ['menu_item', 'stock_item', 'quantity', 'unit']];

    public const MAX_ROWS = 1000;

    /** @var list<array{row: int, column: ?string, message: string}> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private readonly StockLedger $ledger, private readonly RecipeService $recipes, private readonly AuditLogger $audit) {}

    /** Reads and checks the file; creates nothing. */
    public function check(string $kind, string $csv): array
    {
        [$rows] = $this->prepare($kind, $csv);

        return $this->result($kind, $rows, false);
    }

    /** Checks, and creates everything only if there is no error. */
    public function import(User $actor, string $kind, string $csv): array
    {
        [$rows, $plan] = $this->prepare($kind, $csv);
        if ($this->errors !== []) {
            return $this->result($kind, $rows, false);
        }
        DB::transaction(fn () => $this->{'create'.ucfirst($kind)}($actor, $plan));
        $this->audit->record("setup.import_{$kind}", null, after: ['rows' => count($rows)], context: ['warnings' => $this->warnings]);

        return $this->result($kind, $rows, true);
    }

    // ── Reading ──

    /** @return array{0: list<array<string, string>>, 1: array} rows (keyed by column) and what to create */
    private function prepare(string $kind, string $csv): array
    {
        $this->errors = $this->warnings = [];
        $rows = $this->parse($csv, self::KINDS[$kind]);
        $plan = $rows === [] ? [] : $this->{'check'.ucfirst($kind)}($rows);

        return [$rows, $plan];
    }

    /** CSV with a header row; comma or semicolon (Excel in French uses ";"); UTF-8, with or without BOM. */
    private function parse(string $csv, array $columns): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\r\n|\n|\r/', trim($csv));
        $first = $lines[0] ?? '';
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = array_map(fn ($h) => Str::snake(trim(mb_strtolower($h))), str_getcsv($first, $delimiter, '"', ''));
        $missing = array_diff($columns, $header);
        if ($first === '' || $missing !== []) {
            $this->error(1, null, __('pos.import.header', ['columns' => implode(', ', $columns)]));

            return [];
        }
        $rows = [];
        foreach (array_slice($lines, 1) as $i => $line) {
            if (trim($line, " \t;,") === '') {
                continue; // empty line
            }
            $values = str_getcsv($line, $delimiter, '"', '');
            $rows[$i + 2] = array_map(fn ($c) => trim((string) ($values[array_search($c, $header, true)] ?? '')), array_combine($columns, $columns));
        }
        if (count($rows) > self::MAX_ROWS) {
            $this->error(1, null, __('pos.import.too_many', ['max' => self::MAX_ROWS]));

            return [];
        }
        if ($rows === []) {
            $this->error(1, null, __('pos.import.empty'));
        }

        return $rows;
    }

    // ── Checks (one per kind) ──

    private function checkMenu(array $rows): array
    {
        $existingDepartments = Department::query()->pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower($n) => $id]);
        $seen = [];
        $plan = [];
        foreach ($rows as $n => $r) {
            foreach (['menu', 'category', 'item', 'department'] as $c) {
                $this->name($n, $c, $r[$c]);
            }
            $price = str_replace([' ', "\u{00A0}", ','], '', $r['price']);
            if (! ctype_digit($price) || (int) $price > Item::MAX_PRICE) {
                $this->error($n, 'price', __('pos.import.price'));
            }
            $key = mb_strtolower("{$r['menu']}|{$r['category']}|{$r['item']}");
            if (isset($seen[$key])) {
                $this->error($n, 'item', __('pos.import.duplicate_row', ['row' => $seen[$key]]));
            }
            $seen[$key] = $n;
            $exists = Item::query()->where('name', $r['item'])->whereHas('category', fn ($q) => $q->where('name', $r['category'])
                ->whereHas('menu', fn ($m) => $m->where('name', $r['menu'])))->exists();
            if ($exists) {
                $this->error($n, 'item', __('pos.import.item_exists'));
            }
            if (! isset($existingDepartments[mb_strtolower($r['department'])])) {
                $this->warnings[mb_strtolower($r['department'])] = __('pos.import.new_department', ['name' => $r['department']]);
            }
            $plan[] = [...$r, 'price' => (int) $price];
        }
        $this->warnings = array_values($this->warnings);

        return $plan;
    }

    private function checkStock(array $rows): array
    {
        $seen = [];
        $plan = [];
        foreach ($rows as $n => $r) {
            $this->name($n, 'name', $r['name']);
            $unit = mb_strtolower($r['unit']) === 'litre' ? 'l' : mb_strtolower($r['unit']);
            if (! in_array($unit, StockUnits::all(), true)) {
                $this->error($n, 'unit', __('pos.import.unit', ['units' => implode(', ', StockUnits::all())]));

                continue;
            }
            $min = $this->quantity($n, 'min_level', $r['min_level'], $unit);
            $opening = $this->quantity($n, 'opening', $r['opening'], $unit);
            if (isset($seen[mb_strtolower($r['name'])])) {
                $this->error($n, 'name', __('pos.import.duplicate_row', ['row' => $seen[mb_strtolower($r['name'])]]));
            }
            $seen[mb_strtolower($r['name'])] = $n;
            if (StockItem::where('name', $r['name'])->exists()) {
                $this->error($n, 'name', __('pos.import.stock_exists'));
            }
            if ($opening === null) {
                $this->warnings[] = __('pos.import.not_counted', ['name' => $r['name']]);
            }
            $plan[] = ['name' => $r['name'], 'unit' => $unit, 'min_level' => $min, 'opening' => $r['opening'] === '' ? null : $r['opening']];
        }

        return $plan;
    }

    private function checkRecipes(array $rows): array
    {
        $plan = [];
        $seen = [];
        foreach ($rows as $n => $r) {
            $items = Item::query()->where('name', $r['menu_item'])->get();
            $stock = StockItem::query()->where('name', $r['stock_item'])->first();
            $unit = mb_strtolower($r['unit']) === 'litre' ? 'l' : mb_strtolower($r['unit']);
            if ($items->count() !== 1) {
                $this->error($n, 'menu_item', __($items->isEmpty() ? 'pos.import.no_menu_item' : 'pos.import.ambiguous_item'));
            }
            if ($stock === null || ! $stock->active) {
                $this->error($n, 'stock_item', __('pos.import.no_stock_item'));
            } elseif (! StockUnits::canConvert($unit, $stock->unit)) {
                $this->error($n, 'unit', __('pos.stock.unit_mismatch', ['units' => implode(', ', StockUnits::compatible($stock->unit))]));
            } elseif (($this->quantity($n, 'quantity', $r['quantity'], $unit) ?? 0) <= 0) {
                $this->error($n, 'quantity', __('pos.stock.quantity_invalid'));
            }
            $key = mb_strtolower("{$r['menu_item']}|{$r['stock_item']}");
            if (isset($seen[$key])) {
                $this->error($n, 'stock_item', __('pos.import.duplicate_row', ['row' => $seen[$key]]));
            }
            $seen[$key] = $n;
            if ($items->count() === 1 && $stock) {
                $plan[$items->first()->id][] = ['stock_item_id' => $stock->id, 'quantity' => $r['quantity'], 'unit' => $unit];
            }
        }

        return $plan;
    }

    // ── Creating (inside one transaction) ──

    private function createMenu(User $actor, array $plan): void
    {
        foreach ($plan as $r) {
            $menu = Menu::firstOrCreate(['name' => $r['menu']], ['sort_order' => (int) Menu::max('sort_order') + 1]);
            $category = Category::firstOrCreate(['menu_id' => $menu->id, 'name' => $r['category']], ['sort_order' => (int) Category::where('menu_id', $menu->id)->max('sort_order') + 1]);
            $department = Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($r['department'])])->first()
                ?? Department::create(['name' => $r['department'], 'sort_order' => (int) Department::max('sort_order') + 1]);
            Item::create([
                'category_id' => $category->id, 'department_id' => $department->id, 'name' => $r['item'], 'base_price' => $r['price'],
                'sort_order' => (int) Item::where('category_id', $category->id)->max('sort_order') + 1,
            ]);
        }
    }

    private function createStock(User $actor, array $plan): void
    {
        foreach ($plan as $r) {
            $item = StockItem::create(['name' => $r['name'], 'unit' => $r['unit'], 'min_level' => $r['min_level'] === null ? null : Qty::toDb($r['min_level']), 'created_by' => $actor->id]);
            if ($r['opening'] !== null) {
                $this->ledger->record($actor, $item, ['type' => 'opening', 'quantity' => $r['opening'], 'unit' => $r['unit'], 'client_uuid' => (string) Str::uuid()]);
            }
        }
    }

    private function createRecipes(User $actor, array $plan): void
    {
        foreach ($plan as $itemId => $lines) {
            $this->recipes->save($actor, Item::findOrFail($itemId), $lines);
        }
    }

    // ── Helpers ──

    private function name(int $row, string $column, string $value): void
    {
        if ($value === '' || mb_strlen($value) > 80) {
            $this->error($row, $column, __('pos.import.name'));
        }
    }

    private function quantity(int $row, string $column, string $value, string $unit): ?int
    {
        if ($value === '') {
            return null;
        }
        try {
            $milli = Qty::parse($value, $unit);
        } catch (\InvalidArgumentException) {
            $milli = -1;
        }
        if ($milli < 0) {
            $this->error($row, $column, __('pos.stock.quantity_invalid'));

            return null;
        }

        return $milli;
    }

    private function error(int $row, ?string $column, string $message): void
    {
        $this->errors[] = ['row' => $row, 'column' => $column, 'message' => $message];
    }

    private function result(string $kind, array $rows, bool $imported): array
    {
        return ['kind' => $kind, 'rows' => count($rows), 'valid' => $this->errors === [], 'imported' => $imported,
            'errors' => $this->errors, 'warnings' => $this->warnings, 'preview' => array_slice(array_values($rows), 0, 50)];
    }
}
