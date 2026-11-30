<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The floor plan: tables grouped by area. Table status is set by orders, never here. */
class DiningTableController extends Controller
{
    use ManagesRecords;

    public const MAX_BULK = 100;

    public function index(): JsonResponse
    {
        return response()->json(['data' => DiningTable::query()->orderBy('area')->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->createRecord(DiningTable::class, $this->validated($request)), 201);
    }

    /** Adds a numbered range in one go, e.g. prefix "T", 1 to 12 → T1 … T12. */
    public function bulkStore(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'prefix' => ['present', 'nullable', 'string', 'max:20'],
            'from' => ['required', 'integer', 'between:1,9999'],
            'to' => ['required', 'integer', 'between:1,9999', 'gte:from'],
            'area' => ['sometimes', 'nullable', 'string', 'max:60'],
            'seats' => ['sometimes', 'nullable', 'integer', 'between:1,99'],
        ]);

        if ($data['to'] - $data['from'] + 1 > self::MAX_BULK) {
            throw ValidationException::withMessages(['to' => __('pos.validation.bulk_too_many', ['max' => self::MAX_BULK])]);
        }

        $names = array_map(fn (int $n) => ($data['prefix'] ?? '').$n, range($data['from'], $data['to']));
        $taken = DiningTable::query()->whereIn('name', $names)->pluck('name')->all();
        if ($taken !== []) {
            throw ValidationException::withMessages(['from' => __('pos.validation.tables_exist', ['names' => implode(', ', $taken)])]);
        }

        DB::transaction(function () use ($names, $data) {
            foreach ($names as $name) {
                DiningTable::create(['name' => $name, 'area' => $data['area'] ?? null, 'seats' => $data['seats'] ?? null]);
            }
        });
        $audit->record('dining_table.bulk_created', context: ['names' => $names, 'area' => $data['area'] ?? null]);

        return response()->json(['created' => count($names)], 201);
    }

    public function update(Request $request, DiningTable $table): JsonResponse
    {
        return response()->json($this->updateRecord($table, $this->validated($request, $table)));
    }

    public function destroy(DiningTable $table): JsonResponse
    {
        return $this->deleteRecord($table);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?DiningTable $table = null): array
    {
        $required = $table ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:30', Rule::unique('dining_tables', 'name')->ignore($table?->id)],
            'area' => ['sometimes', 'nullable', 'string', 'max:60'],
            'seats' => ['sometimes', 'nullable', 'integer', 'between:1,99'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }
}
