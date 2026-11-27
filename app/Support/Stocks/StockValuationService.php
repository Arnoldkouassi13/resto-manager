<?php

declare(strict_types=1);

namespace App\Support\Stocks;

use App\Support\Catalog\UnitConversionService;
use Illuminate\Support\Facades\DB;

/**
 * Valorisation des stocks : coût FIFO des lots réceptionnés, complété par le
 * coût d'achat historisé lorsque les lots ne portent pas encore de coût.
 * Aucune valeur n'est réécrite : une réception passée garde son prix.
 */
final class StockValuationService
{
    public function __construct(private readonly UnitConversionService $units) {}

    /**
     * @return array{quantity: float, total_minor: int, unit_cost_minor: int|null, method: string}
     */
    public function valuateProduct(
        int $tenantId,
        int $establishmentId,
        int $productId,
        int $unitId,
        ?int $variantId = null,
    ): array {
        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->when($variantId === null, fn ($query) => $query->whereNull('variant_id'), fn ($query) => $query->where('variant_id', $variantId))
            ->get(['id', 'unit_id', 'quantity']);

        $quantityInRequestedUnit = 0.0;
        $totalMinor = 0.0;
        $costedQuantity = 0.0;

        foreach ($levels as $level) {
            $factor = $this->units->convert((int) $level->unit_id, $unitId, 1.0);

            if ($factor === null) {
                continue;
            }

            $levelQuantity = (float) $level->quantity;
            $quantityInRequestedUnit += $levelQuantity * $factor;

            $lots = DB::table('stock_lots')
                ->where('tenant_id', $tenantId)
                ->where('stock_level_id', $level->id)
                ->where('quantity', '>', 0)
                ->whereNotNull('unit_cost_minor')
                ->orderByRaw('received_at IS NOT NULL, received_at')
                ->orderBy('id')
                ->get(['quantity', 'unit_cost_minor']);

            foreach ($lots as $lot) {
                $lotQuantity = (float) $lot->quantity;
                $totalMinor += $lotQuantity * (int) $lot->unit_cost_minor;
                $costedQuantity += $lotQuantity * $factor;
            }
        }

        $uncostedQuantity = max(0.0, $quantityInRequestedUnit - $costedQuantity);
        $fallbackCost = $this->latestCost($tenantId, $productId, $unitId);

        if ($fallbackCost !== null && $uncostedQuantity > 0) {
            $totalMinor += $uncostedQuantity * $fallbackCost;
        }

        $method = $costedQuantity > 0 && $uncostedQuantity <= 0.000001
            ? 'fifo_lots'
            : ($fallbackCost !== null ? 'weighted_fallback' : 'unvaluated');

        return [
            'quantity' => $quantityInRequestedUnit,
            'total_minor' => (int) round($totalMinor),
            'unit_cost_minor' => $quantityInRequestedUnit > 0
                ? (int) round($totalMinor / $quantityInRequestedUnit)
                : null,
            'method' => $method,
        ];
    }

    private function latestCost(int $tenantId, int $productId, int $unitId): ?int
    {
        $product = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('id', $productId)
            ->first(['base_unit_id']);

        if ($product === null) {
            return null;
        }

        $price = DB::table('product_prices')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->whereNotNull('cost_minor')
            ->where('is_active', true)
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first(['cost_minor']);

        if ($price === null) {
            return null;
        }

        $factor = $this->units->convert((int) $product->base_unit_id, $unitId, 1.0);

        if ($factor === null || $factor <= 0) {
            return null;
        }

        return (int) round((int) $price->cost_minor / $factor);
    }
}
