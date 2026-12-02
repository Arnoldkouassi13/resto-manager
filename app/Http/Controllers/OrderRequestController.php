<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Ordering\PublicOrderingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Traitement par le personnel des demandes de commande publiques.
 *
 * L’acceptation crée une commande réelle via `OrderService`, avec l’utilisateur
 * courant comme auteur : la contrainte `orders.created_by` reste respectée.
 */
final class OrderRequestController extends Controller
{
    public function __construct(
        private readonly PublicOrderingService $ordering,
    ) {}

    public function accept(Request $request, TenantContext $context, int $orderRequest): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        try {
            $result = $this->ordering->accept(
                $tenantId,
                $establishmentId,
                $orderRequest,
                (int) $request->user()->getKey(),
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $message = $result['table_assigned']
            ? sprintf('Commande %s créée et table affectée.', $result['number'])
            : sprintf('Commande %s créée sans table : aucune table libre n’était disponible.', $result['number']);

        return back()->with('success', $message);
    }

    public function reject(Request $request, TenantContext $context, int $orderRequest): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:240'],
        ]);

        try {
            $this->ordering->reject(
                $tenantId,
                $establishmentId,
                $orderRequest,
                (int) $request->user()->getKey(),
                (string) ($data['reason'] ?? ''),
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'reason' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', 'Demande publique refusée.');
    }
}
