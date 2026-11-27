<?php

declare(strict_types=1);

namespace App\Support\Recipes;

use App\Support\Catalog\PriceService;
use App\Support\Catalog\UnitConversionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Versions de recette et instantanés immuables.
 *
 * Une version publiée ne doit jamais être réécrite : les ingrédients sont
 * copiés dans recipe_snapshots et référencés par les pièces de vente.
 */
final class RecipeService
{
    public function __construct(
        private readonly PriceService $prices,
        private readonly UnitConversionService $units,
    ) {}

    public function activeVersion(int $tenantId, int $productId, ?Carbon $at = null): ?object
    {
        $at ??= now();

        return DB::table('recipe_versions')
            ->join('recipes', 'recipes.id', '=', 'recipe_versions.recipe_id')
            ->where('recipe_versions.tenant_id', $tenantId)
            ->where('recipes.product_id', $productId)
            ->where('recipes.is_active', true)
            ->where('recipe_versions.is_active', true)
            ->where(function ($query) use ($at): void {
                $query->whereNull('recipe_versions.effective_at')
                    ->orWhere('recipe_versions.effective_at', '<=', $at);
            })
            ->orderByDesc('recipe_versions.effective_at')
            ->orderByDesc('recipe_versions.id')
            ->select([
                'recipe_versions.*',
                'recipes.name as recipe_name',
                'recipes.product_id as product_id',
            ])
            ->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function itemsForVersion(int $tenantId, int $versionId): array
    {
        return DB::table('recipe_items')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'recipe_items.product_id')
                    ->on('products.tenant_id', '=', 'recipe_items.tenant_id');
            })
            ->join('units', 'units.id', '=', 'recipe_items.unit_id')
            ->where('recipe_items.tenant_id', $tenantId)
            ->where('recipe_items.recipe_version_id', $versionId)
            ->orderBy('recipe_items.id')
            ->get([
                'recipe_items.id',
                'recipe_items.product_id',
                'recipe_items.unit_id',
                'recipe_items.quantity',
                'recipe_items.is_optional',
                'products.name as product_name',
                'products.sku as product_sku',
                'products.base_unit_id',
                'units.code as unit_code',
            ])
            ->map(fn ($item) => [
                'id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'product_name' => $item->product_name,
                'product_sku' => $item->product_sku,
                'base_unit_id' => (int) $item->base_unit_id,
                'unit_id' => (int) $item->unit_id,
                'unit_code' => $item->unit_code,
                'quantity' => (float) $item->quantity,
                'is_optional' => (bool) $item->is_optional,
            ])
            ->all();
    }

    public function nextVersion(int $tenantId, int $recipeId): int
    {
        $current = DB::table('recipe_versions')
            ->where('tenant_id', $tenantId)
            ->where('recipe_id', $recipeId)
            ->max('version');

        return (int) $current + 1;
    }

    /**
     * Publie une version, calcule son coût et fige son instantané.
     *
     * @return array<string, mixed>
     */
    public function publishVersion(
        int $tenantId,
        int $versionId,
        Carbon $effectiveAt,
        string $currencyCode,
        ?int $createdBy,
    ): array {
        return DB::transaction(function () use ($tenantId, $versionId, $effectiveAt, $currencyCode, $createdBy): array {
            $version = DB::table('recipe_versions')
                ->where('tenant_id', $tenantId)
                ->where('id', $versionId)
                ->first();

            if ($version === null) {
                throw new RuntimeException('Version de recette introuvable.');
            }

            DB::table('recipe_versions')
                ->where('tenant_id', $tenantId)
                ->where('recipe_id', $version->recipe_id)
                ->update(['is_active' => false, 'updated_at' => now()]);

            $cost = $this->computeCost($tenantId, $version, $effectiveAt, $currencyCode);

            DB::table('recipe_versions')
                ->where('tenant_id', $tenantId)
                ->where('id', $versionId)
                ->update([
                    'is_active' => true,
                    'effective_at' => $effectiveAt,
                    'cost_minor' => $cost,
                    'updated_at' => now(),
                ]);

            return $this->createSnapshot($tenantId, $versionId, $effectiveAt, $cost, $createdBy);
        });
    }

    /**
     * @param  object{id: mixed, recipe_id: mixed, version: mixed, name?: mixed, yield_quantity: mixed, yield_unit_id: mixed}  $version
     */
    public function computeCost(
        int $tenantId,
        object $version,
        Carbon $at,
        string $currencyCode,
    ): ?int {
        $yieldQuantity = (float) $version->yield_quantity;

        if ($yieldQuantity <= 0) {
            return null;
        }

        $cost = 0.0;

        foreach ($this->itemsForVersion($tenantId, (int) $version->id) as $item) {
            if ($item['is_optional']) {
                continue;
            }

            $quantity = $item['quantity'] / $yieldQuantity;

            if ($item['unit_id'] !== $item['base_unit_id']) {
                $converted = $this->units->convert($item['unit_id'], $item['base_unit_id'], $quantity);

                if ($converted === null) {
                    return null;
                }

                $quantity = $converted;
            }

            $price = $this->prices->resolve(
                $tenantId,
                $item['product_id'],
                null,
                null,
                $currencyCode,
                $at,
            );

            if ($price === null) {
                return null;
            }

            $cost += $quantity * $price['price_minor'];
        }

        return (int) round($cost);
    }

    /**
     * @return array<string, mixed>
     */
    public function createSnapshot(
        int $tenantId,
        int $versionId,
        ?Carbon $effectiveAt,
        ?int $costMinor,
        ?int $createdBy,
    ): array {
        $existing = DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $versionId)
            ->first();

        if ($existing !== null) {
            return $this->normalizeSnapshot($existing);
        }

        $version = DB::table('recipe_versions')
            ->join('recipes', 'recipes.id', '=', 'recipe_versions.recipe_id')
            ->join('units', 'units.id', '=', 'recipe_versions.yield_unit_id')
            ->where('recipe_versions.tenant_id', $tenantId)
            ->where('recipe_versions.id', $versionId)
            ->select([
                'recipe_versions.*',
                'recipes.name as recipe_name',
                'recipes.product_id as product_id',
                'units.code as yield_unit_code',
            ])
            ->first();

        if ($version === null) {
            throw new RuntimeException('Version de recette introuvable.');
        }

        $ingredients = $this->itemsForVersion($tenantId, $versionId);
        $hash = hash('sha256', json_encode([
            'version' => (int) $version->version,
            'yield_quantity' => (float) $version->yield_quantity,
            'yield_unit_id' => (int) $version->yield_unit_id,
            'effective_at' => $effectiveAt?->toDateTimeString(),
            'ingredients' => $ingredients,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $id = DB::table('recipe_snapshots')->insertGetId([
            'tenant_id' => $tenantId,
            'recipe_version_id' => $versionId,
            'product_id' => (int) $version->product_id,
            'version' => (int) $version->version,
            'name' => $version->recipe_name,
            'yield_quantity' => $version->yield_quantity,
            'yield_unit_id' => (int) $version->yield_unit_id,
            'cost_minor' => $costMinor ?? ($version->cost_minor === null ? null : (int) $version->cost_minor),
            'effective_at' => $effectiveAt,
            'ingredients' => json_encode($ingredients, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ingredients_hash' => $hash,
            'created_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var object{id: mixed} $created */
        $created = DB::table('recipe_snapshots')->where('id', $id)->first();

        return $this->normalizeSnapshot($created);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function allSnapshots(int $tenantId): array
    {
        return DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($snapshot) => $this->normalizeSnapshot($snapshot))
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function snapshotsForProduct(int $tenantId, int $productId): array
    {
        return DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->orderByDesc('version')
            ->get()
            ->map(fn ($snapshot) => $this->normalizeSnapshot($snapshot))
            ->all();
    }

    /**
     * @param  object{id: mixed}  $snapshot
     * @return array<string, mixed>
     */
    private function normalizeSnapshot(object $snapshot): array
    {
        return [
            'id' => (int) $snapshot->id,
            'version' => (int) $snapshot->version,
            'name' => $snapshot->name,
            'yield_quantity' => (float) $snapshot->yield_quantity,
            'cost_minor' => $snapshot->cost_minor === null ? null : (int) $snapshot->cost_minor,
            'effective_at' => $snapshot->effective_at,
            'ingredients' => json_decode((string) $snapshot->ingredients, true, 512, JSON_THROW_ON_ERROR),
            'ingredients_hash' => $snapshot->ingredients_hash,
        ];
    }
}
