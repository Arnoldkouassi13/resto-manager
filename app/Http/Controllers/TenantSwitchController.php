<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TenantSwitchController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
        ]);

        $tenant = Tenant::query()->findOrFail($validated['tenant_id']);
        $user = $request->user();

        if (! $user->isMemberOf($tenant)) {
            abort(403, 'Vous n’êtes pas membre de cette entreprise.');
        }

        if (! $tenant->isAccessible()) {
            abort(403, 'Cette entreprise est suspendue ou résiliée.');
        }

        $previousTenantId = $context->tenantId();
        $context->setTenant($tenant);
        $request->session()->put('tenant_id', $tenant->getKey());
        $request->session()->forget('establishment_id');

        $audit->log(
            action: 'tenant.switched',
            subject: $tenant,
            metadata: ['from_tenant_id' => $previousTenantId, 'to_tenant_id' => $tenant->getKey()],
            description: 'Changement d’entreprise active.',
        );

        return redirect()
            ->route('dashboard')
            ->with('success', "Entreprise active : {$tenant->name}.");
    }
}
