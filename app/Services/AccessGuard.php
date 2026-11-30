<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Rules that stop privilege escalation and protect the Owner.
 *
 * - Nobody but the Owner can change the Owner; the Owner cannot demote or deactivate themselves.
 * - A non-Owner cannot change their own role, permissions or active state.
 * - A non-Owner can only hand out (or take away) permissions they hold themselves.
 */
final class AccessGuard
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Field-level check inside an action the route already allowed (e.g. changing a price). Denials are audited. */
    public function assertPermission(User $actor, string $key): void
    {
        if ($actor->hasPermission($key)) {
            return;
        }

        $this->audit->record('access.denied', context: ['permission' => [$key], 'field_level' => true], actor: $actor);
        $this->deny('pos.errors.forbidden');
    }

    public function assertCanManageUser(User $actor, User $target): void
    {
        if ($target->is_owner && ! $actor->is_owner) {
            $this->deny('pos.errors.owner_protected');
        }
    }

    /** Role, overrides and active state of oneself are off-limits (Owner included, to avoid self-lockout). */
    public function assertNotSelfAccessChange(User $actor, User $target): void
    {
        if ($actor->is($target)) {
            $this->deny('pos.errors.self_access_change');
        }
    }

    /** @param list<string> $keys */
    public function assertHoldsAll(User $actor, array $keys, string $field = 'permissions'): void
    {
        if ($actor->is_owner) {
            return;
        }

        $missing = array_values(array_diff($keys, $actor->effectivePermissions()));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                $field => __('pos.errors.cannot_grant_unheld', ['keys' => implode(', ', $missing)]),
            ]);
        }
    }

    public function assertCanAssignRole(User $actor, ?Role $role): void
    {
        if ($role !== null) {
            $this->assertHoldsAll($actor, $role->permissions()->pluck('key')->all(), 'role_id');
        }
    }

    private function deny(string $messageKey): never
    {
        throw new HttpException(403, __($messageKey));
    }
}
