<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The print station installer trades a pairing code for the station's key (public, rate limited).
 * A code works once and for Agent::PAIRING_MINUTES. Pairing replaces the station's earlier key, so a PC
 * installed before with the same station stops at once: one station, one PC.
 */
class PairController extends Controller
{
    public function pair(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'hostname' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $token = DB::transaction(function () use ($data, $audit) {
            $agent = Agent::findByPairingCode($data['code']);
            if ($agent === null) {
                throw ValidationException::withMessages(['code' => __('pos.printing.pairing_invalid')]);
            }
            $agent = Agent::query()->lockForUpdate()->findOrFail($agent->id);
            if ($agent->pairing_code_hash === null) { // used by a second request at the same moment
                throw ValidationException::withMessages(['code' => __('pos.printing.pairing_invalid')]);
            }
            $agent->tokens()->delete();
            $agent->forceFill(['pairing_code_hash' => null, 'pairing_expires_at' => null, 'paired_at' => now()])->save();
            $audit->record('agent.paired', $agent, after: ['hostname' => $data['hostname'] ?? null]);

            return [$agent, $agent->createToken('agent', [Agent::TOKEN_ABILITY])->plainTextToken];
        });

        return response()->json([
            'name' => $token[0]->name,
            'token' => $token[1],
            'server_url' => rtrim((string) config('app.url'), '/'),
        ]);
    }
}
