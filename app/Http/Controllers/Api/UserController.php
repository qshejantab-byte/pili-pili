<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Rules\SecurePin;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        $user->loadMissing('role:id,name', 'permissionOverrides:id,key');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'is_owner' => $user->is_owner,
            'active' => $user->active,
            'locale' => $user->locale,
            'role' => $user->role?->only(['id', 'name']),
            'locked_until' => $user->isLocked() ? $user->locked_until?->toIso8601String() : null,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'overrides' => $user->permissionOverrides
                ->map(fn ($p) => ['key' => $p->key, 'effect' => $p->pivot->effect])->values(),
            'permissions' => $user->effectivePermissions(),
        ];
    }

    public function index(): JsonResponse
    {
        $users = User::query()->orderByDesc('is_owner')->orderBy('name')->get();

        return response()->json(['data' => $users->map(fn (User $u) => $this->present($u))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'username' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9._-]+$/i', Rule::unique('users', 'username')],
            'pin' => ['required', 'confirmed', new SecurePin],
            'role_id' => ['nullable', 'integer', Rule::exists('roles', 'id')],
            'locale' => ['required', Rule::in(['en', 'fr'])],
        ]);

        $this->guard->assertCanAssignRole($request->user(), isset($data['role_id']) ? Role::find($data['role_id']) : null);

        $user = new User([
            'name' => $data['name'],
            'username' => strtolower($data['username']),
            'role_id' => $data['role_id'] ?? null,
            'locale' => $data['locale'],
        ]);
        $user->pin_hash = Hash::make($data['pin']);
        $user->save();

        $this->audit->record('user.created', $user, after: $user->toAuditArray());

        return response()->json($this->present($user), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $this->guard->assertCanManageUser($actor, $user);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'username' => ['sometimes', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9._-]+$/i', Rule::unique('users', 'username')->ignore($user->id)],
            'role_id' => ['sometimes', 'nullable', 'integer', Rule::exists('roles', 'id')],
            'active' => ['sometimes', 'boolean'],
            'locale' => ['sometimes', Rule::in(['en', 'fr'])],
        ]);

        $accessChange = array_key_exists('role_id', $data) || array_key_exists('active', $data);

        if ($accessChange) {
            $this->guard->assertNotSelfAccessChange($actor, $user);
            abort_if($user->is_owner, 422, __('pos.errors.owner_protected'));
        }

        if (array_key_exists('role_id', $data) && $data['role_id'] !== $user->role_id) {
            // Changing a role both removes old and adds new permissions; the actor must hold both sets.
            $this->guard->assertCanAssignRole($actor, $user->role);
            $this->guard->assertCanAssignRole($actor, $data['role_id'] ? Role::find($data['role_id']) : null);
        }

        $before = $user->toAuditArray();
        if (isset($data['username'])) {
            $data['username'] = strtolower($data['username']);
        }
        $user->update($data);

        if (($data['active'] ?? true) === false) {
            $this->endSessions($user);
        }

        $this->audit->record('user.updated', $user, $before, $user->toAuditArray());

        return response()->json($this->present($user->fresh()));
    }

    /** Replace the user's per-user grant/deny overrides. */
    public function setPermissions(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $this->guard->assertCanManageUser($actor, $user);
        $this->guard->assertNotSelfAccessChange($actor, $user);
        abort_if($user->is_owner, 422, __('pos.errors.owner_protected'));

        $data = $request->validate([
            'overrides' => ['present', 'array'],
            'overrides.*.key' => ['required', 'string', 'distinct', Rule::in(PermissionCatalog::all())],
            'overrides.*.effect' => ['required', Rule::in(['grant', 'deny'])],
        ]);

        $before = $user->permissionOverrides->map(fn ($p) => ['key' => $p->key, 'effect' => $p->pivot->effect])->values()->all();
        $changedKeys = array_unique(array_merge(array_column($before, 'key'), array_column($data['overrides'], 'key')));
        $this->guard->assertHoldsAll($actor, $changedKeys, 'overrides');

        DB::transaction(function () use ($user, $data) {
            $ids = Permission::query()->whereIn('key', array_column($data['overrides'], 'key'))->pluck('id', 'key');
            $user->permissionOverrides()->sync(
                collect($data['overrides'])->mapWithKeys(fn ($o) => [$ids[$o['key']] => ['effect' => $o['effect']]])->all()
            );
        });

        $user->unsetRelation('permissionOverrides');
        $user->flushPermissionCache();
        $this->audit->record('user.permissions_changed', $user, ['overrides' => $before], ['overrides' => $data['overrides']]);

        return response()->json($this->present($user));
    }

    public function resetPin(Request $request, User $user): JsonResponse
    {
        $this->guard->assertCanManageUser($request->user(), $user);
        $data = $request->validate(['pin' => ['required', 'confirmed', new SecurePin]]);

        $user->pin_hash = Hash::make($data['pin']);
        $user->failed_pin_attempts = 0;
        $user->locked_until = null;
        $user->save();
        $this->endSessions($user, except: $request->user()->is($user) ? $request->session()->getId() : null);
        $this->audit->record('user.pin_reset', $user);

        return response()->json(status: 204);
    }

    public function unlock(Request $request, User $user): JsonResponse
    {
        $this->guard->assertCanManageUser($request->user(), $user);
        $before = ['locked_until' => $user->locked_until?->toIso8601String()];
        $user->failed_pin_attempts = 0;
        $user->locked_until = null;
        $user->save();
        $this->audit->record('user.unlocked', $user, $before, ['locked_until' => null]);

        return response()->json($this->present($user));
    }

    private function endSessions(User $user, ?string $except = null): void
    {
        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->delete();
    }
}
