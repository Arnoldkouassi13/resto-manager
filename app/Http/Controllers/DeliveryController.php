<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\DeliveryService;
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

final class DeliveryController extends Controller
{
    private const STATUSES = ['to_assign', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'cancelled'];

    private const TRANSITIONS = [
        'to_assign' => ['assigned'],
        'assigned' => ['picked_up'],
        'picked_up' => ['on_the_way'],
        'on_the_way' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public function __construct(private readonly DeliveryService $deliveries) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $currencyCode = (string) $context->requireEstablishment()->effectiveCurrency();

        $rows = DB::table('deliveries')
            ->leftJoin('orders', function ($join): void {
                $join->on('orders.id', '=', 'deliveries.order_id')
                    ->on('orders.tenant_id', '=', 'deliveries.tenant_id');
            })
            ->leftJoin('service_zones', function ($join): void {
                $join->on('service_zones.id', '=', 'deliveries.zone_id')
                    ->on('service_zones.tenant_id', '=', 'deliveries.tenant_id');
            })
            ->leftJoin('employees', function ($join): void {
                $join->on('employees.id', '=', 'deliveries.driver_employee_id')
                    ->on('employees.tenant_id', '=', 'deliveries.tenant_id');
            })
            ->where('deliveries.tenant_id', $tenantId)
            ->where('deliveries.establishment_id', $establishmentId)
            ->orderByRaw("CASE deliveries.status WHEN 'to_assign' THEN 0 WHEN 'assigned' THEN 1 WHEN 'picked_up' THEN 2 WHEN 'on_the_way' THEN 3 WHEN 'delivered' THEN 4 ELSE 5 END")
            ->orderByDesc('deliveries.id')
            ->limit(120)
            ->get([
                'deliveries.id',
                'deliveries.number',
                'deliveries.status',
                'deliveries.customer_name',
                'deliveries.customer_phone',
                'deliveries.address',
                'deliveries.notes',
                'deliveries.total_minor',
                'deliveries.amount_to_remit_minor',
                'deliveries.currency_code',
                'deliveries.expected_at',
                'deliveries.assigned_at',
                'deliveries.picked_up_at',
                'deliveries.on_the_way_at',
                'deliveries.delivered_at',
                'deliveries.cancelled_at',
                'deliveries.created_at',
                'orders.number as order_number',
                'orders.status as order_status',
                'service_zones.name as zone_name',
                'employees.name as driver_name',
            ]);

        $deliveryIds = $rows->pluck('id')->map('intval')->all();

        $history = DB::table('delivery_status_history')
            ->where('tenant_id', $tenantId)
            ->whereIn('delivery_id', $deliveryIds)
            ->orderBy('id')
            ->get(['id', 'delivery_id', 'from_status', 'to_status', 'changed_at', 'metadata'])
            ->groupBy('delivery_id');

        $deliveries = $rows->map(function ($row) use ($history): array {
            $events = $history->get((int) $row->id, collect())->map(fn ($event) => [
                'id' => (int) $event->id,
                'fromStatus' => $event->from_status,
                'toStatus' => (string) $event->to_status,
                'changedAt' => $event->changed_at,
                'metadata' => $this->decodeMetadata($event->metadata),
            ])->all();

            return [
                'id' => (int) $row->id,
                'number' => (string) $row->number,
                'status' => (string) $row->status,
                'orderNumber' => (string) $row->order_number,
                'orderStatus' => (string) $row->order_status,
                'customerName' => $row->customer_name,
                'customerPhone' => $row->customer_phone,
                'address' => (string) $row->address,
                'notes' => $row->notes,
                'totalMinor' => (int) $row->total_minor,
                'amountToRemitMinor' => (int) $row->amount_to_remit_minor,
                'currencyCode' => (string) $row->currency_code,
                'zoneName' => $row->zone_name,
                'driverName' => $row->driver_name,
                'expectedAt' => $row->expected_at,
                'assignedAt' => $row->assigned_at,
                'pickedUpAt' => $row->picked_up_at,
                'onTheWayAt' => $row->on_the_way_at,
                'deliveredAt' => $row->delivered_at,
                'cancelledAt' => $row->cancelled_at,
                'createdAt' => $row->created_at,
                'history' => $events,
            ];
        })->all();

        $availableOrders = DB::table('orders')
            ->leftJoin('deliveries', function ($join): void {
                $join->on('deliveries.order_id', '=', 'orders.id')
                    ->on('deliveries.tenant_id', '=', 'orders.tenant_id');
            })
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->where('orders.channel', 'delivery')
            ->whereNotIn('orders.status', ['served', 'cancelled'])
            ->whereNull('deliveries.id')
            ->orderByDesc('orders.id')
            ->limit(80)
            ->get(['orders.id', 'orders.number', 'orders.customer_name', 'orders.total_minor'])
            ->map(fn ($order) => [
                'id' => (int) $order->id,
                'number' => (string) $order->number,
                'customerName' => $order->customer_name,
                'totalMinor' => (int) $order->total_minor,
            ])
            ->all();

        $zones = DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($zone) => ['id' => (int) $zone->id, 'name' => (string) $zone->name])
            ->all();

