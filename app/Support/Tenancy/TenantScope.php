<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Exceptions\TenantContextMissingException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model)
    {
        $context = app(TenantContext::class);

        if ($context->isBypassing()) {
            return;
        }

        $tenantId = $context->tenantId();

        if ($tenantId === null) {
            throw TenantContextMissingException::forModel($model::class);
        }

        /** @var Model&object{getTenantColumnName(): string} $model */
        $builder->where(
            $model->qualifyColumn($model->getTenantColumnName()),
            $tenantId,
        );
    }
}
