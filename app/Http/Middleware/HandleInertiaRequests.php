<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Establishment;
use App\Models\Tenant;
use App\Support\MfaService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Les valeurs sensibles au contexte sont des closures : Inertia les résout
     * après les middlewares de route (tenant, établissement, permissions).
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'app' => [
                'name' => config('app.name'),
                'product' => config('resto.name'),
                'version' => config('resto.version'),
                'environment' => app()->environment(),
                'locale' => app()->getLocale(),
                'currency' => config('resto.currency.code'),
                'currency_symbol' => config('resto.currency.symbol'),
                'timezone' => config('resto.timezone'),
            ],
            'auth' => fn () => $this->authPayload($request),
            'tenant' => fn () => $this->tenantPayload($request),
            'establishment' => fn () => $this->establishmentPayload($request),
            'tenants' => fn () => $this->tenantOptions($request),
            'establishments' => fn () => $this->establishmentOptions($request),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'info' => $request->session()->get('info'),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function authPayload(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $context = app(TenantContext::class);
        $mfa = app(MfaService::class);

        return [
            'user' => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'initials' => $user->initials,
                'is_platform_admin' => $user->isPlatformAdmin(),
                'locale' => $user->locale,
                'timezone' => $user->timezone,
            ],
            'permissions' => $user->permissionSlugs($context->establishment()),
            'mfa' => [
                'enabled' => $user->hasMfaEnabled(),
                'required' => $mfa->isRequiredFor($user),
                'verified' => $mfa->isVerified($request, $user),
                'recovery_codes_remaining' => $mfa->recoveryCodesRemaining($user),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tenantPayload(Request $request): ?array
    {
        $tenant = app(TenantContext::class)->tenant();

        if ($tenant === null) {
            return null;
        }

        $user = $request->user();
        $isOwner = $user?->isOwnerOf($tenant) ?? false;

        return [
            'id' => $tenant->getKey(),
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->status->value,
            'status_label' => $tenant->status->label(),
            'plan_code' => $tenant->plan_code,
            'plan_label' => $tenant->plan()['label'] ?? $tenant->plan_code,
            'currency' => $tenant->effectiveCurrency(),
            'timezone' => $tenant->effectiveTimezone(),
            'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            'is_owner' => $isOwner,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function establishmentPayload(Request $request): ?array
    {
        $establishment = app(TenantContext::class)->establishment();

        if ($establishment === null) {
            return null;
        }

        return [
            'id' => $establishment->getKey(),
            'name' => $establishment->name,
            'code' => $establishment->code,
            'type' => $establishment->type->value,
            'type_label' => $establishment->type->label(),
            'timezone' => $establishment->effectiveTimezone(),
            'currency' => $establishment->effectiveCurrency(),
            'is_active' => $establishment->is_active,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tenantOptions(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            return [];
        }

        return app(TenantContext::class)->bypass(
            fn () => $user->tenants()
                ->wherePivot('status', 'active')
                ->orderBy('name')
                ->get()
                ->map(fn (Tenant $tenant) => [
                    'id' => $tenant->getKey(),
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'status' => $tenant->status->value,
                    'status_label' => $tenant->status->label(),
                    'plan_label' => $tenant->plan()['label'] ?? $tenant->plan_code,
                ])
                ->all(),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function establishmentOptions(Request $request): array
    {
        $context = app(TenantContext::class);
        $tenant = $context->tenant();
        $user = $request->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        return $user->accessibleEstablishments($tenant)
            ->map(fn (Establishment $establishment) => [
                'id' => $establishment->getKey(),
                'name' => $establishment->name,
                'code' => $establishment->code,
                'type_label' => $establishment->type->label(),
                'is_active' => $establishment->is_active,
            ])
            ->all();
    }
}
