<?php

declare(strict_types=1);

namespace App\Support\Catalog;

use App\Exceptions\ProductUnavailableException;
use App\Support\Recipes\RecipeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Disponibilité calculée côté serveur : dérogation du gérant > produit service >
 * recette active > stock direct. Aucune quantité n'est réservée ici : la
 * réservation appartient aux phases commande/vente.
 */
final class AvailabilityService
{
    public function __construct(
        private readonly RecipeService $recipes,
        private readonly UnitConversionService $units,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function resolve(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId = null,
        float $quantity = 1.0,
        ?Carbon $at = null,
    ): array {
        $at ??= now();

        $product = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('id', $productId)
            ->whereNull('deleted_at')
            ->first();

        if ($product === null) {
            return $this->unavailable('Produit introuvable.', 'product', [], $quantity);
        }

        if (! (bool) $product->is_active) {
            return $this->unavailable('Produit désactivé.', 'product', [], $quantity);
        }

        $override = $this->findOverride($tenantId, $establishmentId, $productId, $variantId, $at);

        if ($override !== null) {
            $isAvailable = (bool) $override->is_available;

            return [
                'is_available' => $isAvailable,
                'is_orderable' => $isAvailable,
                'source' => 'manual',
                'reason' => $isAvailable ? null : $override->reason,
                'override_id' => (int) $override->id,
                'override_reason' => $override->reason,
                'recipe_version_id' => null,
                'details' => [],
                'checked_quantity' => $quantity,
            ];
        }

        if ((bool) $product->is_service) {
            return $this->available('service', 'Prestation sans consommation de stock.', [], $quantity);
        }

        $version = $this->recipes->activeVersion($tenantId, $productId, $at);

        if ($version !== null) {
            return $this->checkRecipe($tenantId, $establishmentId, $version, $quantity);
        }

        if (! (bool) $product->track_stock) {
            return $this->available('untracked', 'Produit suivi sans stock : disponibilité non calculée.', [], $quantity);
        }

        $required = $quantity;
        $available = $this->availableQuantity(
            $tenantId,
            $establishmentId,
            $productId,
            (int) $product->base_unit_id,
        );

        if ($available + 0.000001 < $required) {
            return $this->unavailable(sprintf(
                'Stock insuffisant : %s disponible(s) pour %s requis.',
                $this->formatQuantity($available),
                $this->formatQuantity($required),
            ), 'stock', [
                'product_id' => $productId,
                'unit_id' => (int) $product->base_unit_id,
                'available' => $available,
                'required' => $required,
            ], $quantity);
        }

        return $this->available('stock', 'Stock disponible.', [
            'product_id' => $productId,
            'unit_id' => (int) $product->base_unit_id,
            'available' => $available,
            'required' => $required,
        ], $quantity);
    }

    public function remainingQuantity(
        int $tenantId,
        int $establishmentId,
        int $productId,
    ): float {
        $product = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('id', $productId)
            ->whereNull('deleted_at')
            ->first(['base_unit_id']);

        if ($product === null) {
            return 0.0;
        }

        return $this->availableQuantity(
            $tenantId,
            $establishmentId,
            $productId,
            (int) $product->base_unit_id,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function assertOrderable(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
        float $quantity,
        array $context = [],
    ): void {
        $result = $this->resolve($tenantId, $establishmentId, $productId, $variantId, $quantity);

        if (! $result['is_available']) {
            throw new ProductUnavailableException(
                (string) $result['reason'],
                $context + [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                ],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function allOverrides(int $tenantId): array
    {
        return DB::table('product_availability_overrides')
            ->leftJoin('products', 'products.id', '=', 'product_availability_overrides.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'product_availability_overrides.variant_id')
            ->leftJoin('establishments', 'establishments.id', '=', 'product_availability_overrides.establishment_id')
            ->where('product_availability_overrides.tenant_id', $tenantId)
            ->orderByDesc('product_availability_overrides.id')
            ->get([
                'product_availability_overrides.id',
                'product_availability_overrides.product_id',
                'product_availability_overrides.variant_id',
                'product_availability_overrides.establishment_id',
                'product_availability_overrides.is_available',
                'product_availability_overrides.reason',
                'product_availability_overrides.valid_from',
                'product_availability_overrides.valid_until',
                'products.name as product_name',
                'product_variants.name as variant_name',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($override) => [
                'id' => (int) $override->id,
                'product_id' => (int) $override->product_id,
                'product_name' => $override->product_name,
                'variant_id' => $override->variant_id === null ? null : (int) $override->variant_id,
                'establishment_id' => $override->establishment_id === null ? null : (int) $override->establishment_id,
                'scope_label' => $override->establishment_name ?? 'Tous les établissements',
                'variant_name' => $override->variant_name ?? 'Toutes les variantes',
                'is_available' => (bool) $override->is_available,
                'reason' => $override->reason,
                'valid_from' => $override->valid_from,
                'valid_until' => $override->valid_until,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function overridesForProduct(int $tenantId, int $productId): array
    {
        return DB::table('product_availability_overrides')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'product_availability_overrides.variant_id')
            ->leftJoin('establishments', 'establishments.id', '=', 'product_availability_overrides.establishment_id')
            ->where('product_availability_overrides.tenant_id', $tenantId)
            ->where('product_availability_overrides.product_id', $productId)
            ->orderByDesc('product_availability_overrides.id')
            ->get([
                'product_availability_overrides.id',
                'product_availability_overrides.variant_id',
                'product_availability_overrides.establishment_id',
                'product_availability_overrides.is_available',
                'product_availability_overrides.reason',
                'product_availability_overrides.valid_from',
                'product_availability_overrides.valid_until',
                'product_variants.name as variant_name',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($override) => [
                'id' => (int) $override->id,
                'variant_id' => $override->variant_id === null ? null : (int) $override->variant_id,
                'establishment_id' => $override->establishment_id === null ? null : (int) $override->establishment_id,
                'scope_label' => $override->establishment_name ?? 'Tous les établissements',
                'variant_name' => $override->variant_name ?? 'Toutes les variantes',
                'is_available' => (bool) $override->is_available,
                'reason' => $override->reason,
                'valid_from' => $override->valid_from,
                'valid_until' => $override->valid_until,
            ])
            ->all();
    }

    private function findOverride(
        int $tenantId,
        int $establishmentId,
        int $productId,
        ?int $variantId,
        Carbon $at,
    ): ?object {
        $keys = [
            CatalogKeys::availabilityScopeKey($variantId, $establishmentId),
        ];

        if ($variantId !== null) {
            $keys[] = CatalogKeys::availabilityScopeKey(null, $establishmentId);
        }

        $keys[] = CatalogKeys::availabilityScopeKey($variantId, null);

        if ($variantId !== null) {
            $keys[] = CatalogKeys::availabilityScopeKey(null, null);
        }

        return DB::table('product_availability_overrides')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->whereIn('scope_key', array_values(array_unique($keys)))
            ->where(function ($query) use ($at): void {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', $at);
            })
            ->where(function ($query) use ($at): void {
                $query->whereNull('valid_until')->orWhere('valid_until', '>=', $at);
            })
            ->orderByRaw('CASE WHEN establishment_id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN variant_id IS NOT NULL THEN 0 ELSE 1 END')
            ->first();
    }

    /**
     * @param  object{id: mixed, yield_quantity: mixed, yield_unit_id: mixed}  $version
     * @return array<string, mixed>
     */
    private function checkRecipe(
        int $tenantId,
        int $establishmentId,
        object $version,
        float $quantity,
    ): array {
        $yieldQuantity = (float) $version->yield_quantity;
        $details = [];

        foreach ($this->recipes->itemsForVersion($tenantId, (int) $version->id) as $item) {
            if ($item['is_optional']) {
                continue;
            }

            $required = ($item['quantity'] / $yieldQuantity) * $quantity;
            $available = $this->availableQuantity(
                $tenantId,
                $establishmentId,
                $item['product_id'],
                $item['unit_id'],
            );

            $details[] = [
                'product_id' => $item['product_id'],
                'product_name' => $item['product_name'],
                'unit_code' => $item['unit_code'],
                'required' => $required,
                'available' => $available,
                'is_sufficient' => $available + 0.000001 >= $required,
            ];

            if ($available + 0.000001 < $required) {
                return $this->unavailable(sprintf(
                    'Stock insuffisant pour %s : %s %s disponible(s), %s %s requis.',
                    $item['product_name'],
                    $this->formatQuantity($available),
                    $item['unit_code'],
                    $this->formatQuantity($required),
                    $item['unit_code'],
                ), 'recipe', [
                    'recipe_version_id' => (int) $version->id,
                    'ingredients' => $details,
                ], $quantity);
            }
        }

        return $this->available('recipe', 'Recette active et ingrédients disponibles.', [
            'recipe_version_id' => (int) $version->id,
            'ingredients' => $details,
        ], $quantity);
    }

    private function availableQuantity(
        int $tenantId,
        int $establishmentId,
        int $productId,
        int $unitId,
    ): float {
        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->get(['unit_id', 'quantity', 'reserved_quantity']);

        $available = 0.0;

        foreach ($levels as $level) {
            $net = max(0.0, (float) $level->quantity - (float) $level->reserved_quantity);
            $converted = $this->units->convert((int) $level->unit_id, $unitId, $net);

            if ($converted !== null) {
                $available += $converted;
            }
        }

        return $available;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function available(
        string $source,
        string $description,
        array $details = [],
        float $quantity = 1.0,
    ): array {
        return [
            'is_available' => true,
            'is_orderable' => true,
            'source' => $source,
            'reason' => null,
            'description' => $description,
            'override_id' => null,
            'override_reason' => null,
            'recipe_version_id' => $details['recipe_version_id'] ?? null,
            'details' => $details,
            'checked_quantity' => $quantity,
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function unavailable(
        string $reason,
        string $source,
        array $details = [],
        float $quantity = 1.0,
    ): array {
        return [
            'is_available' => false,
            'is_orderable' => false,
            'source' => $source,
            'reason' => $reason,
            'description' => $reason,
            'override_id' => null,
            'override_reason' => null,
            'recipe_version_id' => $details['recipe_version_id'] ?? null,
            'details' => $details,
            'checked_quantity' => $quantity,
        ];
    }

    private function formatQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', ' '), '0'), ',');
    }
}
