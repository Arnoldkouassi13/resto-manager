<?php

declare(strict_types=1);

namespace App\Support\Stocks;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Transferts inter-établissements : une expédition débite l'établissement
 * source, une réception partielle crédite l'établissement cible. Les deux
 * écritures sont atomiques et rejouables sans double mouvement.
 */
final class TransferService
{
    public function __construct(
        private readonly StockMovementService $movements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<int, array{product_id: int, unit_id: int, quantity: float}>  $items
     * @return array{transfer_id: int}
     */
    public function create(
        int $tenantId,
        int $fromEstablishmentId,
        int $toEstablishmentId,
        string $reference,
        int $createdBy,
        array $items,
    ): array {
        if ($fromEstablishmentId === $toEstablishmentId) {
            throw new InvalidArgumentException('Les établissements source et cible doivent être distincts.');
        }

        $reference = trim($reference);

        if ($reference === '' || $items === []) {
            throw new InvalidArgumentException('Un transfert exige une référence et au moins une ligne.');
        }

        $this->assertEstablishment($tenantId, $fromEstablishmentId);
        $this->assertEstablishment($tenantId, $toEstablishmentId);

        return DB::transaction(function () use ($tenantId, $fromEstablishmentId, $toEstablishmentId, $reference, $createdBy, $items): array {
            $transferId = DB::table('transfers')->insertGetId([
                'tenant_id' => $tenantId,
                'from_establishment_id' => $fromEstablishmentId,
                'to_establishment_id' => $toEstablishmentId,
                'reference' => $reference,
                'status' => 'draft',
                'created_by' => $createdBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($items as $item) {
                $quantity = (float) $item['quantity'];

                if ($quantity <= 0) {
                    throw new InvalidArgumentException('Les quantités transférées doivent être positives.');
                }

                $this->assertProduct($tenantId, (int) $item['product_id']);

                DB::table('transfer_items')->insert([
                    'tenant_id' => $tenantId,
                    'transfer_id' => $transferId,
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'quantity' => $quantity,
                    'received_quantity' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->audit->log('transfer.created', null, [], [
                'transfer_id' => $transferId,
                'reference' => $reference,
                'lines' => count($items),
            ], [
                'tenant_id' => $tenantId,
                'from_establishment_id' => $fromEstablishmentId,
                'to_establishment_id' => $toEstablishmentId,
            ], 'Transfert créé : '.$reference);

            return ['transfer_id' => $transferId];
        });
    }

    /**
     * @return array{transfer_id: int, shipped_lines: int}
     */
    public function ship(int $tenantId, int $transferId, int $userId): array
    {
        return DB::transaction(function () use ($tenantId, $transferId, $userId): array {
            $transfer = DB::table('transfers')
                ->where('tenant_id', $tenantId)
                ->where('id', $transferId)
                ->lockForUpdate()
                ->first();

            if ($transfer === null) {
                throw new InvalidArgumentException('Transfert introuvable.');
            }

            if ($transfer->status !== 'draft') {
                throw new InvalidArgumentException('Seul un transfert en brouillon peut être expédié.');
            }

            $lines = DB::table('transfer_items')
                ->where('tenant_id', $tenantId)
                ->where('transfer_id', $transferId)
                ->orderBy('id')
                ->get();

            foreach ($lines as $line) {
                $this->movements->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => (int) $transfer->from_establishment_id,
                    'product_id' => (int) $line->product_id,
                    'unit_id' => (int) $line->unit_id,
                    'direction' => 'out',
                    'quantity' => (float) $line->quantity,
                    'type' => 'transfer_shipped',
                    'source_type' => 'transfer',
                    'source_id' => $transferId,
                    'reference' => $transfer->reference.'-E'.(int) $line->id,
                    'idempotency_key' => 'transfer:'.$transferId.':ship:'.$line->id,
                    'user_id' => $userId,
                ]);
            }

            DB::table('transfers')->where('id', $transferId)->where('tenant_id', $tenantId)->update([
                'status' => 'shipped',
                'shipped_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log('transfer.shipped', null, ['status' => 'draft'], [
                'status' => 'shipped',
                'lines' => $lines->count(),
            ], [
                'tenant_id' => $tenantId,
                'transfer_id' => $transferId,
                'user_id' => $userId,
            ], 'Transfert expédié : '.$transfer->reference);

            return ['transfer_id' => $transferId, 'shipped_lines' => $lines->count()];
        });
    }

    /**
     * @param  array<int, float>  $quantities  indexés par identifiant de ligne
     * @return array{transfer_id: int, received_lines: int, status: string}
     */
    public function receive(int $tenantId, int $transferId, int $userId, array $quantities): array
    {
        return DB::transaction(function () use ($tenantId, $transferId, $userId, $quantities): array {
            $transfer = DB::table('transfers')
                ->where('tenant_id', $tenantId)
                ->where('id', $transferId)
                ->lockForUpdate()
                ->first();

            if ($transfer === null) {
                throw new InvalidArgumentException('Transfert introuvable.');
            }

            if ($transfer->status !== 'shipped') {
                throw new InvalidArgumentException('Seul un transfert expédié peut être réceptionné.');
            }

            $lines = DB::table('transfer_items')
                ->where('tenant_id', $tenantId)
                ->where('transfer_id', $transferId)
                ->orderBy('id')
                ->get();

            $receivedLines = 0;
            $allReceived = true;

            foreach ($lines as $line) {
                $quantity = (float) ($quantities[$line->id] ?? 0);

                if ($quantity < 0) {
                    throw new InvalidArgumentException('Une réception ne peut pas être négative.');
                }

                $remaining = (float) $line->quantity - (float) $line->received_quantity;
                $quantity = min($quantity, $remaining);

                if ($remaining - $quantity > 0.000001) {
                    $allReceived = false;
                }

                if ($quantity <= 0.000001) {
                    continue;
                }

                $newReceived = (float) $line->received_quantity + $quantity;

                DB::table('transfer_items')->where('id', $line->id)->where('tenant_id', $tenantId)->update([
                    'received_quantity' => $newReceived,
                    'updated_at' => now(),
                ]);

                $this->movements->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => (int) $transfer->to_establishment_id,
                    'product_id' => (int) $line->product_id,
                    'unit_id' => (int) $line->unit_id,
                    'direction' => 'in',
                    'quantity' => $quantity,
                    'type' => 'transfer_received',
                    'source_type' => 'transfer',
                    'source_id' => $transferId,
                    'reference' => $transfer->reference.'-R'.(int) $line->id.'-'.$newReceived,
                    'idempotency_key' => 'transfer:'.$transferId.':receive:'.$line->id.':'.$newReceived,
                    'user_id' => $userId,
                ]);
                $receivedLines++;
            }

            $status = $allReceived ? 'received' : 'shipped';

            DB::table('transfers')->where('id', $transferId)->where('tenant_id', $tenantId)->update([
                'status' => $status,
                'received_by' => $allReceived ? $userId : null,
                'received_at' => $allReceived ? now() : null,
                'updated_at' => now(),
            ]);

            $this->audit->log('transfer.received', null, ['status' => 'shipped'], [
                'status' => $status,
                'received_lines' => $receivedLines,
            ], [
                'tenant_id' => $tenantId,
                'transfer_id' => $transferId,
                'user_id' => $userId,
            ], 'Réception de transfert : '.$transfer->reference);

            return [
                'transfer_id' => $transferId,
                'received_lines' => $receivedLines,
                'status' => $status,
            ];
        });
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
