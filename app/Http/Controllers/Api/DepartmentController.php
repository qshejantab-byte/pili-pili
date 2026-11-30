<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\AccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Departments are edited with menu.manage; choosing which printer they print to also needs printers.manage. */
class DepartmentController extends Controller
{
    use ManagesRecords;

    public function __construct(private readonly AccessGuard $guard) {}

    public function index(): JsonResponse
    {
        $departments = Department::query()
            ->with('printer:id,name,active')
            ->withCount('items')
            ->orderBy('sort_order')->orderBy('name')
            ->get();

        return response()->json(['data' => $departments]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        if (($data['printer_id'] ?? null) !== null) {
            $this->guard->assertPermission($request->user(), 'printers.manage');
        }
        $data['sort_order'] ??= (int) Department::max('sort_order') + 1;

        return response()->json($this->createRecord(Department::class, $data)->load('printer:id,name,active'), 201);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $data = $this->validated($request, $department);
        $actor = $request->user();
        if (array_key_exists('printer_id', $data) && $data['printer_id'] !== $department->printer_id) {
            $this->guard->assertPermission($actor, 'printers.manage');
        }
        foreach (['name', 'active'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== $department->{$field}) {
                $this->guard->assertPermission($actor, 'menu.manage');
                break;
            }
        }

        return response()->json($this->updateRecord($department, $data)->load('printer:id,name,active'));
    }

    public function destroy(Department $department): JsonResponse
    {
        return $this->deleteRecord($department);
    }

    public function reorder(Request $request): JsonResponse
    {
        return $this->reorderRecords($request, Department::query(), 'department');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Department $department = null): array
    {
        $required = $department ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:60', Rule::unique('departments', 'name')->ignore($department?->id)],
            'printer_id' => ['sometimes', 'nullable', 'integer', Rule::exists('printers', 'id')],
            'active' => ['sometimes', 'boolean'],
        ]);
    }
}
