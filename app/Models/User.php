<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserStatus;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'uuid',
    'name',
    'email',
    'phone',
    'password',
    'status',
    'is_platform_admin',
    'locale',
    'timezone',
    'avatar_path',
    'last_login_at',
    'password_changed_at',
])]
#[Hidden(['password', 'remember_token', 'mfa_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** @var array<string, bool> */
    private array $permissionCache = [];

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'is_platform_admin' => 'boolean',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'mfa_enabled_at' => 'datetime',
            'mfa_last_used_at' => 'datetime',
        ];
    }

    public function tenantMemberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users')
            ->withPivot(['status', 'is_owner', 'joined_at'])
            ->withTimestamps();
    }

    public function establishmentRoles(): HasMany
    {
        return $this->hasMany(UserEstablishmentRole::class);
    }

    public function isActive(): bool
    {
        return $this->status instanceof UserStatus
            ? $this->status->canAuthenticate()
            : $this->status === UserStatus::Active->value;
    }

    public function isPlatformAdmin(): bool
    {
        return (bool) $this->is_platform_admin;
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && filled($this->mfa_secret);
    }

    public function membershipFor(Tenant $tenant): ?TenantUser
    {
        return app(TenantContext::class)->bypass(
            fn () => $this->tenantMemberships()
                ->where('tenant_id', $tenant->getKey())
                ->first(),
        );
    }

    public function isMemberOf(Tenant $tenant): bool
    {
        return app(TenantContext::class)->bypass(
            fn () => $this->tenantMemberships()
                ->where('tenant_id', $tenant->getKey())
                ->where('status', 'active')
                ->exists(),
        );
    }

    public function isOwnerOf(Tenant $tenant): bool
    {
        return app(TenantContext::class)->bypass(
            fn () => $this->tenantMemberships()
                ->where('tenant_id', $tenant->getKey())
                ->where('status', 'active')
                ->where('is_owner', true)
                ->exists(),
        );
    }

    /**
     * @return Collection<int, Establishment>
     */
    public function accessibleEstablishments(Tenant $tenant): Collection
    {
        if ($this->isPlatformAdmin() || $this->isOwnerOf($tenant)) {
            return Establishment::query()
                ->where('tenant_id', $tenant->getKey())
                ->orderBy('name')
                ->get();
        }

        $ids = $this->establishmentRoles()
            ->where('tenant_id', $tenant->getKey())
            ->distinct()
            ->pluck('establishment_id');

        if ($ids->isEmpty()) {
            return collect();
        }

        return Establishment::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<int, int>
     */
    public function accessibleEstablishmentIds(Tenant $tenant): array
    {
        return $this->accessibleEstablishments($tenant)->pluck('id')->all();
    }

    public function canAccessEstablishment(Establishment $establishment): bool
    {
        if ((int) $establishment->tenant_id !== (int) app(TenantContext::class)->tenantId()) {
            return false;
        }

        if ($this->isPlatformAdmin()) {
            return true;
        }

        $tenant = $establishment->tenant;

        if ($tenant !== null && $this->isOwnerOf($tenant)) {
            return true;
        }

        return $this->establishmentRoles()
            ->where('tenant_id', $establishment->tenant_id)
            ->where('establishment_id', $establishment->getKey())
            ->exists();
    }

    public function hasPermission(string $permission, ?Establishment $establishment = null): bool
    {
        if ($this->isPlatformAdmin()) {
            return true;
        }

        $tenant = app(TenantContext::class)->tenant();

        if ($tenant === null) {
            return false;
        }

        if ($this->isOwnerOf($tenant)) {
            return true;
        }

        $cacheKey = $tenant->getKey().'|'.($establishment?->getKey() ?? 'all').'|'.$permission;

        if (array_key_exists($cacheKey, $this->permissionCache)) {
            return $this->permissionCache[$cacheKey];
        }

        $allowed = $this->establishmentRoles()
            ->where('tenant_id', $tenant->getKey())
            ->when($establishment, fn ($query) => $query->where('establishment_id', $establishment->getKey()))
            ->whereHas('role.permissions', fn ($query) => $query->where('slug', $permission))
            ->exists();

        return $this->permissionCache[$cacheKey] = $allowed;
    }

    /**
     * @return array<int, string>
     */
    public function permissionSlugs(?Establishment $establishment = null): array
    {
        if ($this->isPlatformAdmin()) {
            return ['*'];
        }

        $tenant = app(TenantContext::class)->tenant();

        if ($tenant === null) {
            return [];
        }

        if ($this->isOwnerOf($tenant)) {
            return Permission::query()->orderBy('slug')->pluck('slug')->all();
        }

        return $this->establishmentRoles()
            ->where('tenant_id', $tenant->getKey())
            ->when($establishment, fn ($query) => $query->where('establishment_id', $establishment->getKey()))
            ->with('role.permissions:id,slug')
            ->get()
            ->flatMap(fn (UserEstablishmentRole $assignment) => $assignment->role?->permissions->pluck('slug') ?? [])
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function getInitialsAttribute(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];

        if (count($parts) === 0) {
            return '?';
        }

        $initials = mb_substr($parts[0], 0, 1);

        if (count($parts) > 1) {
            $initials .= mb_substr($parts[count($parts) - 1], 0, 1);
        }

        return mb_strtoupper($initials);
    }
}