        $drivers = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'position'])
            ->map(fn ($driver) => [
                'id' => (int) $driver->id,
                'name' => (string) $driver->name,
                'position' => $driver->position,
            ])
            ->all();

        return Inertia::render('Deliveries/Index', [
            'deliveries' => $deliveries,
            'availableOrders' => $availableOrders,
            'zones' => $zones,
            'drivers' => $drivers,
            'currencyCode' => $currencyCode,
            'statuses' => self::STATUSES,
            'transitions' => self::TRANSITIONS,
            'can' => [
                'view' => $request->user()->hasPermission('orders.view', $context->establishment()),
                'manage' => $request->user()->hasPermission('orders.manage', $context->establishment()),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'order_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('orders', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('channel', 'delivery')
                    ->whereNotIn('status', ['served', 'cancelled'])),
            ],
            'zone_id' => [
                'nullable',
                'integer',
                Rule::exists('service_zones', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('is_active', true)),
            ],
            'driver_employee_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('status', 'active')),
            ],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'expected_at' => ['nullable', 'date'],
        ]);

        try {
            $result = $this->deliveries->create([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'created_by' => (int) $request->user()->getKey(),
                'order_id' => (int) $data['order_id'],
                'zone_id' => ($data['zone_id'] ?? null) === null ? null : (int) $data['zone_id'],
                'driver_employee_id' => ($data['driver_employee_id'] ?? null) === null ? null : (int) $data['driver_employee_id'],
                'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null,
                'address' => (string) $data['address'],
                'notes' => $data['notes'] ?? null,
                'expected_at' => $data['expected_at'] ?? null,
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'order_id');
        }

        return back()->with('success', sprintf('Livraison %s créée.', $result['number']));
    }

    public function assign(Request $request, TenantContext $context, int $delivery): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findDeliveryOrFail($tenantId, $establishmentId, $delivery);

        $data = $request->validate([
            'employee_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('status', 'active')),
            ],
        ]);

        try {
            $this->deliveries->assignDriver(
                $tenantId,
                $establishmentId,
                $delivery,
                (int) $data['employee_id'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'employee_id');
        }

        return back()->with('success', 'Livreur affecté à la livraison.');
    }

    public function updateStatus(Request $request, TenantContext $context, int $delivery): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findDeliveryOrFail($tenantId, $establishmentId, $delivery);

        $data = $request->validate([
            'status' => ['required', Rule::in(['picked_up', 'on_the_way', 'delivered'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $reason = $data['reason'] ?? null;

        try {
            $this->deliveries->transition(
                $tenantId,
                $establishmentId,
                $delivery,
                (string) $data['status'],
                (int) $request->user()->getKey(),
                $reason === null || $reason === '' ? [] : ['reason' => $reason],
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'status');
        }

        return back()->with('success', sprintf('Livraison mise à jour : %s.', $data['status']));
    }

    public function cancel(Request $request, TenantContext $context, int $delivery): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findDeliveryOrFail($tenantId, $establishmentId, $delivery);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->deliveries->cancel(
                $tenantId,
                $establishmentId,
                $delivery,
                (int) $request->user()->getKey(),
                (string) $data['reason'],
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'reason');
        }

        return back()->with('success', 'Livraison annulée.');
    }

    private function findDeliveryOrFail(int $tenantId, int $establishmentId, int $deliveryId): void
    {
        $exists = DB::table('deliveries')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $deliveryId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
