<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Support\Catalog\CatalogKeys;
use Illuminate\Support\Facades\DB;

/**
 * Complète le scénario multi-tenant avec une zone, des tables et un produit
 * stocké, afin de tester les services et les écrans de service sans seeder démo.
 */
trait BuildsServiceScenario
{
    use BuildsTenantScenario;

    /**
     * @return array<string, mixed>
     */
    protected function buildServiceScenario(): array
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $now = now();

        $zoneId = (int) DB::table('service_zones')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'name' => 'Salle principale',
            'slug' => 'salle-principale',
            'sort_order' => 10,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $tableIds = [];

        foreach (['T01', 'T02', 'T03'] as $index => $code) {
            $tableIds[] = (int) DB::table('dining_tables')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'zone_id' => $zoneId,
                'current_order_id' => null,
                'name' => 'Table '.$code,
                'code' => $code,
                'capacity' => 4,
                'position_x' => ($index + 1) * 10,
                'position_y' => 10,
                'shape' => 'rect',
                'status' => 'free',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $productId = $this->createServiceProduct($tenantId, 'service-plat', 'PLAT-SERVICE', 1500);
        $secondProductId = $this->createServiceProduct($tenantId, 'service-boisson', 'BOI-SERVICE', 600);

        $kitchenStationId = (int) DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'code' => 'KITCHEN-TEST',
            'name' => 'Cuisine test',
            'kind' => 'kitchen',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barStationId = (int) DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'code' => 'BAR-TEST',
            'name' => 'Bar test',
            'kind' => 'bar',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([[$productId, $kitchenStationId], [$secondProductId, $barStationId]] as [$stationProductId, $stationId]) {
            DB::table('product_stations')->insert([
                'tenant_id' => $tenantId,
                'product_id' => $stationProductId,
                'station_id' => $stationId,
                'is_primary' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $unitId = (int) DB::table('units')->where('code', 'PC')->value('id');

        foreach ([$productId, $secondProductId] as $stockProductId) {
            DB::table('stock_levels')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $stockProductId,
                'variant_id' => null,
                'unit_id' => $unitId,
                'variant_key' => '',
                'quantity' => 10,
                'reserved_quantity' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $scenario + [
            'zone_id' => $zoneId,
            'table_ids' => $tableIds,
            'product_id' => $productId,
            'second_product_id' => $secondProductId,
            'kitchen_station_id' => $kitchenStationId,
            'bar_station_id' => $barStationId,
            'unit_id' => $unitId,
        ];
    }

    private function createServiceProduct(int $tenantId, string $slug, string $sku, int $priceMinor): int
    {
        $unitId = (int) DB::table('units')->where('code', 'PC')->value('id');
        $now = now();

        $productId = (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $unitId,
            'name' => str_replace('-', ' ', $slug),
            'slug' => $slug,
            'sku' => $sku,
            'is_service' => false,
            'track_stock' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('product_prices')->insert([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'variant_id' => null,
            'establishment_id' => null,
            'currency_code' => 'XOF',
            'price_minor' => $priceMinor,
            'cost_minor' => null,
            'price_scope_key' => CatalogKeys::priceScopeKey(null, null, 'XOF', null),
            'effective_at' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $productId;
    }
}
