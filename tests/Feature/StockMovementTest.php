<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Support\Stocks\StockMovementService;
use App\Support\Stocks\StockValuationService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class StockMovementTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_entry_requires_a_document_and_is_idempotent(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId, 'PC');
        $unitId = $this->unitId('PC');

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);

        $first = $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 4,
            'source_type' => 'manual',
            'source_id' => (int) $scenario['manager']->id,
            'reference' => 'AJU-2026-0001',
            'lot_number' => 'LOT-A',
            'unit_cost_minor' => 750,
            'user_id' => (int) $scenario['manager']->id,
        ]);

        $replay = $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 4,
            'source_type' => 'manual',
            'source_id' => (int) $scenario['manager']->id,
            'reference' => 'AJU-2026-0001',
            'lot_number' => 'LOT-A',
            'unit_cost_minor' => 750,
            'user_id' => (int) $scenario['manager']->id,
        ]);

        $this->assertFalse($first['replayed']);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['movement_id'], $replay['movement_id']);
        $this->assertSame(4.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->value('quantity'));
        $this->assertSame(1, DB::table('stock_movements')->where('tenant_id', $tenantId)->count());
        $this->assertSame(1, DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->where('lot_number', 'LOT-A')
            ->count());

        $movement = DB::table('stock_movements')->where('id', $first['movement_id'])->first();
        $this->assertSame('manual', $movement->source_type);
        $this->assertSame('AJU-2026-0001', $movement->reference);
        $this->assertSame(4.0, (float) $movement->quantity);

        $audit = DB::table('audit_logs')->where('action', 'stock.movement_recorded')->first();
        $this->assertNotNull($audit);
        $this->assertSame($tenantId, (int) json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR)['tenant_id']);
    }

    public function test_exit_consumes_fifo_lots_and_rejects_negative_stock(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId, 'PC');
        $unitId = $this->unitId('PC');
        $userId = (int) $scenario['manager']->id;

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);

        foreach ([['LOT-1', 2, 500], ['LOT-2', 3, 900]] as [$lot, $quantity, $cost]) {
            $movements->record([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'direction' => 'in',
                'quantity' => $quantity,
                'source_type' => 'purchase_receipt',
                'source_id' => 10,
                'reference' => 'BR-'.$lot,
                'lot_number' => $lot,
                'unit_cost_minor' => $cost,
                'user_id' => $userId,
            ]);
        }

        $exit = $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'out',
            'quantity' => 3,
            'source_type' => 'transfer',
            'source_id' => 22,
            'reference' => 'TRF-2026-0001',
            'user_id' => $userId,
        ]);

        $this->assertSame(633, $exit['unit_cost_minor']);
        $this->assertSame(2.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->value('quantity'));
        $this->assertSame(0.0, (float) DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->where('lot_number', 'LOT-1')
            ->value('quantity'));
        $this->assertSame(2.0, (float) DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->where('lot_number', 'LOT-2')
            ->value('quantity'));

        try {
            $movements->record([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'direction' => 'out',
                'quantity' => 3,
                'source_type' => 'transfer',
                'source_id' => 23,
                'reference' => 'TRF-2026-0002',
                'user_id' => $userId,
            ]);
            $this->fail('Une sortie supérieure au stock disponible doit être refusée.');
        } catch (InsufficientStockException $exception) {
            $this->assertSame($productId, $exception->context['product_id']);
            $this->assertSame(2.0, $exception->context['available']);
        }

        $this->assertSame(2.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->value('quantity'));
        $this->assertSame(3, DB::table('stock_movements')->where('tenant_id', $tenantId)->count());
    }

    public function test_reservations_reduce_available_quantity_and_can_be_released(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId, 'PC');
        $unitId = $this->unitId('PC');

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);

        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 5,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'AJU-RESERVATION',
        ]);

        $reserved = $movements->reserve($tenantId, $establishmentId, $productId, null, $unitId, 3, 'CMD-100');
        $this->assertSame(3.0, $reserved['reserved_quantity']);

        try {
            $movements->record([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'direction' => 'out',
                'quantity' => 3,
                'source_type' => 'sale',
                'source_id' => 100,
                'reference' => 'VTE-100',
            ]);
            $this->fail('Une sortie ne peut pas consommer la quantité réservée.');
        } catch (InsufficientStockException) {
            $this->assertSame(5.0, (float) DB::table('stock_levels')->where('id', $reserved['stock_level_id'])->value('quantity'));
        }

        $released = $movements->release($tenantId, $establishmentId, $productId, null, $unitId, 2, 'CMD-ANNULEE');
        $this->assertSame(1.0, $released['reserved_quantity']);

        $exit = $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'out',
            'quantity' => 4,
            'source_type' => 'sale',
            'source_id' => 101,
            'reference' => 'VTE-101',
        ]);
        $this->assertSame(1.0, (float) DB::table('stock_levels')->where('id', $exit['stock_level_id'])->value('quantity'));
    }

    public function test_reservation_converts_units_between_stock_levels_and_recipes(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId, 'KG');
        $kilogramId = $this->unitId('KG');
        $gramId = $this->unitId('G');

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);

        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $kilogramId,
            'direction' => 'in',
            'quantity' => 7,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'AJU-FARINE',
        ]);

        $reserved = $movements->reserve($tenantId, $establishmentId, $productId, null, $gramId, 300, 'CMD-FARINE');

        $this->assertSame(300.0, $reserved['reserved_quantity']);
        $this->assertSame(0.3, (float) DB::table('stock_levels')
            ->where('id', $reserved['stock_level_id'])
            ->value('reserved_quantity'));

        $released = $movements->release($tenantId, $establishmentId, $productId, null, $gramId, 300, 'CMD-FARINE-ANNULEE');

        $this->assertSame(0.0, $released['reserved_quantity']);
        $this->assertSame(0.0, (float) DB::table('stock_levels')
            ->where('id', $released['stock_level_id'])
            ->value('reserved_quantity'));
    }

    public function test_valuation_uses_lot_costs_then_price_history(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId, 'PC');
        $unitId = $this->unitId('PC');

        DB::table('product_prices')->insert([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'currency_code' => 'XOF',
            'price_minor' => 2000,
            'cost_minor' => 800,
            'price_scope_key' => 'valuation-test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);
        /** @var StockValuationService $valuation */
        $valuation = app(StockValuationService::class);

        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 2,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'VAL-1',
            'unit_cost_minor' => 600,
        ]);
        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 2,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'VAL-2',
        ]);

        $result = $valuation->valuateProduct($tenantId, $establishmentId, $productId, $unitId);

        $this->assertSame(4.0, $result['quantity']);
        $this->assertSame(2400, $result['total_minor']);
        $this->assertSame(600, $result['unit_cost_minor']);
        $this->assertSame('fifo_lots', $result['method']);

        $fallbackProductId = $this->createProduct($tenantId, 'PC');
        DB::table('product_prices')->insert([
            'tenant_id' => $tenantId,
            'product_id' => $fallbackProductId,
            'currency_code' => 'XOF',
            'price_minor' => 1500,
            'cost_minor' => 500,
            'price_scope_key' => 'valuation-fallback',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $fallbackProductId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 3,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'VAL-FALLBACK',
        ]);

        $fallback = $valuation->valuateProduct($tenantId, $establishmentId, $fallbackProductId, $unitId);
        $this->assertSame(1500, $fallback['total_minor']);
        $this->assertSame('weighted_fallback', $fallback['method']);
    }

    private function createProduct(int $tenantId, string $unitCode): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $this->unitId($unitCode),
            'name' => 'Produit stock',
            'slug' => 'produit-stock-'.uniqid(),
            'sku' => 'STK-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
