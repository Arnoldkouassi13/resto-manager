<?php

declare(strict_types=1);

namespace App\Support\Stocks;

use App\Support\Audit\AuditLogger;
use App\Support\Catalog\UnitConversionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Inventaires théorique/constaté : ouverture, comptage, bascule « counted »
 * puis clôture par écritures compensatoires signées et idempotentes.
 */
final class InventoryService
{
    public function __construct(
        private readonly UnitConversionService $units,
        private readonly StockMovementService $movements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{session_id: int, reference: string}
     */
    public function open(
        int $tenantId,
        int $establishmentId,
        string $reference,
        int $openedBy,
        ?string $notes = null,
    ): array {
        $reference = trim($reference);

        if ($reference === '') {
            throw new InvalidArgumentException('La référence d’inventaire est obligatoire.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $reference, $openedBy, $notes): array {
            $sessionId = DB::table('inventory_sessions')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'reference' => $reference,
                'status' => 'open',
                'opened_by' => $openedBy,
                'opened_at' => now(),
                'notes' => $notes,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log('inventory.opened', null, [], [
                'session_id' => $sessionId,
                'reference' => $reference,
            ], [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
            ], 'Inventaire ouvert : '.$reference);

            return ['session_id' => $sessionId, 'reference' => $reference];
        });
    }

    /**
     * @return array{count_id: int, theoretical_quantity: float, difference_quantity: float}
     */
    public function count(
        int $tenantId,
        int $sessionId,
        int $productId,
        int $unitId,
        float $countedQuantity,
        ?string $notes = null,
    ): array {
        if ($countedQuantity < 0) {
            throw new InvalidArgumentException('Une quantité constatée ne peut pas être négative.');
        }

        return DB::transaction(function () use ($tenantId, $sessionId, $productId, $unitId, $countedQuantity, $notes): array {
            $session = $this->findSession($tenantId, $sessionId);

            if (! in_array($session->status, ['open', 'counted'], true)) {
                throw new InvalidArgumentException('Cet inventaire est déjà clôturé.');
            }

            $theoretical = $this->theoreticalQuantity(
                $tenantId,
                (int) $session->establishment_id,
                $productId,
                $unitId,
            );

            $attributes = [
                'unit_id' => $unitId,
                'theoretical_quantity' => $theoretical,
                'counted_quantity' => $countedQuantity,
                'difference_quantity' => $countedQuantity - $theoretical,
                'notes' => $notes,
                'updated_at' => now(),
            ];

            DB::table('inventory_counts')->updateOrInsert([
                'tenant_id' => $tenantId,
                'inventory_session_id' => $sessionId,
                'product_id' => $productId,
            ], $attributes + ['created_at' => now()]);

            $count = DB::table('inventory_counts')
                ->where('tenant_id', $tenantId)
                ->where('inventory_session_id', $sessionId)
                ->where('product_id', $productId)
                ->first(['id', 'theoretical_quantity', 'difference_quantity']);

            return [
                'count_id' => (int) $count->id,
                'theoretical_quantity' => (float) $count->theoretical_quantity,
                'difference_quantity' => (float) $count->difference_quantity,
            ];
        });
    }

    /**
     * @return array{session_id: int, count: int}
     */
    public function markCounted(int $tenantId, int $sessionId, int $userId): array
    {
        return DB::transaction(function () use ($tenantId, $sessionId, $userId): array {
            $session = $this->findSession($tenantId, $sessionId);

            if ($session->status !== 'open') {
                throw new InvalidArgumentException('Seul un inventaire ouvert peut passer en comptage terminé.');
            }

            $count = DB::table('inventory_counts')
                ->where('tenant_id', $tenantId)
                ->where('inventory_session_id', $sessionId)
                ->count();

            if ($count === 0) {
                throw new InvalidArgumentException('Aucune ligne comptée : clôture impossible.');
            }

            DB::table('inventory_sessions')->where('id', $sessionId)->where('tenant_id', $tenantId)->update([
                'status' => 'counted',
                'updated_at' => now(),
            ]);

            $this->audit->log('inventory.counted', null, ['status' => 'open'], [
                'status' => 'counted',
                'lines' => $count,
            ], [
                'tenant_id' => $tenantId,
                'session_id' => $sessionId,
                'user_id' => $userId,
            ], 'Comptage terminé : '.$session->reference);

            return ['session_id' => $sessionId, 'count' => $count];
        });
    }

    /**
     * @return array{session_id: int, adjustments: int}
     */
    public function close(int $tenantId, int $sessionId, int $userId): array
    {
        return DB::transaction(function () use ($tenantId, $sessionId, $userId): array {
            $session = DB::table('inventory_sessions')
                ->where('tenant_id', $tenantId)
                ->where('id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($session === null) {
                throw new InvalidArgumentException('Inventaire introuvable.');
            }

            if ($session->status !== 'counted') {
                throw new InvalidArgumentException('L’inventaire doit être en statut « counted » avant clôture.');
            }

            $counts = DB::table('inventory_counts')
                ->where('tenant_id', $tenantId)
                ->where('inventory_session_id', $sessionId)
                ->orderBy('id')
                ->get();

            $adjustments = 0;

            foreach ($counts as $count) {
                $unitId = (int) $count->unit_id;
                $current = $this->theoreticalQuantity(
                    $tenantId,
                    (int) $session->establishment_id,
                    (int) $count->product_id,
                    $unitId,
                );
                $difference = (float) $count->counted_quantity - $current;

                DB::table('inventory_counts')->where('id', $count->id)->where('tenant_id', $tenantId)->update([
                    'theoretical_quantity' => $current,
                    'difference_quantity' => $difference,
                    'updated_at' => now(),
                ]);

                if (abs($difference) <= 0.000001) {
                    continue;
                }

                $this->movements->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => (int) $session->establishment_id,
                    'product_id' => (int) $count->product_id,
                    'unit_id' => $unitId,
                    'direction' => $difference > 0 ? 'in' : 'out',
                    'quantity' => abs($difference),
                    'type' => 'inventory_adjustment',
                    'source_type' => 'inventory',
                    'source_id' => $sessionId,
                    'reference' => $session->reference.'-L'.$count->id,
                    'idempotency_key' => 'inventory:'.$sessionId.':'.$count->id,
                    'user_id' => $userId,
                ]);
                $adjustments++;
            }

            DB::table('inventory_sessions')->where('id', $sessionId)->where('tenant_id', $tenantId)->update([
                'status' => 'closed',
                'closed_by' => $userId,
                'closed_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log('inventory.closed', null, ['status' => 'counted'], [
                'status' => 'closed',
                'adjustments' => $adjustments,
            ], [
                'tenant_id' => $tenantId,
                'session_id' => $sessionId,
                'user_id' => $userId,
            ], 'Inventaire clôturé : '.$session->reference);

            return ['session_id' => $sessionId, 'adjustments' => $adjustments];
        });
    }

    private function findSession(int $tenantId, int $sessionId): object
    {
        $session = DB::table('inventory_sessions')
            ->where('tenant_id', $tenantId)
            ->where('id', $sessionId)
            ->first();

        if ($session === null) {
            throw new InvalidArgumentException('Inventaire introuvable.');
        }

        return $session;
    }

    private function theoreticalQuantity(
        int $tenantId,
        int $establishmentId,
        int $productId,
        int $unitId,
    ): float {
        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->get(['unit_id', 'quantity']);

        $quantity = 0.0;

        foreach ($levels as $level) {
            $converted = $this->units->convert((int) $level->unit_id, $unitId, (float) $level->quantity);

            if ($converted !== null) {
                $quantity += $converted;
            }
        }

        return $quantity;
    }
}
