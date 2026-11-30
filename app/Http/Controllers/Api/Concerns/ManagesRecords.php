<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared create/update/delete/reorder steps for venue and menu records.
 * Every change is written to the audit log with before/after values.
 */
trait ManagesRecords
{
    /** MySQL: "Cannot delete or update a parent row: a foreign key constraint fails". */
    private const FK_PARENT_IN_USE = 1451;

    private function auditKey(Model $model): string
    {
        return Str::snake(class_basename($model));
    }

    /** @param array<string, mixed> $data */
    protected function createRecord(string $class, array $data): Model
    {
        /** @var Model $model */
        $model = DB::transaction(fn () => $class::create($data))->refresh();
        app(AuditLogger::class)->record($this->auditKey($model).'.created', $model, after: $model->attributesToArray());

        return $model;
    }

    /** @param array<string, mixed> $data */
    protected function updateRecord(Model $model, array $data): Model
    {
        $model->fill($data);
        $changed = array_keys($model->getDirty());

        if ($changed !== []) {
            $before = array_intersect_key($model->getOriginal(), array_flip($changed));
            $model->save();
            app(AuditLogger::class)->record($this->auditKey($model).'.updated', $model, $before, $model->only($changed));
        }

        return $model->refresh();
    }

    /** Deletes a record that nothing points at; anything in use must be turned off instead (409). */
    protected function deleteRecord(Model $model): JsonResponse
    {
        $before = $model->attributesToArray();

        try {
            DB::transaction(fn () => $model->delete());
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === self::FK_PARENT_IN_USE) {
                return response()->json(['message' => __('pos.errors.in_use'), 'code' => 'in_use'], 409);
            }
            throw $e;
        }

        app(AuditLogger::class)->record($this->auditKey($model).'.deleted', null, $before, context: [
            'entity' => $this->auditKey($model),
            'id' => $before['id'] ?? null,
        ]);

        return response()->json(status: 204);
    }

    /**
     * Saves a new display order. `ids` must list exactly the records in $scope.
     *
     * @param  Builder<Model>  $scope
     */
    protected function reorderRecords(Request $request, Builder $scope, string $auditKey): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:1000'],
            'ids.*' => ['integer', 'distinct'],
        ])['ids'];

        $existing = (clone $scope)->pluck('id')->all();
        if (count($ids) !== count($existing) || array_diff($ids, $existing) !== []) {
            return response()->json([
                'message' => __('pos.errors.reorder_mismatch'),
                'errors' => ['ids' => [__('pos.errors.reorder_mismatch')]],
            ], 422);
        }

        DB::transaction(function () use ($scope, $ids) {
            foreach ($ids as $position => $id) {
                (clone $scope)->whereKey($id)->update(['sort_order' => $position]);
            }
        });

        app(AuditLogger::class)->record($auditKey.'.reordered', context: ['ids' => $ids]);

        return response()->json(['ids' => $ids]);
    }
}
