<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Purchases\PurchaseService;
use App\Support\Stocks\StockValuationService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_partial_receipts_propagate_cost_lot_and_respect_ordered_quantity(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $productId = $this->createProduct($tenantId);
        $unitId = $this->unitId('PC');
        $userId = (int) $scenario['manager']->id;
        $supplierId = $this->createSupplier($tenantId);

        /** @var PurchaseService $purchases */
        $purchases = app(PurchaseService::class);
        /** @var StockValuationService $valuation */
        $valuation = app(StockValuationService::class);

        $order = $purchases->createOrder($tenantId, $supplierId, $establishmentId, 'BC-2026-0001', 'XOF', $userId, [
            ['product_id' => $productId, 'unit_id' => $unitId, 'quantity' => 5, 'unit_price_minor' => 800],
        ]);
        $purchases->placeOrder($tenantId, $order['order_id'], $userId);

        $orderItemId = (int) DB::table('purchase_order_items')
            ->where('purchase_order_id', $order['order_id'])
            ->value('id');

        $first = $purchases->receive($tenantId, $order['order_id'], 'BR-2026-0001', $userId, [
            [
                'order_item_id' => $orderItemId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'quantity' => 2,
                'unit_price_minor' => 800,
                'lot_number' => 'LOT-BC-1',
                'expiry_date' => '2027-01-31',
            ],
        ]);

        $this->assertSame('partially_received', DB::table('purchase_orders')->where('id', $order['order_id'])->value('status'));
        $this->assertSame(2.0, (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->value('quantity'));
        $this->assertSame(800, (int) DB::table('stock_lots')->where('tenant_id', $tenantId)->value('unit_cost_minor'));
        $this->assertSame(800, (int) DB::table('purchase_receipt_items')->where('purchase_receipt_id', $first['receipt_id'])->value('unit_price_minor'));

        $movement = DB::table('stock_movements')->where('source_id', $first['receipt_id'])->first();
        $this->assertSame('purchase_receipt', $movement->type);
        $this->assertSame('BR-2026-0001-L'.$orderItemId, $movement->reference);
        $this->assertSame(800, (int) $movement->unit_cost_minor);

        try {
            $purchases->receive($tenantId, $order['order_id'], 'BR-EXCESS', $userId, [
                [
                    'order_item_id' => $orderItemId,
                    'product_id' => $productId,
                    'unit_id' => $unitId,
                    'quantity' => 4,
                    'unit_price_minor' => 800,
                ],
            ]);
            $this->fail('Une réception ne peut pas dépasser le solde commandé.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, DB::table('purchase_receipts')->where('tenant_id', $tenantId)->count());
        }

        $purchases->receive($tenantId, $order['order_id'], 'BR-2026-0002', $userId, [
            [
                'order_item_id' => $orderItemId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'quantity' => 3,
                'unit_price_minor' => 900,
                'lot_number' => 'LOT-BC-2',
            ],
        ]);

        $this->assertSame('received', DB::table('purchase_orders')->where('id', $order['order_id'])->value('status'));
        $this->assertSame(5.0, (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->value('quantity'));

        $valuationResult = $valuation->valuateProduct($tenantId, $establishmentId, $productId, $unitId);
        $this->assertSame(4300, $valuationResult['total_minor']);
        $this->assertSame('fifo_lots', $valuationResult['method']);
    }

    public function test_foreign_supplier_cannot_be_used(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $otherTenantId = (int) $scenario['otherTenant']->id;
        $userId = (int) $scenario['manager']->id;

        $foreignSupplierId = $this->createSupplier($otherTenantId);

        /** @var PurchaseService $purchases */
        $purchases = app(PurchaseService::class);

        try {
            $purchases->createOrder($tenantId, $foreignSupplierId, (int) $scenario['plateau']->id, 'BC-CROSS', 'XOF', $userId, [
                ['product_id' => 1, 'unit_id' => $this->unitId('PC'), 'quantity' => 1, 'unit_price_minor' => 100],
            ]);
            $this->fail('Un fournisseur d’un autre tenant doit être refusé.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, DB::table('purchase_orders')->where('tenant_id', $tenantId)->count());
        }
    }

    private function createSupplier(int $tenantId): int
    {
        return (int) DB::table('suppliers')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Fournisseur test',
            'code' => 'FOU-'.uniqid(),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createProduct(int $tenantId): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $this->unitId('PC'),
            'name' => 'Produit achat',
            'slug' => 'produit-achat-'.uniqid(),
            'sku' => 'ACH-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
