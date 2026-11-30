<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\User;
use App\Services\Orders\TableAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableAssignmentController extends Controller
{
    public function __construct(private readonly TableAssignmentService $assignments) {}

    public function index(): JsonResponse
    {
        $tables = DiningTable::query()
            ->where('active', true)
            ->with(['currentAssignment.user:id,name', 'activeOrder:id,dining_table_id,number,status,waiter_id'])
            ->orderBy('area')->orderBy('name')
            ->get()
            ->map(fn (DiningTable $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'area' => $t->area,
                'status' => $t->status,
                'waiter' => $t->currentAssignment?->user?->only(['id', 'name']),
                'has_order' => $t->activeOrder !== null,
            ]);

        $waiters = TableAssignmentService::eligibleWaiters()->map(fn (User $u) => $u->only(['id', 'name']));

        return response()->json(['tables' => $tables, 'waiters' => $waiters]);
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'table_ids' => ['required', 'array', 'min:1', 'max:200'],
            'table_ids.*' => ['integer', 'distinct'],
        ]);

        $this->assignments->assign($request->user(), User::findOrFail($data['user_id']), $data['table_ids']);

        return $this->index();
    }

    public function release(Request $request): JsonResponse
    {
        $data = $request->validate([
            'table_ids' => ['required', 'array', 'min:1', 'max:200'],
            'table_ids.*' => ['integer', 'distinct'],
        ]);

        $this->assignments->release($request->user(), $data['table_ids']);

        return $this->index();
    }
}
