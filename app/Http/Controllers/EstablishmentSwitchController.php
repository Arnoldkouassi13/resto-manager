<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Establishment;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EstablishmentSwitchController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'establishment_id' => ['required', 'integer', 'exists:establishments,id'],
        ]);

        $establishment = Establishment::query()->findOrFail($validated['establishment_id']);
        $user = $request->user();

        if (! $user->canAccessEstablishment($establishment)) {
            abort(403, 'Vous n’avez pas accès à cet établissement.');
        }

        $previousId = $context->establishment()?->getKey();
        $context->setEstablishment($establishment);
        $request->session()->put('establishment_id', $establishment->getKey());

        $audit->log(
            action: 'establishment.switched',
            subject: $establishment,
            metadata: ['from_establishment_id' => $previousId, 'to_establishment_id' => $establishment->getKey()],
            description: 'Changement d’établissement actif.',
        );

        return back()->with('success', "Établissement actif : {$establishment->name}.");
    }
}
