<?php

declare(strict_types=1);

namespace App\Support\Catalog;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Résout le prix applicable sans jamais réécrire un prix historique.
 *
 * Priorité : variante exacte > prix produit, établissement exact > prix entreprise,
 * puis date d'effet la plus récente. Les prix futurs sont exclus.
 */
final class PriceService
{
    /**
     * @return array<string, mixed>|null
     */
    public function resolve(
        int $tenantId,
        int $productId,
        ?int $variantId,
        ?int $establishmentId,
        string $currencyCode,
        ?Carbon $at = null,
    ): ?array {
        $at ??= now();

        $rows = DB::table('product_prices')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where(function ($query) use ($variantId): void {
                if ($variantId === null) {
                    $query->whereNull('variant_id');

                    return;
                }

                $query->where('variant_id', $variantId)->orWhereNull('variant_id');
            })
            ->where(function ($query) use ($establishmentId): void {
                if ($establishmentId === null) {
                    $query->whereNull('establishment_id');

                    return;
                }

                $query->where('establishment_id', $establishmentId)->orWhereNull('establishment_id');
            })
            ->where('currency_code', strtoupper($currencyCode))
            ->where('is_active', true)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_at')
                    ->orWhere('effective_at', '<=', $at);
            })
            ->get()
            ->all();

        usort($rows, function ($left, $right) use ($variantId, $establishmentId): int {
            $leftScore = $this->specificity($left, $variantId, $establishmentId);
            $rightScore = $this->specificity($right, $variantId, $establishmentId);

            if ($leftScore !== $rightScore) {
                return $rightScore <=> $leftScore;
            }

            $leftDate = $left->effective_at === null ? 0 : (int) strtotime((string) $left->effective_at);
            $rightDate = $right->effective_at === null ? 0 : (int) strtotime((string) $right->effective_at);

            if ($leftDate !== $rightDate) {
                return $rightDate <=> $leftDate;
            }

            return (int) $right->id <=> (int) $left->id;
        });

        $price = $rows[0] ?? null;

        if ($price === null) {
            return null;
        }

        return [
            'id' => (int) $price->id,
            'price_minor' => (int) $price->price_minor,
            'cost_minor' => $price->cost_minor === null ? null : (int) $price->cost_minor,
            'currency_code' => $price->currency_code,
            'tax_rate_id' => $price->tax_rate_id === null ? null : (int) $price->tax_rate_id,
            'effective_at' => $price->effective_at,
            'variant_id' => $price->variant_id === null ? null : (int) $price->variant_id,
            'establishment_id' => $price->establishment_id === null ? null : (int) $price->establishment_id,
            'scope_label' => $this->scopeLabel($price, $variantId, $establishmentId),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(int $tenantId, int $productId): array
    {
        return DB::table('product_prices')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'product_prices.variant_id')
            ->leftJoin('establishments', 'establishments.id', '=', 'product_prices.establishment_id')
            ->where('product_prices.tenant_id', $tenantId)
            ->where('product_prices.product_id', $productId)
            ->orderByDesc('product_prices.effective_at')
            ->orderByDesc('product_prices.id')
            ->get([
                'product_prices.id',
                'product_prices.variant_id',
                'product_prices.establishment_id',
                'product_prices.currency_code',
                'product_prices.price_minor',
                'product_prices.cost_minor',
                'product_prices.effective_at',
                'product_prices.is_active',
                'product_variants.name as variant_name',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($price) => [
                'id' => (int) $price->id,
                'variant_name' => $price->variant_name ?? 'Toutes les variantes',
                'establishment_name' => $price->establishment_name ?? 'Tous les établissements',
                'currency_code' => $price->currency_code,
                'price_minor' => (int) $price->price_minor,
                'cost_minor' => $price->cost_minor === null ? null : (int) $price->cost_minor,
                'effective_at' => $price->effective_at,
                'is_active' => (bool) $price->is_active,
            ])
            ->all();
    }

    /**
     * @param  object{variant_id: mixed, establishment_id: mixed}  $price
     */
    private function specificity(object $price, ?int $variantId, ?int $establishmentId): int
    {
        $variantScore = 1;

        if ($variantId !== null && $price->variant_id !== null && (int) $price->variant_id === $variantId) {
            $variantScore = 2;
        }

        $establishmentScore = 2;

        if ($establishmentId !== null && $price->establishment_id !== null && (int) $price->establishment_id === $establishmentId) {
            $establishmentScore = 4;
        }

        return $variantScore + $establishmentScore;
    }

    /**
     * @param  object{variant_id: mixed, establishment_id: mixed}  $price
     */
    private function scopeLabel(object $price, ?int $variantId, ?int $establishmentId): string
    {
        $variant = $price->variant_id !== null && $variantId !== null && (int) $price->variant_id === $variantId
            ? 'variante'
            : 'produit';
        $establishment = $price->establishment_id !== null
            && $establishmentId !== null
            && (int) $price->establishment_id === $establishmentId
                ? 'établissement'
                : 'entreprise';

        return $variant.' / '.$establishment;
    }
}
