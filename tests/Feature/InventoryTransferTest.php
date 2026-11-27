<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Stocks\InventoryService;
use App\Support\Stocks\StockMovementService;
use App\Support\Stocks\TransferService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class InventoryTransferTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_inventory_lifecycle_applies_signed_adjustment_once(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId);
        $unitId = $this->unitId('PC');
        $userId = (int) $scenario['manager']->id;

        /** @var InventoryService $inventories */
        $inventories = app(InventoryService::class);

        $session = $inventories->open($tenantId, $establishmentId, 'INV-2026-0001', $userId, 'Comptage mensuel');
        $count = $inventories->count($tenantId, $session['session_id'], $productId, $unitId, 6);
        $this->assertSame(0.0, $count['theoretical_quantity']);
        $this->assertSame(6.0, $count['difference_quantity']);

        $inventories->markCounted($tenantId, $session['session_id'], $userId);
        $closed = $inventories->close($tenantId, $session['session_id'], $userId);

        $this->assertSame(1, $closed['adjustments']);
        $this->assertSame('closed', DB::table('inventory_sessions')->where('id', $session['session_id'])->value('status'));
        $this->assertSame(6.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->value('quantity'));
        $this->assertSame(6.0, (float) DB::table('inventory_counts')
            ->where('id', $count['count_id'])
            ->value('difference_quantity'));

        $movement = DB::table('stock_movements')->where('tenant_id', $tenantId)->first();
        $this->assertSame('inventory_adjustment', $movement->type);
        $this->assertSame('inventory', $movement->source_type);
        $this->assertSame($session['session_id'], (int) $movement->source_id);
        $this->assertSame('INV-2026-0001-L'.$count['count_id'], $movement->reference);
        $this->assertSame(6.0, (float) $movement->quantity);

        try {
            $inventories->close($tenantId, $session['session_id'], $userId);
            $this->fail('Une clôture répétée doit être refusée.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, DB::table('stock_movements')->where('tenant_id', $tenantId)->count());
        }
    }

    public function test_transfer_ships_and_receives_partially_without_double_movement(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $plateauId = (int) $scenario['plateau']->id;
        $cocodyId = (int) $scenario['cocody']->id;
        $productId = $this->createProduct($tenantId);
        $unitId = $this->unitId('PC');
        $userId = (int) $scenario['manager']->id;

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);
        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $plateauId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => 4,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'AJU-TRANSFERT',
        ]);

        /** @var TransferService $transfers */
        $transfers = app(TransferService::class);
        $transfer = $transfers->create($tenantId, $plateauId, $cocodyId, 'TRF-2026-0001', $userId, [
            ['product_id' => $productId, 'unit_id' => $unitId, 'quantity' => 4],
        ]);

        try {
            $transfers->create($tenantId, $plateauId, (int) $scenario['otherEstablishment']->id, 'TRF-CROSS', $userId, [
                ['product_id' => $productId, 'unit_id' => $unitId, 'quantity' => 1],
            ]);
            $this->fail('Un transfert vers un autre tenant doit être refusé.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, DB::table('transfers')->where('tenant_id', $tenantId)->count());
        }

        $transfers->ship($tenantId, $transfer['transfer_id'], $userId);
        $this->assertSame(0.0, (float) $this->levelQuantity($tenantId, $plateauId, $productId));
        $this->assertSame('shipped', DB::table('transfers')->where('id', $transfer['transfer_id'])->value('status'));

        $lineId = (int) DB::table('transfer_items')->where('transfer_id', $transfer['transfer_id'])->value('id');
        $partial = $transfers->receive($tenantId, $transfer['transfer_id'], $userId, [$lineId => 2]);
        $this->assertSame('shipped', $partial['status']);
        $this->assertSame(2.0, (float) $this->levelQuantity($tenantId, $cocodyId, $productId));

        $final = $transfers->receive($tenantId, $transfer['transfer_id'], $userId, [$lineId => 2]);
        $this->assertSame('received', $final['status']);
        $this->assertSame(4.0, (float) $this->levelQuantity($tenantId, $cocodyId, $productId));
        $this->assertSame(4, DB::table('stock_movements')->where('tenant_id', $tenantId)->count());
    }

    private function createProduct(int $tenantId): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $this->unitId('PC'),
            'name' => 'Produit inventaire',
            'slug' => 'produit-inventaire-'.uniqid(),
            'sku' => 'INV-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function levelQuantity(int $tenantId, int $establishmentId, int $productId): float
    {
        return (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->sum('quantity');
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
