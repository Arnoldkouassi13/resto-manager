<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TenantStatus;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[Fillable([
    'uuid',
    'name',
    'slug',
    'legal_name',
    'email',
    'phone',
    'country_code',
    'currency',
    'timezone',
    'locale',
    'status',
    'plan_code',
    'trial_ends_at',
    'subscription_ends_at',
])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            $tenant->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'trial_ends_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
        ];
    }

    public function establishments(): HasMany
    {
        return $this->hasMany(Establishment::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_users')
            ->withPivot(['status', 'is_owner', 'joined_at'])
            ->withTimestamps();
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function isAccessible(): bool
    {
        return $this->status->allowsAccess();
    }

    public function plan(): array
    {
        return config("resto.plans.{$this->plan_code}", config('resto.plans.starter'));
    }

    public function effectiveTimezone(): string
    {
        return $this->timezone ?: config('resto.timezone');
    }

    public function effectiveCurrency(): string
    {
        return $this->currency ?: config('resto.currency.code');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
