<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Files cuisine et bar : routage par produit, statuts et temps écoulé.
 *
 * `station_tickets` est la source de vérité des écrans de préparation. La
 * commande reste pilotée par OrderService : un bon prêt n'impose pas une vente,
 * il rend seulement la commande visible comme prête pour le serveur.
 */
final class StationTicketService
{
    private const STATUSES = ['new', 'pending', 'preparing', 'ready', 'handed', 'cancelled'];

    /**
     * @var array<string, array<int, string>>
     */
    private const TRANSITIONS = [
        'new' => ['pending', 'preparing', 'cancelled'],
        'pending' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['handed', 'cancelled'],
        'handed' => [],
        'cancelled' => [],
    ];

    /**
     * @var array<string, string>
     */
    private const TICKET_STATUS_BY_ORDER_STATUS = [
        'sent' => 'new',
        'preparing' => 'preparing',
        'ready' => 'ready',
        'awaiting_payment' => 'ready',
        'served' => 'ready',
        'cancelled' => 'cancelled',
    ];

    /**
     * @var array<string, string>
     */
    private const ITEM_STATUS_BY_TICKET_STATUS = [
        'new' => 'pending',
        'pending' => 'pending',
        'preparing' => 'preparing',
        'ready' => 'ready',
        'handed' => 'served',
        'cancelled' => 'cancelled',
    ];

    /**
     * @var array<string, string>
     */
    private const LEGACY_STATUS_BY_TICKET_STATUS = [
        'new' => 'pending',
        'pending' => 'pending',
        'preparing' => 'preparing',
        'ready' => 'ready',
        'handed' => 'ready',
        'cancelled' => 'cancelled',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentService $documents,
    ) {}

    /**
     * Crée ou met à jour les bons de préparation d'une commande.
     */
    public function syncForOrder(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        string $orderStatus,
        ?int $userId = null,
    ): void {
        $target = self::TICKET_STATUS_BY_ORDER_STATUS[$orderStatus] ?? null;

        if ($target === null) {
            return;
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $target, $userId): void {
            $order = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new RuntimeException('Commande introuvable dans cet établissement.');
            }

            if ($target === 'new') {
                $this->createTickets($tenantId, $establishmentId, $orderId, (string) $order->number, $userId);

                return;
            }

            $query = DB::table('station_tickets')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $orderId);

            if ($target !== 'cancelled') {
                $query->whereNotIn('status', ['handed', 'cancelled']);
            } else {
                $query->where('status', '!=', 'cancelled');
            }

            $tickets = $query->orderBy('id')->get();
            $now = now();
            $changes = [];

            foreach ($tickets as $ticket) {
                $from = (string) $ticket->status;
                $values = [
                    'status' => $target,
                    'updated_at' => $now,
                ];

                if ($target === 'preparing' && $ticket->started_at === null) {
                    $values['started_at'] = $now;
                }

                if ($target === 'ready' && $ticket->ready_at === null) {
                    $values['ready_at'] = $now;
                }

                DB::table('station_tickets')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $ticket->id)
                    ->update($values);

