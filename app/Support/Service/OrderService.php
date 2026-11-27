<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Exceptions\ProductUnavailableException;
use App\Support\Audit\AuditLogger;
use App\Support\Catalog\AvailabilityService;
use App\Support\Catalog\PriceService;
use App\Support\Stocks\StockMovementService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Commandes de salle : création, transitions, réservations, serveur et division.
 *
 * Toutes les opérations sont transactionnelles et filtrées par tenant et
 * établissement. Les prix et les références de recette sont figés à la prise
 * de commande ; la réservation n'intervient qu'à l'envoi en cuisine, et sa
 * libération à l'annulation.
 */
final class OrderService
{
    private const STATUSES = [
        'pending', 'sent', 'preparing', 'ready', 'awaiting_payment', 'served', 'cancelled',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const TRANSITIONS = [
        'pending' => ['sent', 'cancelled'],
        'sent' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['awaiting_payment', 'served', 'cancelled'],
        'awaiting_payment' => ['served', 'cancelled'],
        'served' => [],
        'cancelled' => [],
    ];

    /**
     * @var array<string, string>
     */
    private const ITEM_STATUS_BY_ORDER_STATUS = [
        'sent' => 'sent',
        'preparing' => 'preparing',
        'ready' => 'ready',
        'awaiting_payment' => 'ready',
        'served' => 'served',
        'cancelled' => 'cancelled',
    ];

    /**
     * @var array<string, string>
     */
    private const TABLE_STATUS_BY_ORDER_STATUS = [
        'sent' => 'preparing',
        'preparing' => 'preparing',
        'ready' => 'preparing',
        'awaiting_payment' => 'awaiting_payment',
        'served' => 'dirty',
        'cancelled' => 'free',
    ];

    public function __construct(
        private readonly PriceService $prices,
        private readonly AvailabilityService $availability,
        private readonly StockMovementService $stocks,
        private readonly TableService $tables,
        private readonly AuditLogger $audit,
        private readonly StationTicketService $stationTickets,
        private readonly AlertService $alerts,
    ) {}

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     created_by: int,
     *     currency_code: string,
     *     channel?: string,
     *     customer_name?: string|null,
     *     table_id?: int|null,
     *     assigned_server_id?: int|null,
     *     items: array<int, array{product_id: int, variant_id?: int|null, unit_id?: int|null, quantity: float|int|string, notes?: string|null}>
     * }  $payload
     * @return array{order_id: int, number: string, item_ids: array<int, int>, status: string}
     */
    public function create(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $createdBy = (int) $payload['created_by'];
        $currencyCode = strtoupper((string) $payload['currency_code']);
        $channel = (string) ($payload['channel'] ?? 'dine_in');
        $items = $payload['items'] ?? [];

        if (! in_array($channel, ['dine_in', 'takeaway', 'delivery'], true)) {
            throw new InvalidArgumentException('Canal de commande invalide.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Une commande doit contenir au moins une ligne.');
        }

        $this->assertEstablishment($tenantId, $establishmentId);

        $tableId = ($payload['table_id'] ?? null) === null ? null : (int) $payload['table_id'];
        $serverId = ($payload['assigned_server_id'] ?? null) === null ? null : (int) $payload['assigned_server_id'];

        if ($tableId !== null) {
            $this->tables->find($tenantId, $establishmentId, $tableId);
        }

        if ($serverId !== null) {
            $this->assertAssignableServer($tenantId, $establishmentId, $serverId);
        }

        return DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $createdBy,
            $currencyCode,
            $channel,
            $payload,
            $items,
            $tableId,
            $serverId,
        ): array {
            $number = $this->nextNumber($tenantId, $establishmentId, 'order', 'CMD');
            $totalMinor = 0;
            $preparedItems = [];

            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $variantId = ($item['variant_id'] ?? null) === null ? null : (int) $item['variant_id'];
                $quantity = round((float) $item['quantity'], 3);

                if ($quantity <= 0) {
                    throw new InvalidArgumentException('La quantité d’une ligne doit être strictement positive.');
                }

                if ($variantId !== null) {
                    $variantExists = DB::table('product_variants')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $variantId)
                        ->where('product_id', $productId)
                        ->exists();

                    if (! $variantExists) {
                        throw new InvalidArgumentException('La variante ne correspond pas au produit commandé.');
                    }
                }

