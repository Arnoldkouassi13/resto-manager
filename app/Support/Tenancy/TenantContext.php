<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Exceptions\TenantContextMissingException;
use App\Models\Establishment;
use App\Models\Tenant;

/**
 * Contexte de tenancy de la requête courante.
 *
 * Le contexte est un singleton "scoped" : il est remis à zéro entre les
 * requêtes (important pour Octane). Aucune requête métier ne doit s'exécuter
 * sans tenant, sauf contournement explicite et audité (seeders, support).
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    private ?Establishment $establishment = null;

    private int $bypassLevel = 0;

    public function setTenant(?Tenant $tenant): void
    {
        if ($this->tenant?->isNot($tenant) && $tenant !== null) {
            $this->establishment = null;
        }

        $this->tenant = $tenant;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function requireTenant(): Tenant
    {
        return $this->tenant ?? throw TenantContextMissingException::forRequest();
    }

    public function tenantId(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function requireTenantId(): int
    {
        return (int) $this->requireTenant()->getKey();
    }

    public function setEstablishment(?Establishment $establishment): void
    {
        if ($establishment !== null && $this->tenantId() !== null && (int) $establishment->tenant_id !== $this->tenantId()) {
            throw new \LogicException('L’établissement actif n’appartient pas au tenant actif.');
        }

        $this->establishment = $establishment;
    }

    public function establishment(): ?Establishment
    {
        return $this->establishment;
    }

    public function requireEstablishment(): Establishment
    {
        return $this->establishment ?? throw new \RuntimeException('Aucun établissement actif dans le contexte.');
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->establishment = null;
        $this->bypassLevel = 0;
    }

    public function isBypassing(): bool
    {
        return $this->bypassLevel > 0;
    }

    /**
     * Exécute une opération système hors du scope tenant.
     * Le contournement est volontairement local et non persistant.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function bypass(callable $callback): mixed
    {
        $this->bypassLevel++;

        try {
            return $callback();
        } finally {
            $this->bypassLevel = max(0, $this->bypassLevel - 1);
        }
    }
}
