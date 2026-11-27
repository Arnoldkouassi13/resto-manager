<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Résout le contexte multi-tenant des requêtes API à partir d'en-têtes
 * numériques validés, jamais d'une valeur de confiance envoyée par le client.
 * L'appartenance et l'affectation sont revérifiées côté serveur pour chaque
 * requête ; un contexte étranger est opaque (404) plutôt que explicite.
 */
class ResolveApiTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(401, 'Authentification requise.');
        }

        $tenantId = $this->headerId($request, 'X-Tenant-Id');
        $establishmentId = $this->headerId($request, 'X-Establishment-Id');

        if ($tenantId === null || $establishmentId === null) {
            return $this->error(400, 'Les en-têtes X-Tenant-Id et X-Establishment-Id sont requis.');
        }

        $context = app(TenantContext::class);

        $membership = $context->bypass(fn () => $user->tenantMemberships()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first(),
        );

        if ($membership === null) {
            return $this->error(404, 'Entreprise introuvable.');
        }

        $tenant = $context->bypass(fn () => Tenant::query()->find($tenantId));

        if ($tenant === null || ! $tenant->isAccessible()) {
            return $this->error(404, 'Entreprise introuvable.');
        }

        $establishment = $context->bypass(fn () => $user->accessibleEstablishments($tenant)
            ->firstWhere('id', $establishmentId),
        );

        if ($establishment === null) {
            return $this->error(404, 'Établissement introuvable.');
        }

        $context->setTenant($tenant);
        $context->setEstablishment($establishment);
        $request->attributes->set('api_tenant_id', $tenantId);
        $request->attributes->set('api_establishment_id', $establishmentId);
        app()->setLocale($tenant->locale ?: config('resto.locale'));

        return $next($request);
    }

    private function headerId(Request $request, string $name): ?int
    {
        $value = $request->header($name);

        if (! is_string($value) || preg_match('/^[1-9][0-9]{0,18}$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    private function error(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
