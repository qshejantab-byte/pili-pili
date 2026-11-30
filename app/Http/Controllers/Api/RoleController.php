<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    private function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => $role->permissions()->orderBy('key')->pluck('key'),
            'users_count' => $role->users()->count(),
        ];
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => Role::query()->orderBy('name')->get()->map(fn (Role $r) => $this->present($r))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->guard->assertHoldsAll($request->user(), $data['permissions']);

        $role = DB::transaction(function () use ($data) {
            $role = Role::create(['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $role->permissions()->sync(Permission::idsFor($data['permissions']));

            return $role;
        });

        $this->audit->record('role.created', $role, after: $this->present($role));

        return response()->json($this->present($role), 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $data = $this->validated($request, $role);
        $actor = $request->user();
        $before = $this->present($role);

        if (isset($data['permissions'])) {
            $current = $before['permissions']->all();
            $changed = array_merge(array_diff($data['permissions'], $current), array_diff($current, $data['permissions']));
            $this->guard->assertHoldsAll($actor, array_values($changed));

            if (! $actor->is_owner && $actor->role_id === $role->id) {
                abort(403, __('pos.errors.self_access_change'));
            }
        }

        DB::transaction(function () use ($role, $data) {
            $role->update(array_intersect_key($data, array_flip(['name', 'description'])));
            if (isset($data['permissions'])) {
                $role->permissions()->sync(Permission::idsFor($data['permissions']));
            }
        });

        $this->audit->record('role.updated', $role, $before, $this->present($role));

        return response()->json($this->present($role));
    }

    public function destroy(Request $request, Role $role): JsonResponse
    {
        abort_if($role->users()->exists(), 422, __('pos.errors.role_in_use'));
        $this->guard->assertHoldsAll($request->user(), $role->permissions()->pluck('key')->all());

        $before = $this->present($role);
        $role->delete();
        $this->audit->record('role.deleted', null, $before, context: ['role_id' => $before['id']]);

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Role $role = null): array
    {
        $sometimes = $role ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$sometimes, 'string', 'max:60', Rule::unique('roles', 'name')->ignore($role?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => [$sometimes, 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(PermissionCatalog::all())],
        ]);
    }
}
