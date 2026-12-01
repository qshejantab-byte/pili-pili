<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\SyncOperation;
use App\Services\Offline\OfflineReplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Offline operations that could not be applied, and what the venue agent still has to send (Phase 7). */
class SyncIssueController extends Controller
{
    /** For the alert shown on every screen: decisions waiting, and offline work still at the venue. */
    public function summary(): JsonResponse
    {
        $agents = Agent::query()->whereNull('revoked_at')->get(['offline_pending', 'offline_failed']);

        return response()->json([
            'conflicts' => SyncOperation::query()->where('status', 'conflict')->count(),
            'pending' => (int) $agents->sum('offline_pending'),
        ]);
    }

    public function index(): JsonResponse
    {
        $ops = SyncOperation::query()->with(['user:id,name', 'resolver:id,name'])
            // Open conflicts, plus the last week's dismissed/rejected operations and those applied with a note.
            ->where(fn ($q) => $q->where('status', 'conflict')
                ->orWhere(fn ($q) => $q->whereIn('status', ['dismissed', 'rejected'])->where('updated_at', '>=', now()->subDays(7)))
                ->orWhere(fn ($q) => $q->where('status', 'applied')->whereNotNull('notes')->where('updated_at', '>=', now()->subDays(7))))
            ->orderByRaw("status = 'conflict' DESC")->orderBy('sequence')->limit(200)->get();

        return response()->json([
            'agents' => Agent::query()->whereNull('revoked_at')->orderBy('name')->get()->map(fn (Agent $a) => [
                'id' => $a->id, 'name' => $a->name, 'online' => $a->isOnline(), 'pending' => $a->offline_pending, 'failed' => $a->offline_failed,
                'oldest_date' => $a->offline_oldest_date, 'last_sync_at' => $a->last_sync_at?->toIso8601String(),
            ]),
            'operations' => $ops->map(fn (SyncOperation $o) => [
                'id' => $o->id, 'op_id' => $o->op_id, 'type' => $o->type, 'status' => $o->status, 'conflict' => $o->conflict, 'message' => $o->message,
                'notes' => $o->notes, 'payload' => $o->payload, 'occurred_at' => $o->occurred_at->toIso8601String(), 'business_date' => $o->business_date->toDateString(),
                'user' => $o->user?->name, 'attempts' => $o->attempts, 'forceable' => in_array($o->conflict, OfflineReplay::FORCEABLE, true),
                'resolved_by' => $o->resolver?->name, 'resolution_note' => $o->resolution_note,
            ]),
        ]);
    }

    public function resolve(Request $request, SyncOperation $operation, OfflineReplay $replay): JsonResponse
    {
        $data = $request->validate(['force' => ['sometimes', 'boolean'], 'note' => ['required_if:force,true', 'nullable', 'string', 'max:255']]);
        $done = $replay->resolve($request->user(), $operation, (bool) ($data['force'] ?? false), $data['note'] ?? null);

        return response()->json(['id' => $done->id, 'status' => $done->status, 'conflict' => $done->conflict, 'message' => $done->message]);
    }

    public function dismiss(Request $request, SyncOperation $operation, OfflineReplay $replay): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:255']]);
        $done = $replay->dismiss($request->user(), $operation, $data['note']);

        return response()->json(['id' => $done->id, 'status' => $done->status]);
    }
}
