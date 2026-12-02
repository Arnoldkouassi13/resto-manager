<?php

declare(strict_types=1);

namespace App\Support\Stocks;

use App\Exceptions\InsufficientStockException;
use App\Support\Audit\AuditLogger;
use App\Support\Catalog\UnitConversionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Écritures de stock signées, verrouillées et idempotentes.
 *
 * Une entrée est positive, une sortie négative. Toute écriture exige une pièce
 * justificative (source_type, source_id, reference) et consomme les lots par
 * ordre de réception (FIFO). Le niveau de stock est verrouillé avec
 * lockForUpdate() : le solde ne peut jamais devenir négatif, y compris sous
 * transactions concurrentes.
 */
final class StockMovementService
{
    private const TOLERANCE = 0.000001;

    public function __construct(
        private readonly UnitConversionService $units,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     product_id: int,
     *     unit_id: int,
     *     direction: string,
     *     quantity: float,
     *     type?: string,
     *     source_type: string,
     *     source_id: int,
     *     reference: string,
     *     variant_id?: int|null,
     *     idempotency_key?: string|null,
     *     unit_cost_minor?: int|null,
     *     lot_number?: string|null,
     *     expiry_date?: string|null,
     *     user_id?: int|null
     * }  $payload
     * @return array{movement_id: int, replayed: bool, stock_level_id: int, unit_cost_minor: int|null}
     */
    public function record(array $payload): array
    {
        $direction = (string) $payload['direction'];
        $quantity = (float) $payload['quantity'];
        $sourceType = trim((string) $payload['source_type']);
        $reference = trim((string) $payload['reference']);
        $type = ($payload['type'] ?? null) === null || ($payload['type'] ?? null) === ''
            ? ($direction === 'in' ? 'adjustment_in' : 'adjustment_out')
            : (string) $payload['type'];

        if (! in_array($direction, ['in', 'out'], true)) {
            throw new InvalidArgumentException('La direction du mouvement doit être « in » ou « out ».');
        }

        if ($quantity <= 0) {
            throw new InvalidArgumentException('La quantité d’un mouvement doit être strictement positive.');
        }

        if ($sourceType === '' || $reference === '' || (int) $payload['source_id'] <= 0) {
            throw new InvalidArgumentException('Toute écriture de stock exige une pièce justificative complète.');
        }

        $idempotencyKey = ($payload['idempotency_key'] ?? null) === null
            || ($payload['idempotency_key'] ?? null) === ''
                ? $this->makeIdempotencyKey($payload)
                : (string) $payload['idempotency_key'];

        return DB::transaction(function () use ($payload, $direction, $quantity, $sourceType, $reference, $type, $idempotencyKey): array {
            $existing = DB::table('stock_movements')
                ->where('tenant_id', (int) $payload['tenant_id'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                if ($existing->source_type !== $sourceType || $existing->reference !== $reference) {
                    throw new InvalidArgumentException('La clé d’idempotence est déjà utilisée par une autre pièce justificative.');
                }

                return [
                    'movement_id' => (int) $existing->id,
                    'replayed' => true,
                    'stock_level_id' => (int) $existing->stock_level_id,
                    'unit_cost_minor' => $existing->unit_cost_minor === null ? null : (int) $existing->unit_cost_minor,
                ];
            }

            $variantId = ($payload['variant_id'] ?? null) === null ? null : (int) $payload['variant_id'];
            $unitCostMinor = ($payload['unit_cost_minor'] ?? null) === null ? null : (int) $payload['unit_cost_minor'];

            if ($direction === 'in') {
                $outcome = $this->recordEntry($payload, $variantId, $quantity, $unitCostMinor);
            } else {
                $outcome = $this->recordExit($payload, $variantId, $quantity);
                $unitCostMinor = $outcome['unit_cost_minor'];
            }

            $movementId = DB::table('stock_movements')->insertGetId([
                'tenant_id' => (int) $payload['tenant_id'],
                'establishment_id' => (int) $payload['establishment_id'],
                'product_id' => (int) $payload['product_id'],
                'variant_id' => $variantId,
                'unit_id' => (int) $payload['unit_id'],
                'stock_level_id' => $outcome['stock_level_id'],
                'type' => $type,
                'quantity' => $direction === 'in' ? $quantity : -$quantity,
                'source_type' => $sourceType,
                'source_id' => (int) $payload['source_id'],
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'unit_cost_minor' => $unitCostMinor,
                'created_by' => ($payload['user_id'] ?? null) === null ? null : (int) $payload['user_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'stock.movement_recorded',
                null,
                [],
                [
                    'movement_id' => $movementId,
                    'direction' => $direction,
                    'quantity' => $quantity,
                    'reference' => $reference,
                    'stock_level_id' => $outcome['stock_level_id'],
                ],
                [
                    'tenant_id' => (int) $payload['tenant_id'],
                    'establishment_id' => (int) $payload['establishment_id'],
                    'product_id' => (int) $payload['product_id'],
                    'source_type' => $sourceType,
                    'source_id' => (int) $payload['source_id'],
                    'idempotency_key' => $idempotencyKey,
                ],
                sprintf('Mouvement de stock %s : %s.', $direction === 'in' ? 'entrant' : 'sortant', $reference),
            );

            return [
                'movement_id' => $movementId,
                'replayed' => false,
                'stock_level_id' => $outcome['stock_level_id'],
                'unit_cost_minor' => $unitCostMinor,
            ];
        });
    }

    /**
     * Réserve une quantité sans modifier le stock physique.
     *
     * @return array{stock_level_id: int, reserved_quantity: float}
     */
    public function reserve(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
        int $unitId,
        float $quantity,
        string $reference,
        ?int $userId = null,
    ): array {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('La quantité réservée doit être strictement positive.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $productId, $variantId, $unitId, $quantity, $reference, $userId): array {
            $levels = $this->lockedLevelsForProduct($tenantId, $establishmentId, $productId, $variantId);

            $remaining = $quantity;
            $firstLevelId = null;

            foreach ($levels as $level) {
                $factor = $this->units->convert((int) $level->unit_id, $unitId, 1.0);

                if ($factor === null || $factor <= 0) {
                    continue;
                }

                $availableInRequestedUnit = ((float) $level->quantity - (float) $level->reserved_quantity) * $factor;

                if ($availableInRequestedUnit <= self::TOLERANCE) {
                    continue;
                }

                $takeInRequestedUnit = min($remaining, $availableInRequestedUnit);
                $takeInLevelUnit = $takeInRequestedUnit / $factor;

                $level->reserved_quantity = (float) $level->reserved_quantity + $takeInLevelUnit;

                DB::table('stock_levels')->where('id', $level->id)->update([
                    'reserved_quantity' => $level->reserved_quantity,
                    'updated_at' => now(),
                ]);

                $firstLevelId ??= (int) $level->id;
                $remaining -= $takeInRequestedUnit;

                if ($remaining <= self::TOLERANCE) {
                    break;
                }
            }

            if ($remaining > self::TOLERANCE) {
                throw new InsufficientStockException('Stock disponible insuffisant pour la réservation.', [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'available' => $quantity - $remaining,
                    'required' => $quantity,
                    'reference' => $reference,
                ]);
            }

            $reservedTotal = $this->reservedTotalInUnit($levels, $unitId);

            $this->audit->log('stock.reserved', null, [], [
                'reserved_quantity' => $reservedTotal,
                'reference' => $reference,
            ], [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'user_id' => $userId,
            ], 'Quantité réservée pour une commande.');

            return [
                'stock_level_id' => $firstLevelId ?? 0,
                'reserved_quantity' => $reservedTotal,
            ];
        });
    }

    /**
     * Libère tout ou partie d'une réservation, sans la rendre négative.
     *
     * @return array{stock_level_id: int, reserved_quantity: float}
     */
    public function release(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
        int $unitId,
        float $quantity,
        string $reference,
        ?int $userId = null,
    ): array {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('La quantité libérée doit être strictement positive.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $productId, $variantId, $unitId, $quantity, $reference, $userId): array {
            $levels = $this->lockedLevelsForProduct($tenantId, $establishmentId, $productId, $variantId);

            $remaining = $quantity;
            $firstLevelId = null;

            foreach ($levels as $level) {
                $factor = $this->units->convert((int) $level->unit_id, $unitId, 1.0);

                if ($factor === null || $factor <= 0) {
                    continue;
                }

                $reservedInRequestedUnit = (float) $level->reserved_quantity * $factor;

                if ($reservedInRequestedUnit <= self::TOLERANCE) {
                    continue;
                }

                $takeInRequestedUnit = min($remaining, $reservedInRequestedUnit);
                $takeInLevelUnit = $takeInRequestedUnit / $factor;

                $level->reserved_quantity = max(0.0, (float) $level->reserved_quantity - $takeInLevelUnit);

                DB::table('stock_levels')->where('id', $level->id)->update([
                    'reserved_quantity' => $level->reserved_quantity,
                    'updated_at' => now(),
                ]);

                $firstLevelId ??= (int) $level->id;
                $remaining -= $takeInRequestedUnit;

                if ($remaining <= self::TOLERANCE) {
                    break;
                }
            }

            $reservedTotal = $this->reservedTotalInUnit($levels, $unitId);

            $this->audit->log('stock.released', null, [], [
                'reserved_quantity' => $reservedTotal,
                'reference' => $reference,
            ], [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'user_id' => $userId,
            ], 'Réservation libérée.');

            return [
                'stock_level_id' => $firstLevelId ?? 0,
                'reserved_quantity' => $reservedTotal,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{stock_level_id: int, unit_cost_minor: int|null}
     */
    private function recordEntry(array $payload, ?int $variantId, float $quantity, ?int $unitCostMinor): array
    {
        $level = $this->lockOrCreateLevel(
            (int) $payload['tenant_id'],
            (int) $payload['establishment_id'],
            (int) $payload['product_id'],
            $variantId,
            (int) $payload['unit_id'],
        );

        $levelUnitId = (int) $level->unit_id;
        $inLevelQuantity = $levelUnitId === (int) $payload['unit_id']
            ? $quantity
            : $this->units->convert((int) $payload['unit_id'], $levelUnitId, $quantity);

        if ($inLevelQuantity === null) {
            throw new InvalidArgumentException('Aucune conversion d’unité disponible pour entrer ce produit en stock.');
        }

        DB::table('stock_levels')->where('id', $level->id)->update([
            'quantity' => (float) $level->quantity + $inLevelQuantity,
            'updated_at' => now(),
        ]);

        $this->storeLot($payload, (int) $level->id, $inLevelQuantity, $unitCostMinor);

        return ['stock_level_id' => (int) $level->id, 'unit_cost_minor' => $unitCostMinor];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{stock_level_id: int, unit_cost_minor: int|null}
     */
    private function recordExit(array $payload, ?int $variantId, float $quantity): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $productId = (int) $payload['product_id'];
        $unitId = (int) $payload['unit_id'];

        $levels = $this->lockedLevelsForProduct($tenantId, $establishmentId, $productId, $variantId);

        $remaining = $quantity;
        $weightedCost = 0.0;
        $firstLevelId = null;

        foreach ($levels as $level) {
            $factor = $this->units->convert((int) $level->unit_id, $unitId, 1.0);

            if ($factor === null || $factor <= 0) {
                continue;
            }

            $availableInRequestedUnit = ((float) $level->quantity - (float) $level->reserved_quantity) * $factor;

            if ($availableInRequestedUnit <= self::TOLERANCE) {
                continue;
            }

            $takeInRequestedUnit = min($remaining, $availableInRequestedUnit);
            $takeInLevelUnit = $takeInRequestedUnit / $factor;
            $lotCost = $this->deductLots($tenantId, (int) $level->id, $takeInLevelUnit);

            DB::table('stock_levels')->where('id', $level->id)->update([
                'quantity' => max(0.0, (float) $level->quantity - $takeInLevelUnit),
                'updated_at' => now(),
            ]);

            if ($lotCost !== null) {
                $weightedCost += $lotCost * $takeInLevelUnit;
            }

            $firstLevelId ??= (int) $level->id;
            $remaining -= $takeInRequestedUnit;

            if ($remaining <= self::TOLERANCE) {
                break;
            }
        }

        if ($remaining > self::TOLERANCE) {
            throw new InsufficientStockException(sprintf(
                'Stock insuffisant : %s disponible(s) pour %s requis.',
                $this->formatQuantity($quantity - $remaining),
                $this->formatQuantity($quantity),
            ), [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'unit_id' => $unitId,
                'available' => $quantity - $remaining,
                'required' => $quantity,
                'reference' => $payload['reference'],
            ]);
        }

        return [
            'stock_level_id' => $firstLevelId ?? 0,
            'unit_cost_minor' => $weightedCost > 0 ? (int) round($weightedCost / $quantity) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeLot(array $payload, int $stockLevelId, float $quantity, ?int $unitCostMinor): void
    {
        $tenantId = (int) $payload['tenant_id'];
        $lotNumber = ($payload['lot_number'] ?? null) === null ? '' : (string) $payload['lot_number'];
        $expiryDate = ($payload['expiry_date'] ?? null) === null ? null : (string) $payload['expiry_date'];

        $lot = DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->where('stock_level_id', $stockLevelId)
            ->where('lot_number', $lotNumber)
            ->lockForUpdate()
            ->first();

        if ($lot === null) {
            DB::table('stock_lots')->insert([
                'tenant_id' => $tenantId,
                'stock_level_id' => $stockLevelId,
                'lot_number' => $lotNumber,
                'quantity' => $quantity,
                'expiry_date' => $expiryDate,
                'received_at' => now(),
                'unit_cost_minor' => $unitCostMinor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $oldCost = $lot->unit_cost_minor === null ? null : (int) $lot->unit_cost_minor;
        $newCost = $this->mergeLotCosts(
            (float) $lot->quantity,
            $oldCost,
            $quantity,
            $unitCostMinor,
        );

        DB::table('stock_lots')->where('id', $lot->id)->update([
            'quantity' => (float) $lot->quantity + $quantity,
            'expiry_date' => $expiryDate ?? $lot->expiry_date,
            'received_at' => now(),
            'unit_cost_minor' => $newCost,
            'updated_at' => now(),
        ]);
    }

    private function mergeLotCosts(float $oldQuantity, ?int $oldCost, float $newQuantity, ?int $newCost): ?int
    {
        if ($oldCost === null && $newCost === null) {
            return null;
        }

        if ($oldCost === null) {
            return $newCost;
        }

        if ($newCost === null) {
            return $oldCost;
        }

        $totalQuantity = $oldQuantity + $newQuantity;

        return $totalQuantity <= 0
            ? $oldCost
            : (int) round((($oldQuantity * $oldCost) + ($newQuantity * $newCost)) / $totalQuantity);
    }

    /**
     * Consomme un lot FIFO et renvoie le coût unitaire moyen des quantités
     * prélevées dans les lots valorisés.
     */
    private function deductLots(int $tenantId, int $stockLevelId, float $quantity): ?float
    {
        $lots = DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->where('stock_level_id', $stockLevelId)
            ->where('quantity', '>', 0)
            ->orderByRaw('received_at IS NOT NULL, received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $remaining = $quantity;
        $weightedCost = 0.0;
        $costedQuantity = 0.0;

        foreach ($lots as $lot) {
            if ($remaining <= self::TOLERANCE) {
                break;
            }

            $take = min($remaining, (float) $lot->quantity);
            $cost = $lot->unit_cost_minor === null ? null : (int) $lot->unit_cost_minor;

            DB::table('stock_lots')->where('id', $lot->id)->update([
                'quantity' => max(0.0, (float) $lot->quantity - $take),
                'updated_at' => now(),
            ]);

            if ($cost !== null) {
                $weightedCost += $take * $cost;
                $costedQuantity += $take;
            }

            $remaining -= $take;
        }

        return $costedQuantity > 0 ? $weightedCost / $costedQuantity : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeIdempotencyKey(array $payload): string
    {
        return hash('sha256', implode('|', [
            (int) $payload['tenant_id'],
            (int) $payload['establishment_id'],
            (int) $payload['product_id'],
            ($payload['variant_id'] ?? null) === null ? '' : (int) $payload['variant_id'],
            (int) $payload['unit_id'],
            (string) $payload['direction'],
            ($payload['type'] ?? null) === null ? '' : (string) $payload['type'],
            number_format((float) $payload['quantity'], 3, '.', ''),
            (string) $payload['source_type'],
            (int) $payload['source_id'],
            (string) $payload['reference'],
        ]));
    }

    /**
     * @param  array<int, object>  $levels
     */
    private function reservedTotalInUnit(array $levels, int $unitId): float
    {
        $total = 0.0;

        foreach ($levels as $level) {
            $factor = $this->units->convert((int) $level->unit_id, $unitId, 1.0);

            if ($factor === null || $factor <= 0) {
                continue;
            }

            $total += (float) $level->reserved_quantity * $factor;
        }

        return $total;
    }

    /**
     * @return array<int, object>
     */
    private function lockedLevelsForProduct(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
    ): array {
        $candidates = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->when($variantId === null, fn ($query) => $query->whereNull('variant_id'), fn ($query) => $query->where('variant_id', $variantId))
            ->orderBy('id')
            ->get();

        $levels = [];

        foreach ($candidates as $candidate) {
            $locked = DB::table('stock_levels')->where('id', $candidate->id)->lockForUpdate()->first();

            if ($locked !== null) {
                $levels[] = $locked;
            }
        }

        return $levels;
    }

    private function lockOrCreateLevel(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
        int $unitId,
    ): object {
        $scope = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'unit_id' => $unitId,
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            /** @var object|null $level */
            $level = DB::table('stock_levels')->where($scope)->lockForUpdate()->first();

            if ($level !== null) {
                return $level;
            }

            try {
                $id = DB::table('stock_levels')->insertGetId($scope + [
                    'variant_key' => $variantId === null ? '' : (string) $variantId,
                    'quantity' => 0,
                    'reserved_quantity' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $exception) {
                if ($attempt === 0) {
                    continue;
                }

                throw $exception;
            }

            /** @var object $created */
            $created = DB::table('stock_levels')->where('id', $id)->lockForUpdate()->first();

            return $created;
        }

        throw new RuntimeException('Impossible de verrouiller le niveau de stock.');
    }

    private function formatQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', ' '), '0'), ',');
    }
}
