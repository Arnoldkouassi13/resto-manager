<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'tenant_id',
    'user_id',
    'actor_name',
    'action',
    'description',
    'auditable_type',
    'auditable_id',
    'old_values',
    'new_values',
    'metadata',
    'ip_address',
    'user_agent',
    'request_id',
    'created_at',
])]
class AuditLog extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('Les journaux d’audit sont immuables.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Les journaux d’audit ne peuvent pas être supprimés.');
        });
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
