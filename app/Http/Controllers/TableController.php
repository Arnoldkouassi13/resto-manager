<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\TableService;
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

final class TableController extends Controller
{
    public function __construct(private readonly TableService $tables) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $activeOrders = DB::table('orders')
            ->join('table_assignments', function ($join): void {
                $join->on('table_assignments.order_id', '=', 'orders.id')
                    ->on('table_assignments.tenant_id', '=', 'orders.tenant_id')
                    ->whereNull('table_assignments.released_at');
            })
            ->join('dining_tables', function ($join): void {
                $join->on('dining_tables.id', '=', 'table_assignments.dining_table_id')
                    ->on('dining_tables.tenant_id', '=', 'orders.tenant_id');
            })
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->whereNotIn('orders.status', ['served', 'cancelled'])
            ->orderByDesc('orders.id')
            ->get([
                'orders.id',
                'orders.number',
                'orders.status',
                'orders.total_minor',
                'table_assignments.dining_table_id',
                'dining_tables.code as table_code',
            ])
            ->map(fn ($order) => [
                'id' => (int) $order->id,
                'number' => (string) $order->number,
                'status' => (string) $order->status,
                'total_minor' => (int) $order->total_minor,
                'table_id' => (int) $order->dining_table_id,
                'table_code' => (string) $order->table_code,
            ])
            ->all();

        return Inertia::render('Tables/Index', [
            'zones' => $this->tables->board($tenantId, $establishmentId),
            'activeOrders' => $activeOrders,
            'can' => [
                'view' => $request->user()->hasPermission('tables.view', $context->establishment()),
                'manage' => $request->user()->hasPermission('tables.manage', $context->establishment()),
            ],
        ]);
    }

    public function storeZone(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        try {
            $this->tables->createZone([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'name' => (string) $data['name'],
                'slug' => $data['slug'] ?? null,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'created_by' => (int) $request->user()->getKey(),
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'name');
        }

        return back()->with('success', 'Zone de service créée.');
    }

    public function storeTable(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'zone_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:80'],
            'code' => ['required', 'string', 'max:40'],
            'capacity' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'position_x' => ['nullable', 'numeric'],
            'position_y' => ['nullable', 'numeric'],
            'shape' => ['nullable', Rule::in(['rect', 'round', 'square'])],
        ]);

        if (! $this->zoneExists($tenantId, $establishmentId, (int) $data['zone_id'])) {
            abort(404);
        }

        try {
            $result = $this->tables->createTable([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'zone_id' => (int) $data['zone_id'],
                'name' => (string) $data['name'],
                'code' => (string) $data['code'],
                'capacity' => (int) ($data['capacity'] ?? 1),
                'position_x' => ($data['position_x'] ?? null) === null ? null : (float) $data['position_x'],
                'position_y' => ($data['position_y'] ?? null) === null ? null : (float) $data['position_y'],
                'shape' => (string) ($data['shape'] ?? 'rect'),
                'created_by' => (int) $request->user()->getKey(),
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'code');
        }

        return back()->with('success', sprintf('Table %s créée.', $result['code']));
    }

    public function moveOrder(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'order_id' => ['required', 'integer', 'min:1'],
            'table_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->findTableOrFail($tenantId, $establishmentId, (int) $data['table_id']);

        if (! $this->orderExists($tenantId, $establishmentId, (int) $data['order_id'])) {
            abort(404);
        }

        try {
            $this->tables->moveOrder(
                $tenantId,
                $establishmentId,
                (int) $data['order_id'],
                (int) $data['table_id'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'table_id');
        }

        return back()->with('success', 'Commande déplacée vers la table choisie.');
    }

    public function groupTables(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'table_ids' => ['required', 'array', 'min:2'],
            'table_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        foreach ($data['table_ids'] as $tableId) {
            $this->findTableOrFail($tenantId, $establishmentId, (int) $tableId);
        }

        try {
            $this->tables->groupTables(
                $tenantId,
                $establishmentId,
                [
                    'name' => $data['name'] ?? null,
                    'table_ids' => array_map('intval', $data['table_ids']),
                    'created_by' => (int) $request->user()->getKey(),
                ],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'table_ids');
        }

        return back()->with('success', 'Groupe de tables créé.');
    }

    public function startCleaning(TenantContext $context, int $table): RedirectResponse
    {
        return $this->changeCleaningStatus($context, $table, true);
    }

    public function finishCleaning(TenantContext $context, int $table): RedirectResponse
    {
        return $this->changeCleaningStatus($context, $table, false);
    }

    private function changeCleaningStatus(TenantContext $context, int $tableId, bool $start): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findTableOrFail($tenantId, $establishmentId, $tableId);

        try {
            if ($start) {
                $this->tables->startCleaning($tenantId, $establishmentId, $tableId, (int) auth()->id());
            } else {
                $this->tables->finishCleaning($tenantId, $establishmentId, $tableId, (int) auth()->id());
            }
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'table');
        }

        return back()->with('success', $start ? 'Nettoyage de la table démarré.' : 'Table de nouveau disponible.');
    }

    private function zoneExists(int $tenantId, int $establishmentId, int $zoneId): bool
    {
        return DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $zoneId)
            ->where('is_active', true)
            ->exists();
    }

    private function tableExists(int $tenantId, int $establishmentId, int $tableId): bool
    {
        return DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $tableId)
            ->exists();
    }

    private function orderExists(int $tenantId, int $establishmentId, int $orderId): bool
    {
        return DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->exists();
    }

    private function findTableOrFail(int $tenantId, int $establishmentId, int $tableId): void
    {
        if (! $this->tableExists($tenantId, $establishmentId, $tableId)) {
            abort(404);
        }
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
