<?php

namespace App\Services\Setup;

use App\Models\Category;
use App\Models\Department;
use App\Models\Item;
use App\Models\Menu;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Stock\ProductStock;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * First set-up from the PILI products template (docs/SETUP.md): families, items, departments, prices and, for
 * items sold as they are, their stock. Not a BarMS import: the venue types its confirmed data into the template.
 *
 * Two steps, the same code: check() reads every row and lists every problem; import() runs the same checks and
 * creates everything in ONE transaction only when there is no problem at all. It never changes existing items.
 */
final class SetupImport
{
    public const COLUMNS = ['family', 'item', 'department', 'price'];

    /** Optional: filled in only for items sold as they are (a drink, a packaged product). */
    public const STOCK_COLUMNS = ['stock_unit', 'stock_quantity', 'alert_level', 'uses_per_item'];

    public const MAX_ROWS = 1000;

    /** @var list<array{row: int, column: ?string, message: string}> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $warnings = [];

    public function __construct(private readonly ProductStock $stock, private readonly AuditLogger $audit) {}

    /** Reads and checks the file; creates nothing. */
    public function check(string $csv): array
    {
        [$rows] = $this->prepare($csv);

        return $this->result($rows, false);
    }

    /** Checks, and creates everything only if there is no error. */
    public function import(User $actor, string $csv): array
    {
        [$rows, $plan] = $this->prepare($csv);
        if ($this->errors !== []) {
            return $this->result($rows, false);
        }
        DB::transaction(fn () => $this->create($actor, $plan));
        $this->audit->record('setup.import_menu', null, after: ['rows' => count($rows)], context: ['warnings' => array_values($this->warnings)]);

        return $this->result($rows, true);
    }

    /** @return array{0: array<int, array<string, string>>, 1: list<array>} rows (keyed by column) and what to create */
    private function prepare(string $csv): array
    {
        $this->errors = $this->warnings = [];
        $rows = $this->parse($csv);

        return [$rows, $rows === [] ? [] : $this->checkRows($rows)];
    }

