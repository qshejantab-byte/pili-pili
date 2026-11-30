<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PrintJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Read-only view of the print queue. Printing itself is done by the Local Agent (phase 3). */
class PrintJobController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['queued', 'sending', 'printed', 'dead', 'cancelled'])],
            'printer_id' => ['sometimes', 'integer'],
        ]);

        $jobs = PrintJob::query()
            ->with('printer:id,name')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['printer_id'] ?? null, fn ($q, $p) => $q->where('printer_id', $p))
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($jobs);
    }
}
