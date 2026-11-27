<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Stocks\InventoryService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryController extends Controller
{
    public function __construct(private readonly InventoryService $inventories) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();

        $sessions = DB::table('inventory_sessions')
            ->leftJoin('establishments', 'establishments.id', '=', 'inventory_sessions.establishment_id')
            ->where('inventory_sessions.tenant_id', $tenantId)
            ->orderByDesc('inventory_sessions.id')
            ->get([
                'inventory_sessions.id',
                'inventory_sessions.reference',
                'inventory_sessions.status',
                'inventory_sessions.opened_at',
                'inventory_sessions.closed_at',
                'inventory_sessions.establishment_id',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($session) => [
                'id' => (int) $session->id,
                'reference' => (string) $session->reference,
                'status' => (string) $session->status,
                'opened_at' => $session->opened_at,
                'closed_at' => $session->closed_at,
                'establishment_id' => (int) $session->establishment_id,
                'establishment_name' => $session->establishment_name,
                'counts' => [],
            ])
            ->all();

        $sessionIds = collect($sessions)->pluck('id')->all();
        $countsBySession = DB::table('inventory_counts')
            ->join('products', 'products.id', '=', 'inventory_counts.product_id')
            ->join('units', 'units.id', '=', 'inventory_counts.unit_id')
            ->where('inventory_counts.tenant_id', $tenantId)
            ->whereIn('inventory_counts.inventory_session_id', $sessionIds)
            ->orderBy('inventory_counts.id')
            ->get([
                'inventory_counts.id',
                'inventory_counts.inventory_session_id',
                'inventory_counts.product_id',
                'inventory_counts.theoretical_quantity',
                'inventory_counts.counted_quantity',
                'inventory_counts.difference_quantity',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->groupBy(fn ($count) => (int) $count->inventory_session_id);

        $sessions = collect($sessions)
            ->map(fn (array $session) => $session + [
                'counts' => $countsBySession->get($session['id'], collect())
                    ->map(fn ($count) => [
                        'id' => (int) $count->id,
                        'product_id' => (int) $count->product_id,
                        'product_name' => (string) $count->product_name,
                        'unit_code' => (string) $count->unit_code,
                        'theoretical_quantity' => (float) $count->theoretical_quantity,
                        'counted_quantity' => (float) $count->counted_quantity,
                        'difference_quantity' => (float) $count->difference_quantity,
                    ])
                    ->all(),
            ])
            ->all();

        return Inertia::render('Inventories/Index', [
            'sessions' => $sessions,
            'options' => [
                'establishments' => $this->options('establishments', $tenantId),
                'products' => $this->options('products', $tenantId),
                'units' => DB::table('units')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code'])
                    ->map(fn ($unit) => ['value' => (string) $unit->id, 'label' => $unit->code])
                    ->all(),
            ],
            'can' => [
                'view' => $request->user()->hasPermission('stocks.view'),
                'manage' => $request->user()->hasPermission('inventories.manage'),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $request->validate([
            'establishment_id' => [Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'reference' => [
                'required',
                'string',
                'max:80',
                Rule::unique('inventory_sessions', 'reference')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->inventories->open(
            $tenantId,
            (int) $data['establishment_id'],
            $data['reference'],
            $request->user()->getKey(),
            $data['notes'] ?? null,
        );

        return back()->with('success', 'Inventaire ouvert.');
    }

    public function count(Request $request, TenantContext $context, int $session): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $request->validate([
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'counted_quantity' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->inventories->count(
            $tenantId,
            $session,
            (int) $data['product_id'],
            (int) $data['unit_id'],
            (float) $data['counted_quantity'],
            $data['notes'] ?? null,
        );

        return back()->with('success', 'Comptage enregistré.');
    }

    public function markCounted(Request $request, TenantContext $context, int $session): RedirectResponse
    {
        $this->inventories->markCounted(
            $context->requireTenantId(),
            $session,
            $request->user()->getKey(),
        );

        return back()->with('success', 'Comptage terminé.');
    }

    public function close(Request $request, TenantContext $context, int $session): RedirectResponse
    {
        $this->inventories->close(
            $context->requireTenantId(),
            $session,
            $request->user()->getKey(),
        );

        return back()->with('success', 'Inventaire clôturé avec écritures compensatoires.');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function options(string $table, int $tenantId): array
    {
        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) $row->name])
            ->all();
    }
}
