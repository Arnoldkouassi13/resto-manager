<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Support\Audit\AuditLogger;
use App\Support\Stocks\StockMovementService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bons de commande et réceptions fournisseur : le coût d'achat est propagé
 * au lot reçu, la quantité reçue ne dépasse jamais la quantité commandée et
 * chaque réception est une pièce justificative de mouvement de stock.
 */
final class PurchaseService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<int, array{product_id: int, unit_id: int, quantity: float, unit_price_minor: int}>  $items
     * @return array{order_id: int}
     */
    public function createOrder(
        int $tenantId,
        int $supplierId,
        int $establishmentId,
        string $reference,
        string $currencyCode,
        int $createdBy,
        array $items,
    ): array {
        if (trim($reference) === '' || $items === []) {
            throw new InvalidArgumentException('Une commande exige une référence et au moins une ligne.');
        }

        $this->assertSupplier($tenantId, $supplierId);
        $this->assertEstablishment($tenantId, $establishmentId);

        return DB::transaction(function () use ($tenantId, $supplierId, $establishmentId, $reference, $currencyCode, $createdBy, $items): array {
            $orderId = DB::table('purchase_orders')->insertGetId([
                'tenant_id' => $tenantId,
                'supplier_id' => $supplierId,
                'establishment_id' => $establishmentId,
                'reference' => $reference,
                'status' => 'draft',
                'currency_code' => strtoupper($currencyCode),
                'exchange_rate' => 1,
                'created_by' => $createdBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($items as $item) {
                if ((float) $item['quantity'] <= 0 || (int) $item['unit_price_minor'] < 0) {
                    throw new InvalidArgumentException('Quantité et prix d’achat doivent être valides.');
                }

                $this->assertProduct($tenantId, (int) $item['product_id']);

                DB::table('purchase_order_items')->insert([
                    'tenant_id' => $tenantId,
                    'purchase_order_id' => $orderId,
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'quantity' => (float) $item['quantity'],
                    'received_quantity' => 0,
                    'unit_price_minor' => (int) $item['unit_price_minor'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->audit->log('purchase.order_created', null, [], [
                'order_id' => $orderId,
                'reference' => $reference,
                'lines' => count($items),
            ], [
                'tenant_id' => $tenantId,
                'supplier_id' => $supplierId,
                'establishment_id' => $establishmentId,
            ], 'Bon de commande créé : '.$reference);

            return ['order_id' => $orderId];
        });
    }

    /**
     * @return array{order_id: int}
     */
    public function placeOrder(int $tenantId, int $orderId, int $userId): array
    {
        return DB::transaction(function () use ($tenantId, $orderId, $userId): array {
            $order = $this->findOrder($tenantId, $orderId);

            if ($order->status !== 'draft') {
                throw new InvalidArgumentException('Seul un brouillon peut être commandé.');
            }

            DB::table('purchase_orders')->where('id', $orderId)->where('tenant_id', $tenantId)->update([
                'status' => 'ordered',
                'ordered_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log('purchase.order_placed', null, ['status' => 'draft'], [
                'status' => 'ordered',
            ], [
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'user_id' => $userId,
            ], 'Commande transmise au fournisseur : '.$order->reference);

            return ['order_id' => $orderId];
        });
    }

    /**
     * @param  array<int, array{order_item_id: int, product_id: int, unit_id: int, quantity: float, unit_price_minor: int, lot_number?: string|null, expiry_date?: string|null}>  $items
     * @return array{receipt_id: int, lines: int}
     */
    public function receive(
        int $tenantId,
        int $orderId,
        string $reference,
        int $receivedBy,
        array $items,
        ?string $notes = null,
    ): array {
        if (trim($reference) === '' || $items === []) {
            throw new InvalidArgumentException('Une réception exige une référence et au moins une ligne.');
        }

        return DB::transaction(function () use ($tenantId, $orderId, $reference, $receivedBy, $items, $notes): array {
            $order = DB::table('purchase_orders')
                ->where('tenant_id', $tenantId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new InvalidArgumentException('Commande introuvable.');
            }

            if (! in_array($order->status, ['ordered', 'partially_received'], true)) {
                throw new InvalidArgumentException('Cette commande ne peut plus être réceptionnée.');
            }

            $receiptId = DB::table('purchase_receipts')->insertGetId([
                'tenant_id' => $tenantId,
                'purchase_order_id' => $orderId,
                'establishment_id' => (int) $order->establishment_id,
                'reference' => $reference,
                'currency_code' => $order->currency_code,
                'exchange_rate' => $order->exchange_rate,
                'received_by' => $receivedBy,
                'received_at' => now(),
                'notes' => $notes,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($items as $item) {
                $orderItem = DB::table('purchase_order_items')
                    ->where('tenant_id', $tenantId)
                    ->where('purchase_order_id', $orderId)
                    ->where('id', (int) $item['order_item_id'])
                    ->lockForUpdate()
                    ->first();

                if ($orderItem === null) {
                    throw new InvalidArgumentException('Ligne de commande externe à l’entreprise.');
                }

                $quantity = (float) $item['quantity'];
                $remaining = (float) $orderItem->quantity - (float) $orderItem->received_quantity;

                if ($quantity <= 0 || $quantity > $remaining + 0.000001 || (int) $item['unit_price_minor'] < 0) {
                    throw new InvalidArgumentException('La quantité réceptionnée dépasse le solde commandé ou le prix est invalide.');
                }

                $newReceived = (float) $orderItem->received_quantity + $quantity;

                DB::table('purchase_order_items')->where('id', $orderItem->id)->where('tenant_id', $tenantId)->update([
                    'received_quantity' => $newReceived,
                    'updated_at' => now(),
                ]);

                DB::table('purchase_receipt_items')->insert([
                    'tenant_id' => $tenantId,
                    'purchase_receipt_id' => $receiptId,
                    'purchase_order_item_id' => $orderItem->id,
                    'product_id' => (int) $orderItem->product_id,
                    'unit_id' => (int) $orderItem->unit_id,
                    'quantity' => $quantity,
                    'unit_price_minor' => (int) $item['unit_price_minor'],
                    'expiry_date' => ($item['expiry_date'] ?? null) === null ? null : (string) $item['expiry_date'],
                    'lot_number' => ($item['lot_number'] ?? null) === null ? '' : (string) $item['lot_number'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->movements->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => (int) $order->establishment_id,
                    'product_id' => (int) $orderItem->product_id,
                    'unit_id' => (int) $orderItem->unit_id,
                    'direction' => 'in',
                    'quantity' => $quantity,
                    'type' => 'purchase_receipt',
                    'source_type' => 'purchase_receipt',
                    'source_id' => $receiptId,
                    'reference' => $reference.'-L'.$orderItem->id,
                    'idempotency_key' => 'purchase:'.$receiptId.':'.$orderItem->id,
                    'unit_cost_minor' => (int) $item['unit_price_minor'],
                    'lot_number' => ($item['lot_number'] ?? null) === null ? '' : (string) $item['lot_number'],
                    'expiry_date' => ($item['expiry_date'] ?? null) === null ? null : (string) $item['expiry_date'],
                    'user_id' => $receivedBy,
                ]);
            }

            $fullyReceived = ! DB::table('purchase_order_items')
                ->where('tenant_id', $tenantId)
                ->where('purchase_order_id', $orderId)
                ->whereRaw('received_quantity + 0.000001 < quantity')
                ->exists();

            DB::table('purchase_orders')->where('id', $orderId)->where('tenant_id', $tenantId)->update([
                'status' => $fullyReceived ? 'received' : 'partially_received',
                'updated_at' => now(),
            ]);

            $this->audit->log('purchase.received', null, ['status' => $order->status], [
                'receipt_id' => $receiptId,
                'lines' => count($items),
                'status' => $fullyReceived ? 'received' : 'partially_received',
            ], [
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'user_id' => $receivedBy,
            ], 'Réception fournisseur : '.$reference);

            return ['receipt_id' => $receiptId, 'lines' => count($items)];
        });
    }

    private function findOrder(int $tenantId, int $orderId): object
    {
        $order = DB::table('purchase_orders')->where('tenant_id', $tenantId)->where('id', $orderId)->first();

        if ($order === null) {
            throw new InvalidArgumentException('Commande introuvable.');
        }

        return $order;
    }

    private function assertSupplier(int $tenantId, int $supplierId): void
    {
        $exists = DB::table('suppliers')
            ->where('tenant_id', $tenantId)
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Fournisseur introuvable ou inactif.');
        }
    }

    private function assertEstablishment(int $tenantId, int $establishmentId): void
    {
        $exists = DB::table('establishments')
            ->where('tenant_id', $tenantId)
            ->where('id', $establishmentId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Établissement externe à l’entreprise.');
        }
    }

    private function assertProduct(int $tenantId, int $productId): void
    {
        $exists = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('id', $productId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Produit externe à l’entreprise.');
        }
    }
}
