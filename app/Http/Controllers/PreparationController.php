<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\StationTicketService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class PreparationController extends Controller
{
    private const STATUSES = ['new', 'pending', 'preparing', 'ready', 'handed', 'cancelled'];

    public function __construct(private readonly StationTicketService $tickets) {}

    public function kitchen(Request $request, TenantContext $context): Response
    {
        return $this->index($request, $context, 'kitchen');
    }

    public function bar(Request $request, TenantContext $context): Response
    {
        return $this->index($request, $context, 'bar');
    }

    public function updateKitchen(Request $request, TenantContext $context, int $ticket): RedirectResponse
    {
        return $this->transition($request, $context, $ticket, 'kitchen');
    }

    public function updateBar(Request $request, TenantContext $context, int $ticket): RedirectResponse
    {
        return $this->transition($request, $context, $ticket, 'bar');
    }

    public function index(Request $request, TenantContext $context, string $kind): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $permission = $this->permissionFor($kind);

        return Inertia::render('Preparation/Index', [
            'kind' => $kind,
            'tickets' => $this->tickets->board($tenantId, $establishmentId, $kind),
            'statuses' => self::STATUSES,
            'can' => [
                'manage' => $request->user()->hasPermission($permission, $context->establishment()),
            ],
        ]);
    }

    public function transition(Request $request, TenantContext $context, int $ticket, string $kind): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findTicketOrFail($tenantId, $establishmentId, $ticket, $kind);

        $data = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);

        try {
            $this->tickets->transition(
                $tenantId,
                $establishmentId,
                $ticket,
                (string) $data['status'],
                $kind,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception);
        }

        return back()->with('success', sprintf('Bon %s mis à jour.', $ticket));
    }

    private function permissionFor(string $kind): string
    {
        return match ($kind) {
            'kitchen' => 'kitchen.manage',
            'bar' => 'bar.manage',
            default => abort(404),
        };
    }

    private function findTicketOrFail(int $tenantId, int $establishmentId, int $ticketId, string $kind): void
    {
        $exists = DB::table('station_tickets')
            ->join('preparation_stations', function ($join): void {
                $join->on('preparation_stations.id', '=', 'station_tickets.station_id')
                    ->on('preparation_stations.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'station_tickets.order_id')
                    ->on('orders.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->where('station_tickets.tenant_id', $tenantId)
            ->where('station_tickets.id', $ticketId)
            ->where('preparation_stations.establishment_id', $establishmentId)
            ->where('preparation_stations.kind', $kind)
            ->where('orders.establishment_id', $establishmentId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    private function throwServiceError(Throwable $exception): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        throw $exception;
    }
}
