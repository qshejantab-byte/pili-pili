<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function permissions(): JsonResponse
    {
        return response()->json(['data' => PermissionCatalog::MODULES]);
    }

    public function audit(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => ['sometimes', 'string', 'max:60'],
            'user_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);

        $page = AuditLog::query()
            ->with('user:id,name,username')
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', addcslashes($a, '%_').'%'))
            ->when($filters['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()))
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($page);
    }

    public function showSettings(): JsonResponse
    {
        return response()->json(Setting::current()?->only(['venue_name', 'idle_timeout_minutes', 'default_locale']));
    }

    public function updateSettings(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'venue_name' => ['sometimes', 'string', 'max:120'],
            'idle_timeout_minutes' => ['sometimes', 'integer', 'min:'.Setting::MIN_IDLE_MINUTES, 'max:'.Setting::MAX_IDLE_MINUTES],
            'default_locale' => ['sometimes', Rule::in(['en', 'fr'])],
        ]);

        $settings = Setting::current();
        $before = $settings->only(array_keys($data));
        $settings->update($data);
        $audit->record('settings.updated', $settings, $before, $settings->only(array_keys($data)));

        return $this->showSettings();
    }
}
