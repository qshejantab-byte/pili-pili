<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\Offline\OfflineReplay;
use App\Services\Offline\OfflineSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 7 sync between the venue agent and the cloud. Outbound from the agent only (it calls us), with its
 * print-service bearer token. Operations are applied one by one, in the order sent; each answer is final for
 * "applied", "conflict" and "rejected". An operation missing from the answer was not processed: send it again.
 */
class AgentSyncController extends Controller
{
    public function snapshot(Request $request, OfflineSnapshot $snapshot): JsonResponse
    {
        return response()->json($snapshot->build($request->user()));
    }

    public function operations(Request $request, OfflineReplay $replay): JsonResponse
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'max:100'],
            'operations.*' => ['array'],
            'pending' => ['sometimes', 'integer', 'min:0'],
            'failed' => ['sometimes', 'integer', 'min:0'],
            'oldest_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        /** @var Agent $agent */
        $agent = $request->user();

        $results = [];
        foreach ($data['operations'] as $op) {
            $results[] = $replay->apply($agent, $op);
        }
        $agent->forceFill(['last_sync_at' => now(), 'offline_pending' => $data['pending'] ?? $agent->offline_pending,
            'offline_failed' => $data['failed'] ?? $agent->offline_failed, 'offline_oldest_date' => $data['oldest_date'] ?? null])->save();

        return response()->json(['results' => $results]);
    }
}
