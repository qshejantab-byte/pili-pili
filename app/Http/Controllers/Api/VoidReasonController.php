<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\VoidReason;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VoidReasonController extends Controller
{
    use ManagesRecords;

    public function index(): JsonResponse
    {
        return response()->json(['data' => VoidReason::query()->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['sort_order'] = (int) VoidReason::max('sort_order') + 1;

        return response()->json($this->createRecord(VoidReason::class, $data), 201);
    }

    public function update(Request $request, VoidReason $voidReason): JsonResponse
    {
        return response()->json($this->updateRecord($voidReason, $this->validated($request, $voidReason)));
    }

    public function destroy(VoidReason $voidReason): JsonResponse
    {
        return $this->deleteRecord($voidReason);
    }

    public function reorder(Request $request): JsonResponse
    {
        return $this->reorderRecords($request, VoidReason::query(), 'void_reason');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?VoidReason $reason = null): array
    {
        return $request->validate([
            'name' => [$reason ? 'sometimes' : 'required', 'string', 'max:80', Rule::unique('void_reasons', 'name')->ignore($reason?->id)],
            'active' => ['sometimes', 'boolean'],
        ]);
    }
}
