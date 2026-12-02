<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\ProductUnavailableException;
use App\Support\Catalog\AvailabilityService;
use App\Support\Ordering\PublicOrderingService;
use App\Support\Service\OrderService;
use App\Support\Service\StationTicketService;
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

final class OrderController extends Controller
{
    private const STATUSES = ['pending', 'sent', 'preparing', 'ready', 'awaiting_payment', 'served', 'cancelled'];

    public function __construct(
        private readonly OrderService $orders,
        private readonly TableService $tables,
        private readonly StationTicketService $stationTickets,
        private readonly AvailabilityService $availability,
        private readonly PublicOrderingService $publicOrdering,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $currencyCode = (string) $context->requireEstablishment()->effectiveCurrency();

        $rows = DB::table('orders')
            ->leftJoin('dining_tables', function ($join): void {
                $join->on('dining_tables.current_order_id', '=', 'orders.id')
                    ->on('dining_tables.tenant_id', '=', 'orders.tenant_id');
            })
            ->leftJoin('users as servers', 'servers.id', '=', 'orders.assigned_server_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->orderByDesc('orders.id')
            ->limit(120)
            ->get([
                'orders.id',
                'orders.number',
                'orders.channel',
                'orders.status',
                'orders.customer_name',
                'orders.total_minor',
                'orders.currency_code',
                'orders.assigned_server_id',
                'orders.stock_reserved_at',
                'orders.stock_reservation_details',
                'orders.created_at',
                'orders.served_at',
                'servers.name as server_name',
                'dining_tables.id as table_id',
                'dining_tables.code as table_code',
                'dining_tables.name as table_name',
            ]);

        $itemRows = DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get(['id', 'order_id', 'product_name', 'quantity', 'notes', 'status', 'unit_price_minor', 'total_minor'])
            ->groupBy('order_id');

        $orders = $rows->map(function ($row) use ($itemRows): array {
            $items = $itemRows->get((int) $row->id, collect())->map(fn ($item) => [
                'id' => (int) $item->id,
                'product_name' => (string) $item->product_name,
                'quantity' => (float) $item->quantity,
                'notes' => $item->notes,
                'status' => (string) $item->status,
                'unit_price_minor' => (int) $item->unit_price_minor,
                'total_minor' => (int) $item->total_minor,
            ])->all();

            return [
                'id' => (int) $row->id,
                'number' => (string) $row->number,
                'channel' => (string) $row->channel,
                'status' => (string) $row->status,
                'customer_name' => $row->customer_name,
                'total_minor' => (int) $row->total_minor,
                'currency_code' => (string) $row->currency_code,
                'assigned_server_id' => $row->assigned_server_id === null ? null : (int) $row->assigned_server_id,
                'server_name' => $row->server_name,
                'table_id' => $row->table_id === null ? null : (int) $row->table_id,
                'table_code' => $row->table_code,
                'table_name' => $row->table_name,
                'stock_reserved_at' => $row->stock_reserved_at,
                'reservation_lines' => count($this->reservationDetails($row->stock_reservation_details)),
                'created_at' => $row->created_at,
                'served_at' => $row->served_at,
                'items' => $items,
            ];
        })->all();

        $tickets = $this->stationTickets->byOrderIds(
            $tenantId,
            $establishmentId,
            $rows->pluck('id')->map('intval')->all(),
        );

        $products = DB::table('products')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenantId)
            ->where('products.is_active', true)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->get(['products.id', 'products.name', 'products.slug', 'products.track_stock', 'units.code as unit_code'])
            ->map(function ($product) use ($tenantId, $establishmentId): array {
                $availability = $this->availability->resolve(
                    $tenantId,
                    $establishmentId,
                    (int) $product->id,
                    null,
                    1.0,
                );

                return [
                    'id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'slug' => (string) $product->slug,
                    'unit_code' => (string) $product->unit_code,
                    'track_stock' => (bool) $product->track_stock,
                    'is_available' => (bool) $availability['is_available'],
                    'reason' => $availability['reason'],
                    'remaining' => $this->availability->remainingQuantity(
                        $tenantId,
                        $establishmentId,
                        (int) $product->id,
                    ),
                ];
            })
            ->all();

        $servers = DB::table('tenant_users')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->join('user_establishment_roles', 'user_establishment_roles.user_id', '=', 'users.id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.status', 'active')
            ->where('user_establishment_roles.tenant_id', $tenantId)
            ->where('user_establishment_roles.establishment_id', $establishmentId)
            ->where('users.status', 'active')
            ->distinct()
            ->orderBy('users.name')
            ->get(['users.id', 'users.name'])
            ->map(fn ($server) => [
                'id' => (int) $server->id,
                'name' => (string) $server->name,
            ])
            ->all();

        return Inertia::render('Orders/Index', [
            'orders' => $orders,
            'tickets' => $tickets,
            'incomingRequests' => $this->publicOrdering->pendingRequests($tenantId, $establishmentId),
            'products' => $products,
            'servers' => $servers,
            'zones' => $this->tables->board($tenantId, $establishmentId),
            'currencyCode' => $currencyCode,
            'statuses' => self::STATUSES,
            'can' => [
                'view' => $request->user()->hasPermission('orders.view', $context->establishment()),
                'manage' => $request->user()->hasPermission('orders.manage', $context->establishment()),
                'createSale' => $request->user()->hasPermission('sales.create', $context->establishment()),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $user = $request->user();

        $data = $request->validate([
            'channel' => ['required', Rule::in(['dine_in', 'takeaway', 'delivery'])],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'table_id' => ['nullable', 'integer', 'min:1'],
            'assigned_server_id' => ['nullable', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')),
            ],
            'items.*.variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'items.*.unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $tableId = ($data['table_id'] ?? null) === null ? null : (int) $data['table_id'];
        $serverId = ($data['assigned_server_id'] ?? null) === null ? null : (int) $data['assigned_server_id'];

        if ($tableId !== null && ! $this->tableExists($tenantId, $establishmentId, $tableId)) {
            abort(404);
        }

        if ($serverId !== null && ! $this->serverExists($tenantId, $establishmentId, $serverId)) {
            abort(404);
        }

        try {
            $result = $this->orders->create([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'created_by' => (int) $user->getKey(),
                'currency_code' => (string) $context->requireEstablishment()->effectiveCurrency(),
                'channel' => (string) $data['channel'],
                'customer_name' => $data['customer_name'] ?? null,
                'table_id' => $tableId,
                'assigned_server_id' => $serverId,
                'items' => array_values(array_map(fn (array $item): array => [
                    'product_id' => (int) $item['product_id'],
                    'variant_id' => ($item['variant_id'] ?? null) === null ? null : (int) $item['variant_id'],
                    'unit_id' => ($item['unit_id'] ?? null) === null ? null : (int) $item['unit_id'],
                    'quantity' => (float) $item['quantity'],
                    'notes' => $item['notes'] ?? null,
                ], $data['items'])),
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'order');
        }

        return back()->with('success', sprintf('Commande %s créée.', $result['number']));
    }

    public function send(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        return $this->applyStatus($request, $context, $order, 'sent');
    }

    public function updateStatus(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->applyStatus($request, $context, $order, (string) $data['status'], $data['reason'] ?? null, true);
    }

    public function cancel(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        return $this->applyStatus($request, $context, $order, 'cancelled', (string) $data['reason'], true);
    }

    public function changeServer(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findOrderOrFail($tenantId, $establishmentId, $order);

        $data = $request->validate([
            'server_id' => ['required', 'integer', 'min:1'],
        ]);
        $serverId = (int) $data['server_id'];

        if (! $this->serverExists($tenantId, $establishmentId, $serverId)) {
            abort(404);
        }

        try {
            $this->orders->changeServer(
                $tenantId,
                $establishmentId,
                $order,
                $serverId,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'server_id');
        }

        return back()->with('success', 'Serveur de la commande mis à jour.');
    }

    public function updateNotes(Request $request, TenantContext $context, int $order, int $item): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findOrderOrFail($tenantId, $establishmentId, $order);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->orders->updateItemNotes(
                $tenantId,
                $establishmentId,
                $order,
                $item,
                $data['notes'] ?? null,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'notes');
        }

        return back()->with('success', 'Instructions de la ligne enregistrées.');
    }

    public function split(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findOrderOrFail($tenantId, $establishmentId, $order);

        $data = $request->validate([
            'parts' => ['required', 'array', 'min:1'],
            'parts.*.allocations' => ['required', 'array', 'min:1'],
            'parts.*.allocations.*.order_item_id' => ['required', 'integer', 'min:1'],
            'parts.*.allocations.*.quantity' => ['required', 'numeric', 'min:0.001'],
        ]);

        try {
            $saleIds = $this->orders->split([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'order_id' => $order,
                'created_by' => (int) $request->user()->getKey(),
                'parts' => array_values(array_map(fn (array $part): array => [
                    'allocations' => array_values(array_map(fn (array $allocation): array => [
                        'order_item_id' => (int) $allocation['order_item_id'],
                        'quantity' => (float) $allocation['quantity'],
                    ], $part['allocations'])),
                ], $data['parts'])),
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'parts');
        }

        return back()->with('success', sprintf('%d ventes brouillons créées pour la division.', count($saleIds)));
    }

    private function applyStatus(
        Request $request,
        TenantContext $context,
        int $order,
        string $status,
        ?string $reason = null,
        bool $alreadyValidated = false,
    ): RedirectResponse {
        if (! $alreadyValidated) {
            $request->validate([
                'reason' => ['nullable', 'string', 'max:255'],
            ]);
        }

        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findOrderOrFail($tenantId, $establishmentId, $order);

        try {
            $this->orders->transition(
                $tenantId,
                $establishmentId,
                $order,
                $status,
                (int) $request->user()->getKey(),
                $reason === null || $reason === '' ? [] : ['reason' => $reason],
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'status');
        }

        return back()->with('success', sprintf('Commande mise à jour : %s.', $status));
    }

    private function findOrderOrFail(int $tenantId, int $establishmentId, int $orderId): void
    {
        $exists = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    private function tableExists(int $tenantId, int $establishmentId, int $tableId): bool
    {
        return DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $tableId)
            ->exists();
    }

    private function serverExists(int $tenantId, int $establishmentId, int $serverId): bool
    {
        return DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $serverId)
            ->where('status', 'active')
            ->exists()
            && DB::table('user_establishment_roles')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $serverId)
                ->where('establishment_id', $establishmentId)
                ->exists();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function reservationDetails(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof ProductUnavailableException || $exception instanceof InsufficientStockException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
