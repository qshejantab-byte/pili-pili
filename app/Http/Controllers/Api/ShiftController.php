<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Services\AccessGuard;
use App\Services\Billing\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function __construct(
        private readonly ShiftService $shifts,
        private readonly AccessGuard $guard,
    ) {}

    public function current(Request $request): JsonResponse
    {
        $shift = $this->shifts->current($request->user());

        return response()->json(['shift' => $shift ? $this->shifts->summary($shift) : null]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['opening_float' => ['required', 'integer', 'min:0', 'max:'.ShiftService::MAX_FLOAT]]);

        return response()->json(['shift' => $this->shifts->summary($this->shifts->open($request->user(), $data['opening_float']))], 201);
    }

    /** Closing is for one's own shift (shifts.close_own). Day close and other people's drawers are phase 5. */
    public function close(Request $request, Shift $shift): JsonResponse
    {
        $data = $request->validate([
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        abort_unless($shift->user_id === $request->user()->id, 403, __('pos.errors.forbidden'));

        return response()->json(['shift' => $this->shifts->summary($this->shifts->close($request->user(), $shift, $data['counted_cash'], $data['note'] ?? null))]);
    }

    public function index(Request $request): JsonResponse
    {
        $all = $request->user()->hasPermission('shifts.view_all');
        $shifts = Shift::query()->with('user:id,name')
            ->when(! $all, fn ($q) => $q->where('user_id', $request->user()->id))
            ->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $shifts->map(fn (Shift $s) => $this->shifts->summary($s))]);
    }

    public function show(Request $request, Shift $shift): JsonResponse
    {
        if ($shift->user_id !== $request->user()->id) {
            $this->guard->assertPermission($request->user(), 'shifts.view_all');
        }

        return response()->json(['shift' => $this->shifts->summary($shift)]);
    }
}
