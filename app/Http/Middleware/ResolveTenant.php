<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $context = app(TenantContext::class);

        $membership = $this->resolveMembership($request, $context);

        if ($membership === null) {
            return $this->error(
                $request,
                403,
                'Aucune entreprise active',
                'Votre compte n’est rattaché à aucune entreprise active. Contactez votre administrateur.',
            );
        }

        $tenant = Tenant::query()->find($membership->tenant_id);

        if ($tenant === null || ! $tenant->isAccessible()) {
            return $this->error(
                $request,
                403,
                'Entreprise indisponible',
                'Cette entreprise est suspendue ou résiliée. Contactez le support.',
            );
        }

        $context->setTenant($tenant);
        $request->session()->put('tenant_id', $tenant->getKey());
        app()->setLocale($tenant->locale ?: config('resto.locale'));

        $establishments = $user->accessibleEstablishments($tenant);
        $requestedId = (int) $request->session()->get('establishment_id', 0);
        $establishment = $establishments->firstWhere('id', $requestedId) ?? $establishments->first();

        if ($establishment === null) {
            return $this->error(
                $request,
                403,
                'Aucun établissement accessible',
                'Votre compte n’est affecté à aucun établissement actif pour cette entreprise.',
            );
        }

        $context->setEstablishment($establishment);
        $request->session()->put('establishment_id', $establishment->getKey());

        return $next($request);
    }

    private function resolveMembership(Request $request, TenantContext $context): ?object
    {
        $user = $request->user();
        $requestedTenantId = (int) $request->session()->get('tenant_id', 0);

        return $context->bypass(function () use ($user, $requestedTenantId) {
            $memberships = $user->tenantMemberships()
                ->where('status', 'active')
                ->orderByDesc('is_owner');

            if ($requestedTenantId > 0) {
                $membership = (clone $memberships)
                    ->where('tenant_id', $requestedTenantId)
                    ->first();

                if ($membership !== null) {
                    return $membership;
                }
            }

            return $memberships->first();
        });
    }

    private function error(Request $request, int $status, string $title, string $message): Response
    {
        return Inertia::render('Errors/Error', [
            'status' => $status,
            'title' => $title,
            'message' => $message,
        ])->toResponse($request)->setStatusCode($status);
    }
}