    /** CSV with a header row; comma or semicolon (Excel in French uses ";"); UTF-8, with or without BOM. */
    private function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\r\n|\n|\r/', trim($csv));
        $first = $lines[0] ?? '';
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = array_map(fn ($h) => Str::snake(trim(mb_strtolower($h))), str_getcsv($first, $delimiter, '"', ''));
        if ($first === '' || array_diff(self::COLUMNS, $header) !== []) {
            $this->error(1, null, __('pos.import.header', ['columns' => implode(', ', self::COLUMNS)]));

            return [];
        }
        $columns = [...self::COLUMNS, ...self::STOCK_COLUMNS];
        $rows = [];
        foreach (array_slice($lines, 1) as $i => $line) {
            if (trim($line, " \t;,") === '') {
                continue; // empty line
            }
            $values = str_getcsv($line, $delimiter, '"', '');
            $rows[$i + 2] = array_map(function ($c) use ($values, $header) {
                $at = array_search($c, $header, true);

                return $at === false ? '' : trim((string) ($values[$at] ?? ''));
            }, array_combine($columns, $columns));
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

    private function checkRows(array $rows): array
    {
        $departments = Department::query()->pluck('name')->map(fn ($n) => mb_strtolower($n))->flip();
        $seen = [];
        $plan = [];
        foreach ($rows as $n => $r) {
            foreach (['family', 'item', 'department'] as $c) {
                $this->name($n, $c, $r[$c]);
            }
            $price = str_replace([' ', "\u{00A0}", ','], '', $r['price']);
            if (! ctype_digit($price) || (int) $price > Item::MAX_PRICE) {
                $this->error($n, 'price', __('pos.import.price'));
            }
            $key = mb_strtolower("{$r['family']}|{$r['item']}");
            if (isset($seen[$key])) {
                $this->error($n, 'item', __('pos.import.duplicate_row', ['row' => $seen[$key]]));
            }
            $seen[$key] = $n;
            if (Item::query()->where('name', $r['item'])->whereHas('category', fn ($q) => $q->where('name', $r['family']))->exists()) {
                $this->error($n, 'item', __('pos.import.item_exists'));
            }
            if (! isset($departments[mb_strtolower($r['department'])])) {
                $this->warnings[mb_strtolower($r['department'])] = __('pos.import.new_department', ['name' => $r['department']]);
            }
            $plan[] = [...$r, 'price' => (int) $price, 'stock' => $this->checkStock($n, $r)];
        }

        return $plan;
    }

    /** The optional stock part of a row: a unit means "this item counts its stock". */
    private function checkStock(int $n, array $r): ?array
    {
        $unit = mb_strtolower($r['stock_unit']);
        if ($unit === '') {
            if ($r['stock_quantity'] !== '' || $r['alert_level'] !== '' || $r['uses_per_item'] !== '') {
                $this->error($n, 'stock_unit', __('pos.import.unit', ['units' => implode(', ', StockUnits::all())]));
            }

            return null;
        }
        if (! in_array($unit, StockUnits::all(), true)) {
            $this->error($n, 'stock_unit', __('pos.import.unit', ['units' => implode(', ', StockUnits::all())]));

            return null;
        }
        $this->quantity($n, 'stock_quantity', $r['stock_quantity'], $unit);
        $this->quantity($n, 'alert_level', $r['alert_level'], $unit);
        $this->quantity($n, 'uses_per_item', $r['uses_per_item'], $unit);
        if ($r['stock_quantity'] === '') {
            $this->warnings['nc|'.mb_strtolower($r['item'])] = __('pos.import.not_counted', ['name' => $r['item']]);
        }

        return ['track' => true, 'unit' => $unit, 'quantity' => $r['stock_quantity'] ?: null, 'min_level' => $r['alert_level'] ?: null, 'per_sale' => $r['uses_per_item'] ?: null];
    }

    /** Inside one transaction. Families live in the one default menu. */
    private function create(User $actor, array $plan): void
    {
        $menuId = Menu::defaultId();
        foreach ($plan as $r) {
            $family = Category::query()->where('menu_id', $menuId)->whereRaw('LOWER(name) = ?', [mb_strtolower($r['family'])])->first()
                ?? Category::create(['menu_id' => $menuId, 'name' => $r['family'], 'sort_order' => (int) Category::where('menu_id', $menuId)->max('sort_order') + 1]);
            $department = Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($r['department'])])->first()
                ?? Department::create(['name' => $r['department'], 'sort_order' => (int) Department::max('sort_order') + 1]);
            $item = Item::create([
                'category_id' => $family->id, 'department_id' => $department->id, 'name' => $r['item'], 'base_price' => $r['price'],
                'sort_order' => (int) Item::where('category_id', $family->id)->max('sort_order') + 1,
            ]);
            if ($r['stock'] !== null) {
                $this->stock->apply($actor, $item, $r['stock']);
            }
        }
    }

    private function name(int $row, string $column, string $value): void
    {
        if ($value === '' || mb_strlen($value) > 80) {
            $this->error($row, $column, __('pos.import.name'));
        }
    }

    private function quantity(int $row, string $column, string $value, string $unit): void
    {
        if ($value === '') {
            return;
        }
        try {
            $ok = Qty::parse($value, $unit) >= 0;
        } catch (\InvalidArgumentException) {
            $ok = false;
        }
        if (! $ok) {
            $this->error($row, $column, __('pos.stock.quantity_invalid'));
        }
    }

    private function error(int $row, ?string $column, string $message): void
    {
        $this->errors[] = ['row' => $row, 'column' => $column, 'message' => $message];
    }

    private function result(array $rows, bool $imported): array
    {
        return ['kind' => 'menu', 'rows' => count($rows), 'valid' => $this->errors === [], 'imported' => $imported,
            'errors' => $this->errors, 'warnings' => array_values($this->warnings), 'preview' => array_slice(array_values($rows), 0, 50)];
    }
}