                $product = DB::table('products')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $productId)
                    ->whereNull('deleted_at')
                    ->first();

                if ($product === null) {
                    throw new InvalidArgumentException('Produit introuvable.');
                }

                $availability = $this->availability->resolve(
                    $tenantId,
                    $establishmentId,
                    $productId,
                    $variantId,
                    $quantity,
                );

                if (! $availability['is_available']) {
                    throw new ProductUnavailableException((string) $availability['reason'], [
                        'tenant_id' => $tenantId,
                        'establishment_id' => $establishmentId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                    ]);
                }

                $price = $this->prices->resolve(
                    $tenantId,
                    $productId,
                    $variantId,
                    $establishmentId,
                    $currencyCode,
                );

                if ($price === null) {
                    throw new InvalidArgumentException(sprintf('Aucun prix actif pour « %s » en %s.', $product->name, $currencyCode));
                }

                $unitId = ($item['unit_id'] ?? null) === null
                    ? (int) $product->base_unit_id
                    : (int) $item['unit_id'];
                $unitExists = DB::table('units')->where('id', $unitId)->where('is_active', true)->exists();

                if (! $unitExists) {
                    throw new InvalidArgumentException('Unité de commande invalide.');
                }

                $recipeVersionId = $availability['recipe_version_id'] === null
                    ? null
                    : (int) $availability['recipe_version_id'];
                $recipeSnapshotId = $recipeVersionId === null
                    ? null
                    : $this->latestSnapshotId($tenantId, $recipeVersionId);
                $unitPriceMinor = (int) $price['price_minor'];
                $lineTotalMinor = $this->lineTotal($unitPriceMinor, $quantity);
                $totalMinor += $lineTotalMinor;

                $preparedItems[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'recipe_version_id' => $recipeVersionId,
                    'recipe_snapshot_id' => $recipeSnapshotId,
                    'product_name' => (string) $product->name,
                    'quantity' => $quantity,
                    'unit_price_minor' => $unitPriceMinor,
                    'total_minor' => $lineTotalMinor,
                    'notes' => ($item['notes'] ?? null) === null || (string) $item['notes'] === ''
                        ? null
                        : mb_substr((string) $item['notes'], 0, 1000),
                ];
            }

            $orderId = (int) DB::table('orders')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'number' => $number,
                'channel' => $channel,
                'status' => 'pending',
                'customer_name' => ($payload['customer_name'] ?? null) === null
                    ? null
                    : mb_substr((string) $payload['customer_name'], 0, 120),
                'total_minor' => $totalMinor,
                'currency_code' => $currencyCode,
                'created_by' => $createdBy,
                'assigned_server_id' => $serverId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $itemIds = [];

            foreach ($preparedItems as $preparedItem) {
                $itemIds[] = (int) DB::table('order_items')->insertGetId($preparedItem + [
                    'order_id' => $orderId,
                    'tenant_id' => $tenantId,
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->recordHistory($tenantId, $orderId, null, 'pending', $createdBy, [
                'channel' => $channel,
                'table_id' => $tableId,
                'assigned_server_id' => $serverId,
            ]);

            if ($tableId !== null) {
                $this->tables->assignOrder($tenantId, $establishmentId, $tableId, $orderId, $createdBy, 'Commande créée sur table.');
            }

            $this->audit->log(
                'order.created',
                null,
                [],
                [
                    'order_id' => $orderId,
                    'number' => $number,
                    'status' => 'pending',
                    'total_minor' => $totalMinor,
                    'table_id' => $tableId,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'created_by' => $createdBy,
                ],
                sprintf('Commande %s créée.', $number),
            );

            return [
                'order_id' => $orderId,
                'number' => $number,
                'item_ids' => $itemIds,
                'status' => 'pending',
            ];
        });
    }

    /**
     * Envoie une commande en cuisine et réserve les ingrédients nécessaires.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function send(int $tenantId, int $establishmentId, int $orderId, ?int $userId = null, array $metadata = []): void
    {
        $this->transition($tenantId, $establishmentId, $orderId, 'sent', $userId, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function transition(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        string $toStatus,
        ?int $userId = null,
        array $metadata = [],
    ): void {
        if (! in_array($toStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut de commande invalide.');
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $toStatus, $userId, $metadata): void {
            $order = $this->findForUpdate($tenantId, $establishmentId, $orderId);
            $fromStatus = (string) $order->status;

            if ($fromStatus === $toStatus) {
                return;
            }

            if (! in_array($toStatus, self::TRANSITIONS[$fromStatus] ?? [], true)) {
                throw new RuntimeException(sprintf(
                    'Transition de commande impossible : %s → %s.',
                    $fromStatus,
                    $toStatus,
                ));
            }

            if ($toStatus === 'sent') {
                $this->reserveStock($tenantId, $establishmentId, $order, $userId);
            }

            if ($toStatus === 'cancelled') {
                $this->releaseStock($tenantId, $establishmentId, $order, $userId);
            }

            DB::table('orders')->where('tenant_id', $tenantId)->where('id', $orderId)->update([
                'status' => $toStatus,
                'served_at' => $toStatus === 'served' ? now() : null,
                'updated_at' => now(),
            ]);

            $itemStatus = self::ITEM_STATUS_BY_ORDER_STATUS[$toStatus];

            DB::table('order_items')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $orderId)
                ->where('status', '!=', 'cancelled')
                ->update(['status' => $itemStatus, 'updated_at' => now()]);

            $this->syncKitchenTicket($tenantId, $orderId, $toStatus, $userId);
            $this->stationTickets->syncForOrder($tenantId, $establishmentId, $orderId, $toStatus, $userId);
            $this->tables->syncOrderStatus($tenantId, $establishmentId, $orderId, $toStatus, $userId);
            $this->recordHistory($tenantId, $orderId, $fromStatus, $toStatus, $userId, $metadata);

            $this->audit->log(
                'order.status_changed',
                null,
                ['status' => $fromStatus],
                ['status' => $toStatus],
                $metadata + [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'order_number' => $order->number,
                ],
                sprintf('Commande %s : %s → %s.', $order->number, $fromStatus, $toStatus),
            );

            if ($toStatus === 'ready') {
                $this->alerts->orderReady($tenantId, $establishmentId, $orderId, (string) $order->number);
            }
        });
    }

    public function cancel(int $tenantId, int $establishmentId, int $orderId, ?int $userId = null, string $reason = 'Annulation'): void
    {
        $this->transition($tenantId, $establishmentId, $orderId, 'cancelled', $userId, ['reason' => $reason]);
    }

    public function changeServer(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        int $serverId,
        ?int $userId = null,
    ): void {
        $this->assertAssignableServer($tenantId, $establishmentId, $serverId);

        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $serverId, $userId): void {
            $order = $this->findForUpdate($tenantId, $establishmentId, $orderId);

            if (in_array((string) $order->status, ['served', 'cancelled'], true)) {
                throw new RuntimeException('Le serveur d’une commande terminée ne peut plus être modifié.');
            }

            $previousServerId = $order->assigned_server_id === null ? null : (int) $order->assigned_server_id;

            DB::table('orders')->where('tenant_id', $tenantId)->where('id', $orderId)->update([
                'assigned_server_id' => $serverId,
                'updated_at' => now(),
            ]);

            $this->recordHistory($tenantId, $orderId, (string) $order->status, (string) $order->status, $userId, [
                'assigned_server_id' => $serverId,
                'previous_server_id' => $previousServerId,
            ]);

            $this->audit->log(
                'order.server_changed',
                null,
                ['assigned_server_id' => $previousServerId],
                ['assigned_server_id' => $serverId],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'order_number' => $order->number,
                ],
                sprintf('Serveur de la commande %s modifié.', $order->number),
            );
        });
    }

    public function updateItemNotes(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        int $orderItemId,
        ?string $notes,
        ?int $userId = null,
    ): void {
        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $orderItemId, $notes): void {
            $order = $this->findForUpdate($tenantId, $establishmentId, $orderId);

            if (in_array((string) $order->status, ['sent', 'preparing', 'ready', 'awaiting_payment', 'served', 'cancelled'], true)) {
                throw new RuntimeException('Les instructions ne peuvent plus être modifiées après l’envoi.');
            }

            $item = DB::table('order_items')
                ->where('tenant_id', $tenantId)
                ->where('id', $orderItemId)
                ->where('order_id', $orderId)
                ->first();

            if ($item === null) {
                throw new InvalidArgumentException('Ligne de commande introuvable.');
            }

            $cleanNotes = $notes === null || trim($notes) === '' ? null : mb_substr(trim($notes), 0, 1000);

            DB::table('order_items')->where('tenant_id', $tenantId)->where('id', $orderItemId)->update([
                'notes' => $cleanNotes,
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'order.item_notes_updated',
                null,
                ['notes' => $item->notes],
                ['notes' => $cleanNotes],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'order_item_id' => $orderItemId,
                ],
                'Instructions d’une ligne de commande modifiées.',
            );
        });
    }

    /**
     * Divise l'addition en une vente par part ; chaque ligne garde son origine.
     *
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     created_by: int,
     *     parts: array<int, array{allocations: array<int, array{order_item_id: int, quantity: float|int|string}>}>
     * }  $payload
     * @return array<int, int>
     */
    public function split(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $createdBy = (int) $payload['created_by'];
        $parts = $payload['parts'] ?? [];

        if ($parts === []) {
            throw new InvalidArgumentException('La division doit contenir au moins une part.');
        }

        $orderId = (int) $payload['order_id'];

        return DB::transaction(function () use ($tenantId, $establishmentId, $createdBy, $parts, $orderId): array {
            $order = $this->findForUpdate($tenantId, $establishmentId, $orderId);

            if (in_array((string) $order->status, ['cancelled', 'served'], true)) {
                throw new RuntimeException('Une commande terminée ne peut plus être divisée.');
            }

            $items = DB::table('order_items')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $order->id)
                ->get()
                ->keyBy(fn ($item) => (int) $item->id);

            $requested = [];
            $normalizedParts = [];

            foreach ($parts as $partIndex => $part) {
                $allocations = $part['allocations'] ?? [];

                if ($allocations === []) {
                    throw new InvalidArgumentException(sprintf('La part %d ne contient aucune ligne.', $partIndex + 1));
                }

                $normalizedAllocations = [];

                foreach ($allocations as $allocation) {
                    $orderItemId = (int) $allocation['order_item_id'];
                    $quantity = round((float) $allocation['quantity'], 3);

                    if (! $items->has($orderItemId)) {
                        throw new InvalidArgumentException('Une ligne divisée n’appartient pas à cette commande.');
                    }

                    if ($quantity <= 0) {
                        throw new InvalidArgumentException('La quantité divisée doit être strictement positive.');
                    }

                    $requested[$orderItemId] = ($requested[$orderItemId] ?? 0.0) + $quantity;
                    $normalizedAllocations[] = ['order_item_id' => $orderItemId, 'quantity' => $quantity];
                }

                $normalizedParts[] = $normalizedAllocations;
            }

            foreach ($items as $item) {
                $itemId = (int) $item->id;

                if (abs(($requested[$itemId] ?? 0.0) - (float) $item->quantity) > 0.000001) {
                    throw new InvalidArgumentException('La division doit répartir exactement chaque ligne commandée.');
                }

                $alreadySold = (float) DB::table('sale_items')
                    ->where('tenant_id', $tenantId)
                    ->where('order_item_id', $itemId)
                    ->sum('quantity');

                if ($alreadySold > 0.000001) {
                    throw new RuntimeException('Cette commande a déjà été divisée.');
                }
            }

            $saleIds = [];

            foreach ($normalizedParts as $partIndex => $allocations) {
                $subtotalMinor = 0;
                $saleItems = [];

                foreach ($allocations as $allocation) {
                    /** @var object{id: mixed, product_id: mixed, variant_id: mixed, recipe_version_id: mixed, recipe_snapshot_id: mixed, product_name: string, unit_price_minor: mixed} $item */
                    $item = $items->get($allocation['order_item_id']);
                    $lineTotalMinor = $this->lineTotal((int) $item->unit_price_minor, $allocation['quantity']);
                    $subtotalMinor += $lineTotalMinor;
                    $saleItems[] = [
                        'tenant_id' => $tenantId,
                        'product_id' => (int) $item->product_id,
                        'order_item_id' => (int) $item->id,
                        'recipe_version_id' => $item->recipe_version_id === null ? null : (int) $item->recipe_version_id,
                        'recipe_snapshot_id' => $item->recipe_snapshot_id === null ? null : (int) $item->recipe_snapshot_id,
                        'product_name' => $item->product_name,
                        'quantity' => $allocation['quantity'],
                        'unit_price_minor' => (int) $item->unit_price_minor,
                        'tax_rate' => null,
                        'tax_minor' => 0,
                        'discount_minor' => 0,
                        'total_minor' => $lineTotalMinor,
                        'currency_code' => (string) $order->currency_code,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                $partNumber = $partIndex + 1;
                $saleId = (int) DB::table('sales')->insertGetId([
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => (int) $order->id,
                    'number' => $this->nextNumber($tenantId, $establishmentId, 'sale', 'VTE'),
                    'status' => 'draft',
                    'currency_code' => (string) $order->currency_code,
                    'exchange_rate' => 1,
                    'subtotal_minor' => $subtotalMinor,
                    'tax_minor' => 0,
                    'discount_minor' => 0,
                    'total_minor' => $subtotalMinor,
                    'idempotency_key' => sprintf('order-split:%d:%d', $order->id, $partNumber),
                    'created_by' => $createdBy,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($saleItems as $saleItem) {
                    $saleItem['sale_id'] = $saleId;
                    DB::table('sale_items')->insert($saleItem);
                }

                $saleIds[] = $saleId;
            }

            $this->recordHistory($tenantId, (int) $order->id, (string) $order->status, (string) $order->status, $createdBy, [
                'split_sale_ids' => $saleIds,
            ]);

            $this->audit->log(
                'order.split',
                null,
                [],
                [
                    'order_id' => (int) $order->id,
                    'sale_ids' => $saleIds,
                    'parts' => count($saleIds),
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => (int) $order->id,
                    'order_number' => $order->number,
                ],
                sprintf('Commande %s divisée en %d ventes.', $order->number, count($saleIds)),
            );

            return $saleIds;
        });
    }

    public function find(int $tenantId, int $establishmentId, int $orderId): object
    {
        $order = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->first();

        if ($order === null) {
            throw new RuntimeException('Commande introuvable dans cet établissement.');
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordHistory(
        int $tenantId,
        int $orderId,
        ?string $fromStatus,
        string $toStatus,
        ?int $userId,
        array $metadata = [],
    ): void {
        DB::table('order_status_history')->insert([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $userId,
            'changed_at' => now(),
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function reserveStock(int $tenantId, int $establishmentId, object $order, ?int $userId): void
    {
        if ($order->stock_reserved_at !== null) {
            return;
        }

        $details = $this->reservationDetails($tenantId, $establishmentId, $order);
        $reference = sprintf('%s-RES', $order->number);

        foreach ($details as $detail) {
            $this->stocks->reserve(
                $tenantId,
                $establishmentId,
                $detail['product_id'],
                null,
                $detail['unit_id'],
                $detail['quantity'],
                $reference,
                $userId,
            );
        }

        DB::table('orders')->where('tenant_id', $tenantId)->where('id', $order->id)->update([
            'stock_reserved_at' => now(),
            'stock_reservation_details' => json_encode($details, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function releaseStock(int $tenantId, int $establishmentId, object $order, ?int $userId): void
    {
        if ($order->stock_reserved_at === null) {
            return;
        }

        $details = $this->decodeDetails($order->stock_reservation_details);
        $reference = sprintf('%s-ANN', $order->number);

        foreach ($details as $detail) {
            $this->stocks->release(
                $tenantId,
                $establishmentId,
                $detail['product_id'],
                null,
                $detail['unit_id'],
                $detail['quantity'],
                $reference,
                $userId,
            );
        }

        DB::table('orders')->where('tenant_id', $tenantId)->where('id', $order->id)->update([
            'stock_reserved_at' => null,
            'stock_reservation_details' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<int, array{order_item_id: int, product_id: int, unit_id: int, quantity: float}>
     */
    private function reservationDetails(int $tenantId, int $establishmentId, object $order): array
    {
        $details = [];
        $items = DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order->id)
            ->get();

        foreach ($items as $item) {
            if (in_array((string) $item->status, ['cancelled', 'served'], true)) {
                continue;
            }

            $result = $this->availability->resolve(
                $tenantId,
                $establishmentId,
                (int) $item->product_id,
                $item->variant_id === null ? null : (int) $item->variant_id,
                (float) $item->quantity,
            );

            if (! $result['is_available']) {
                throw new ProductUnavailableException((string) $result['reason'], [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => (int) $order->id,
                    'order_item_id' => (int) $item->id,
                ]);
            }

            $source = (string) $result['source'];

            if ($source === 'recipe') {
                foreach ($result['details']['ingredients'] ?? [] as $ingredient) {
                    $unitId = $this->ingredientUnitId(
                        $tenantId,
                        (int) $result['recipe_version_id'],
                        (int) $ingredient['product_id'],
                    );

                    if ($unitId === null || (float) $ingredient['required'] <= 0) {
                        continue;
                    }

                    $details[] = [
                        'order_item_id' => (int) $item->id,
                        'product_id' => (int) $ingredient['product_id'],
                        'unit_id' => $unitId,
                        'quantity' => round((float) $ingredient['required'], 6),
                    ];
                }

                continue;
            }

            if ($source !== 'stock') {
                continue;
            }

            $unitId = (int) ($result['details']['unit_id'] ?? $item->unit_id ?? 0);

            if ($unitId <= 0) {
                continue;
            }

            $details[] = [
                'order_item_id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'unit_id' => $unitId,
                'quantity' => round((float) $item->quantity, 6),
            ];
        }

        return $details;
    }

    private function ingredientUnitId(int $tenantId, int $recipeVersionId, int $productId): ?int
    {
        $unitId = DB::table('recipe_items')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $recipeVersionId)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->value('unit_id');

        return $unitId === null ? null : (int) $unitId;
    }

    /**
     * @return array<int, array{order_item_id: int, product_id: int, unit_id: int, quantity: float}>
     */
    private function decodeDetails(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        if (! is_array($decoded)) {
            return [];
        }

        $details = [];

        foreach ($decoded as $detail) {
            if (! is_array($detail)) {
                continue;
            }

            $details[] = [
                'order_item_id' => (int) ($detail['order_item_id'] ?? 0),
                'product_id' => (int) ($detail['product_id'] ?? 0),
                'unit_id' => (int) ($detail['unit_id'] ?? 0),
                'quantity' => (float) ($detail['quantity'] ?? 0),
            ];
        }

        return $details;
    }

    private function syncKitchenTicket(int $tenantId, int $orderId, string $orderStatus, ?int $userId): void
    {
        if ($orderStatus === 'sent') {
            $exists = DB::table('kitchen_tickets')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $orderId)
                ->exists();

            if (! $exists) {
                $order = DB::table('orders')->where('tenant_id', $tenantId)->where('id', $orderId)->first();

                DB::table('kitchen_tickets')->insert([
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'station' => null,
                    'status' => 'pending',
                    'assigned_to' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return;
        }

        $ticketStatus = [
            'preparing' => 'preparing',
            'ready' => 'ready',
            'served' => 'ready',
            'awaiting_payment' => 'ready',
            'cancelled' => 'cancelled',
        ][$orderStatus] ?? null;

        if ($ticketStatus === null) {
            return;
        }

        DB::table('kitchen_tickets')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->where('status', '!=', 'cancelled')
            ->update(['status' => $ticketStatus, 'updated_at' => now()]);
    }

    private function findForUpdate(int $tenantId, int $establishmentId, int $orderId): object
    {
        $order = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new RuntimeException('Commande introuvable dans cet établissement.');
        }

        return $order;
    }

    private function assertEstablishment(int $tenantId, int $establishmentId): void
    {
        $exists = DB::table('establishments')
            ->where('tenant_id', $tenantId)
            ->where('id', $establishmentId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Établissement introuvable pour cette entreprise.');
        }
    }

    private function assertAssignableServer(int $tenantId, int $establishmentId, int $serverId): void
    {
        $isMember = DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $serverId)
            ->where('status', 'active')
            ->exists();

        $hasRole = DB::table('user_establishment_roles')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $serverId)
            ->where('establishment_id', $establishmentId)
            ->exists();

        if (! $isMember || ! $hasRole) {
            throw new InvalidArgumentException('Le serveur n’est pas affecté à cet établissement.');
        }
    }

    private function latestSnapshotId(int $tenantId, int $recipeVersionId): ?int
    {
        $snapshotId = DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $recipeVersionId)
            ->orderByDesc('id')
            ->value('id');

        return $snapshotId === null ? null : (int) $snapshotId;
    }

    private function lineTotal(int $unitPriceMinor, float $quantity): int
    {
        return (int) round($unitPriceMinor * $quantity, 0, PHP_ROUND_HALF_UP);
    }

    private function nextNumber(int $tenantId, int $establishmentId, string $type, string $prefix): string
    {
        $year = (int) now()->year;
        $scope = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'type' => $type,
            'year' => $year,
        ];

        $sequence = DB::table('document_sequences')->where($scope)->lockForUpdate()->first();

        if ($sequence === null) {
            DB::table('document_sequences')->insert($scope + [
                'last_number' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $number = 1;
        } else {
            $number = (int) $sequence->last_number + 1;
            DB::table('document_sequences')->where('id', $sequence->id)->update([
                'last_number' => $number,
                'updated_at' => now(),
            ]);
        }

        return sprintf('%s-%04d-%05d', $prefix, $year, $number);
    }
}
