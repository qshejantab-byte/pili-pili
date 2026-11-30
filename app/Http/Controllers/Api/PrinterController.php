<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Printer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrinterController extends Controller
{
    use ManagesRecords;

    public function index(): JsonResponse
    {
        $printers = Printer::query()
            ->with(['fallback:id,name', 'departments:id,name,printer_id'])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $printers]);
    }

    public function store(Request $request): JsonResponse
    {
        $printer = $this->createRecord(Printer::class, $this->validated($request));

        return response()->json($printer->load(['fallback:id,name', 'departments:id,name,printer_id']), 201);
    }

    public function update(Request $request, Printer $printer): JsonResponse
    {
        $printer = $this->updateRecord($printer, $this->validated($request, $printer));

        return response()->json($printer->load(['fallback:id,name', 'departments:id,name,printer_id']));
    }

    public function destroy(Printer $printer): JsonResponse
    {
        return $this->deleteRecord($printer);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Printer $printer = null): array
    {
        $required = $printer ? 'sometimes' : 'required';
        $port = (int) $request->input('port', $printer->port ?? 9100);

        return $request->validate([
            'name' => [$required, 'string', 'max:60', Rule::unique('printers', 'name')->ignore($printer?->id)],
            'ip' => [
                $required, 'ip',
                Rule::unique('printers', 'ip')->where('port', $port)->ignore($printer?->id),
            ],
            'port' => ['sometimes', 'integer', 'between:1,65535'],
            'paper_mm' => [$required, 'integer', Rule::in(array_keys(Printer::PAPER_SIZES))],
            'codepage' => ['sometimes', Rule::in(Printer::CODEPAGES)],
            'is_cashier' => ['sometimes', 'boolean'],
            'fallback_printer_id' => [
                'sometimes', 'nullable', 'integer', Rule::exists('printers', 'id'),
                ...($printer ? [Rule::notIn([$printer->id])] : []),
            ],
            'active' => ['sometimes', 'boolean'],
        ], [
            'ip.unique' => __('pos.validation.printer_address_taken'),
            'fallback_printer_id.not_in' => __('pos.validation.fallback_self'),
        ]);
    }
}
