<?php

namespace App\Models;

use App\Support\PermissionCatalog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Fillable(['name', 'username', 'role_id', 'active', 'locale'])]
#[Hidden(['pin_hash', 'owner_guard', 'failed_pin_attempts'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    public const MAX_PIN_ATTEMPTS = 5;

    public const LOCKOUT_MINUTES = 15;

    /** Mirrors the column defaults so new, unsaved/unrefreshed models are complete. */
    protected $attributes = [
        'role_id' => null,
        'is_owner' => false,
        'active' => true,
        'failed_pin_attempts' => 0,
        'locked_until' => null,
        'locale' => 'en',
        'last_login_at' => null,
    ];

    /** @var list<string>|null */
    private ?array $permissionCache = null;

    protected function casts(): array
    {
        return [
            'is_owner' => 'boolean',
            'active' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function permissionOverrides(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'user_permissions')->withPivot('effect');
    }

    public function getAuthPasswordName(): string
    {
        return 'pin_hash';
    }

    public function getAuthPassword(): string
    {
        return $this->pin_hash;
    }

    /** No "remember me" for shared POS devices. */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /**
     * Effective permissions: Owner gets everything; everyone else gets
     * role permissions + per-user grants - per-user denies.
     *
     * @return list<string>
     */
    public function effectivePermissions(): array
    {
        if ($this->permissionCache !== null) {
            return $this->permissionCache;
        }

        if ($this->is_owner) {
            return $this->permissionCache = PermissionCatalog::all();
        }

        $keys = $this->loadMissing('role')->role?->permissions()->pluck('key')->all() ?? [];

        foreach ($this->permissionOverrides()->get() as $override) {
            if ($override->pivot->effect === 'grant') {
                $keys[] = $override->key;
            } else {
                $keys = array_diff($keys, [$override->key]);
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $this->permissionCache = $keys;
    }

    public function hasPermission(string $key): bool
    {
        return $this->active && in_array($key, $this->effectivePermissions(), true);
    }

    public function flushPermissionCache(): void
    {
        $this->permissionCache = null;
        $this->unsetRelation('role');
    }

    /** @return array<string, mixed> */
    public function toAuditArray(): array
    {
        return [
            'name' => $this->name,
            'username' => $this->username,
            'role_id' => $this->role_id,
            'active' => $this->active,
            'locale' => $this->locale,
            'is_owner' => $this->is_owner,
        ];
    }
}
