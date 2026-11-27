<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Exceptions\CrossTenantAccessException;
use App\Exceptions\TenantContextMissingException;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Isole automatiquement un modèle par tenant.
 *
 * - lecture : filtre global sur tenant_id ;
 * - écriture : remplit tenant_id depuis le contexte ;
 * - modification : interdit tout changement de tenant_id.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            /** @var Model&object{tenant_id: int|null, getTenantColumnName(): string} $model */
            $context = app(TenantContext::class);
            $column = $model->getTenantColumnName();
            $current = $model->getAttribute($column);
            $tenantId = $context->tenantId();

            if ($context->isBypassing()) {
                if ($current === null) {
                    throw new TenantContextMissingException(sprintf(
                        'Création système refusée sur [%s] : tenant_id doit être fourni explicitement.',
                        $model::class,
                    ));
                }

                return;
            }

            if ($tenantId === null) {
                throw TenantContextMissingException::forModel($model::class);
            }

            if ($current !== null && (int) $current !== $tenantId) {
                throw CrossTenantAccessException::forModel($model::class, $tenantId, (int) $current);
            }

            $model->setAttribute($column, $tenantId);
        });

        static::updating(function (Model $model): void {
            if (! $model->isDirty($model->getTenantColumnName())) {
                return;
            }

            throw new \LogicException(sprintf(
                'Le tenant_id de [%s] est immuable après création.',
                $model::class,
            ));
        });
    }

    public function getTenantColumnName(): string
    {
        return 'tenant_id';
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