                $changes[] = [
                    'ticket_id' => (int) $ticket->id,
                    'number' => (string) $ticket->number,
                    'from' => $from,
                    'to' => $target,
                ];
            }

            if ($changes === []) {
                return;
            }

            $ticketIds = array_column($changes, 'ticket_id');
            $this->updateItemStatuses($tenantId, $ticketIds, self::ITEM_STATUS_BY_TICKET_STATUS[$target]);

            $this->audit->log(
                'station_ticket.status_synced',
                null,
                [],
                ['status' => $target, 'tickets' => $changes],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'order_number' => (string) $order->number,
                    'status' => $target,
                ],
                sprintf('Bons de préparation de la commande %s mis à jour : %s.', $order->number, $target),
            );
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function board(int $tenantId, int $establishmentId, string $kind): array
    {
        if (! in_array($kind, ['kitchen', 'bar'], true)) {
            throw new InvalidArgumentException('Poste de préparation invalide.');
        }

        $rows = DB::table('station_tickets')
            ->join('preparation_stations', function ($join): void {
                $join->on('preparation_stations.id', '=', 'station_tickets.station_id')
                    ->on('preparation_stations.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'station_tickets.order_id')
                    ->on('orders.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->leftJoin('dining_tables', function ($join): void {
                $join->on('dining_tables.current_order_id', '=', 'orders.id')
                    ->on('dining_tables.tenant_id', '=', 'orders.tenant_id')
                    ->on('dining_tables.establishment_id', '=', 'orders.establishment_id');
            })
            ->leftJoin('users as servers', 'servers.id', '=', 'orders.assigned_server_id')
            ->where('station_tickets.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->where('preparation_stations.establishment_id', $establishmentId)
            ->where('preparation_stations.kind', $kind)
            ->where('preparation_stations.is_active', true)
            ->where('station_tickets.status', '!=', 'cancelled')
            ->orderByRaw("CASE station_tickets.status WHEN 'preparing' THEN 0 WHEN 'new' THEN 1 WHEN 'pending' THEN 2 WHEN 'ready' THEN 3 ELSE 4 END")
            ->orderBy('station_tickets.created_at')
            ->limit(60)
            ->get([
                'station_tickets.id',
                'station_tickets.number',
                'station_tickets.status',
                'station_tickets.received_at',
                'station_tickets.started_at',
                'station_tickets.ready_at',
                'station_tickets.handed_at',
                'station_tickets.created_at',
                'preparation_stations.name as station_name',
                'orders.id as order_id',
                'orders.number as order_number',
                'orders.status as order_status',
                'dining_tables.code as table_code',
                'servers.name as server_name',
            ]);

        $ticketIds = $rows->pluck('id')->map('intval')->all();
        $items = $this->ticketItems($tenantId, $ticketIds);

        return $rows->map(function ($ticket) use ($items): array {
            $ticketId = (int) $ticket->id;

            return [
                'id' => $ticketId,
                'number' => (string) $ticket->number,
                'status' => (string) $ticket->status,
                'stationName' => (string) $ticket->station_name,
                'orderId' => (int) $ticket->order_id,
                'orderNumber' => (string) $ticket->order_number,
                'orderStatus' => (string) $ticket->order_status,
                'tableCode' => $ticket->table_code,
                'serverName' => $ticket->server_name,
                'elapsedSeconds' => $this->elapsedSeconds($ticket),
                'receivedAt' => $ticket->received_at,
                'startedAt' => $ticket->started_at,
                'readyAt' => $ticket->ready_at,
                'handedAt' => $ticket->handed_at,
                'items' => $items->get($ticketId, []),
            ];
        })->all();
    }

    /**
     * Bons d'un lot de commandes, pour synchroniser les écrans serveur/gérant.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function byOrderIds(int $tenantId, int $establishmentId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('station_tickets')
            ->join('preparation_stations', function ($join): void {
                $join->on('preparation_stations.id', '=', 'station_tickets.station_id')
                    ->on('preparation_stations.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'station_tickets.order_id')
                    ->on('orders.tenant_id', '=', 'station_tickets.tenant_id');
            })
            ->where('station_tickets.tenant_id', $tenantId)
            ->where('orders.establishment_id', $establishmentId)
            ->where('preparation_stations.establishment_id', $establishmentId)
            ->whereIn('station_tickets.order_id', $orderIds)
            ->orderBy('station_tickets.id')
            ->get([
                'station_tickets.id',
                'station_tickets.order_id',
                'station_tickets.number',
                'station_tickets.status',
                'preparation_stations.name as station_name',
                'preparation_stations.kind as station_kind',
            ]);

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->order_id][] = [
                'id' => (int) $row->id,
                'number' => (string) $row->number,
                'status' => (string) $row->status,
                'stationName' => (string) $row->station_name,
                'stationKind' => (string) $row->station_kind,
            ];
        }

        return $grouped;
    }

    /**
     * Fait avancer un bon depuis un écran cuisine ou bar.
     */
    public function transition(
        int $tenantId,
        int $establishmentId,
        int $ticketId,
        string $toStatus,
        string $expectedKind,
        ?int $userId = null,
    ): void {
        if (! in_array($toStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut de bon invalide.');
        }

        if (! in_array($expectedKind, ['kitchen', 'bar'], true)) {
            throw new InvalidArgumentException('Poste de préparation invalide.');
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $ticketId, $toStatus, $expectedKind, $userId): void {
            $ticket = DB::table('station_tickets')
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
                ->where('preparation_stations.kind', $expectedKind)
                ->where('orders.establishment_id', $establishmentId)
                ->lockForUpdate()
                ->first([
                    'station_tickets.id',
                    'station_tickets.number',
                    'station_tickets.status',
                    'station_tickets.received_at',
                    'station_tickets.started_at',
                    'station_tickets.ready_at',
                    'station_tickets.handed_at',
                    'station_tickets.assigned_to',
                    'station_tickets.order_id',
                    'orders.number as order_number',
                    'orders.status as order_status',
                    'preparation_stations.kind as station_kind',
                    'preparation_stations.name as station_name',
                ]);

            if ($ticket === null) {
                throw new RuntimeException('Bon de préparation introuvable dans ce poste.');
            }

            if ((string) $ticket->order_status === 'cancelled') {
                throw new RuntimeException('La commande a été annulée.');
            }

            $from = (string) $ticket->status;

            if ($from === $toStatus) {
                return;
            }

            if (! in_array($toStatus, self::TRANSITIONS[$from] ?? [], true)) {
                throw new RuntimeException(sprintf(
                    'Transition de bon impossible : %s → %s.',
                    $from,
                    $toStatus,
                ));
            }

            $now = now();
            $values = [
                'status' => $toStatus,
                'updated_at' => $now,
            ];

            if ($toStatus === 'preparing' && $ticket->started_at === null) {
                $values['started_at'] = $now;
            }

            if ($toStatus === 'ready' && $ticket->ready_at === null) {
                $values['ready_at'] = $now;
            }

            if ($toStatus === 'handed' && $ticket->handed_at === null) {
                $values['handed_at'] = $now;
            }

            if ($userId !== null) {
                $values['assigned_to'] = $userId;
            }

            DB::table('station_tickets')
                ->where('tenant_id', $tenantId)
                ->where('id', $ticketId)
                ->update($values);

            $this->updateItemStatuses($tenantId, [$ticketId], self::ITEM_STATUS_BY_TICKET_STATUS[$toStatus]);

            if ((string) $ticket->station_kind === 'kitchen') {
                $this->mirrorKitchenTicket($tenantId, (int) $ticket->order_id, $toStatus, $now);
            }

            $updatedTicket = (object) array_merge((array) $ticket, $values);

            $this->audit->log(
                'station_ticket.status_changed',
                null,
                ['status' => $from],
                ['status' => $toStatus],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'ticket_id' => $ticketId,
                    'ticket_number' => (string) $ticket->number,
                    'order_id' => (int) $ticket->order_id,
                    'order_number' => (string) $ticket->order_number,
                    'station_name' => (string) $ticket->station_name,
                    'elapsed_seconds' => $this->elapsedSeconds($updatedTicket),
                ],
                sprintf('Bon %s : %s → %s.', $ticket->number, $from, $toStatus),
            );
        });
    }

    /**
     * @param  array<int, int>  $ticketIds
     */
    private function updateItemStatuses(int $tenantId, array $ticketIds, string $status): void
    {
        if ($ticketIds === []) {
            return;
        }

        DB::table('station_ticket_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('station_ticket_id', $ticketIds)
            ->update(['status' => $status, 'updated_at' => now()]);
    }

    /**
     * Miroir de compatibilité pour les écrans et indicateurs encore branchés
     * sur `kitchen_tickets`. Les bons du bar ne remplacent pas ce miroir.
     */
    private function mirrorKitchenTicket(int $tenantId, int $orderId, string $ticketStatus, Carbon|string $now): void
    {
        $legacyStatus = self::LEGACY_STATUS_BY_TICKET_STATUS[$ticketStatus] ?? null;

        if ($legacyStatus === null) {
            return;
        }

        $query = DB::table('kitchen_tickets')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId);

        if ($legacyStatus !== 'cancelled') {
            $query->where('status', '!=', 'cancelled');
        }

        $query->update(['status' => $legacyStatus, 'updated_at' => $now]);
    }

    /**
     * @param  array<int, int>  $ticketIds
     * @return Collection<int, array<string, mixed>>
     */
    private function ticketItems(int $tenantId, array $ticketIds): Collection
    {
        if ($ticketIds === []) {
            return collect();
        }

        $rows = DB::table('station_ticket_items')
            ->join('order_items', function ($join): void {
                $join->on('order_items.id', '=', 'station_ticket_items.order_item_id')
                    ->on('order_items.tenant_id', '=', 'station_ticket_items.tenant_id');
            })
            ->where('station_ticket_items.tenant_id', $tenantId)
            ->whereIn('station_ticket_items.station_ticket_id', $ticketIds)
            ->orderBy('station_ticket_items.id')
            ->get([
                'station_ticket_items.station_ticket_id',
                'order_items.product_name',
                'station_ticket_items.quantity',
                'station_ticket_items.status',
                'station_ticket_items.notes',
            ]);

        $grouped = [];

        foreach ($rows as $item) {
            $grouped[(int) $item->station_ticket_id][] = [
                'productName' => (string) $item->product_name,
                'quantity' => (float) $item->quantity,
                'status' => (string) $item->status,
                'notes' => $item->notes,
            ];
        }

        return collect($grouped);
    }

    /**
     * @param  object{received_at?: mixed, created_at?: mixed, ready_at?: mixed, handed_at?: mixed}  $ticket
     */
    private function elapsedSeconds(object $ticket): int
    {
        $rawStart = $ticket->received_at ?? ($ticket->created_at ?? null);

        if ($rawStart === null) {
            return 0;
        }

        $start = Carbon::parse($rawStart);
        $rawEnd = $ticket->handed_at ?? $ticket->ready_at ?? null;
        $end = $rawEnd === null ? now() : Carbon::parse($rawEnd);

        return (int) abs($end->diffInSeconds($start));
    }

    /**
     * @return array<int, array{id: int, product_id: int, quantity: float, notes: string|null}>
     */
    private function orderItems(int $tenantId, int $orderId): array
    {
        return DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->get(['id', 'product_id', 'quantity', 'notes'])
            ->map(fn ($item): array => [
                'id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'quantity' => (float) $item->quantity,
                'notes' => $item->notes,
            ])
            ->all();
    }

    /**
     * @return array<int, array{id: int, kind: string, name: string}>
     */
    private function stationsForProduct(int $tenantId, int $establishmentId, int $productId): array
    {
        $stations = DB::table('product_stations')
            ->join('preparation_stations', function ($join): void {
                $join->on('preparation_stations.id', '=', 'product_stations.station_id')
                    ->on('preparation_stations.tenant_id', '=', 'product_stations.tenant_id');
            })
            ->where('product_stations.tenant_id', $tenantId)
            ->where('product_stations.product_id', $productId)
            ->where('preparation_stations.establishment_id', $establishmentId)
            ->where('preparation_stations.is_active', true)
            ->orderByDesc('product_stations.is_primary')
            ->orderBy('preparation_stations.id')
            ->get([
                'preparation_stations.id',
                'preparation_stations.kind',
                'preparation_stations.name',
            ]);

        if ($stations->isNotEmpty()) {
            return $stations->map(fn ($station): array => [
                'id' => (int) $station->id,
                'kind' => (string) $station->kind,
                'name' => (string) $station->name,
            ])->all();
        }

        $fallback = DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('kind', 'kitchen')
            ->where('is_active', true)
            ->orderBy('id')
            ->first(['id', 'kind', 'name']);

        if ($fallback === null) {
            return [];
        }

        return [[
            'id' => (int) $fallback->id,
            'kind' => (string) $fallback->kind,
            'name' => (string) $fallback->name,
        ]];
    }

    private function createTickets(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        string $orderNumber,
        ?int $userId,
    ): void {
        $now = now();
        $routed = [];

        foreach ($this->orderItems($tenantId, $orderId) as $item) {
            foreach ($this->stationsForProduct($tenantId, $establishmentId, $item['product_id']) as $station) {
                $routed[$station['id']]['station'] = $station;
                $routed[$station['id']]['items'][] = $item;
            }
        }

        foreach ($routed as $route) {
            $station = $route['station'];
            $stationId = (int) $station['id'];

            $exists = DB::table('station_tickets')
                ->where('tenant_id', $tenantId)
                ->where('station_id', $stationId)
                ->where('order_id', $orderId)
                ->exists();

            if ($exists) {
                continue;
            }

            $number = $this->nextNumber($tenantId, $establishmentId);

            $ticketId = (int) DB::table('station_tickets')->insertGetId([
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'station_id' => $stationId,
                'number' => $number,
                'status' => 'new',
                'assigned_to' => $userId,
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($route['items'] as $item) {
                DB::table('station_ticket_items')->insert([
                    'tenant_id' => $tenantId,
                    'station_ticket_id' => $ticketId,
                    'order_item_id' => $item['id'],
                    'quantity' => $item['quantity'],
                    'status' => 'pending',
                    'notes' => $item['notes'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->log(
                'station_ticket.created',
                null,
                [],
                [
                    'ticket_id' => $ticketId,
                    'number' => $number,
                    'station' => $station['name'],
                    'kind' => $station['kind'],
                    'lines' => count($route['items']),
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'order_number' => $orderNumber,
                    'station_id' => $stationId,
                    'station_kind' => $station['kind'],
                ],
                sprintf('Bon %s routé vers %s.', $number, $station['name']),
            );
        }
    }

    private function nextNumber(int $tenantId, int $establishmentId): string
    {
        return $this->documents->nextNumber($tenantId, $establishmentId, 'station_ticket', 'BON');
    }
}
