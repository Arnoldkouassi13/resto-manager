<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id',
    'establishment_id',
    'key',
    'value',
    'value_type',
    'group_name',
])]
class EstablishmentSetting extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }
}
