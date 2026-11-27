<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstablishmentType;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\EstablishmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[Fillable([
    'uuid',
    'tenant_id',
    'name',
    'slug',
    'code',
    'type',
    'address',
    'city',
    'country_code',
    'phone',
    'email',
    'timezone',
    'currency',
    'is_active',
    'opened_at',
])]
class Establishment extends Model
{
    /** @use HasFactory<EstablishmentFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (Establishment $establishment): void {
            $establishment->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'type' => EstablishmentType::class,
            'is_active' => 'boolean',
            'opened_at' => 'datetime',
        ];
    }

    public function userRoles(): HasMany
    {
        return $this->hasMany(UserEstablishmentRole::class);
    }

    public function effectiveTimezone(): string
    {
        return $this->timezone ?: $this->tenant?->effectiveTimezone() ?: config('resto.timezone');
    }

    public function effectiveCurrency(): string
    {
        return $this->currency ?: $this->tenant?->effectiveCurrency() ?: config('resto.currency.code');
    }
}
