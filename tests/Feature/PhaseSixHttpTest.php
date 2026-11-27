<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\DemoTenantSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class PhaseSixHttpTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_open_every_phase_six_screen(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $user = $scenario['manager'];

        $this->actingAs($user)->get('/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stocks/Index')
                ->where('can.view', true)
                ->where('can.manage', true));
        $this->actingAs($user)->get('/inventories')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventories/Index')
                ->where('can.manage', true));
        $this->actingAs($user)->get('/transfers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Transfers/Index')
                ->where('can.manage', true));
        $this->actingAs($user)->get('/suppliers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Suppliers/Index')
                ->where('can.manage', true));
        $this->actingAs($user)->get('/purchases')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchases/Index')
                ->where('can.manage', true));
    }

    public function test_cashier_can_view_stock_but_cannot_adjust_it(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])->get('/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stocks/Index')
                ->where('can.view', true)
                ->where('can.manage', false));

        $this->actingAs($scenario['cashier'])->post('/stocks/adjust', [
            'establishment_id' => $scenario['plateau']->id,
            'product_id' => $this->productId((int) $scenario['tenant']->id, 'permission-produit'),
            'unit_id' => $this->unitId('PC'),
            'direction' => 'in',
            'quantity' => 1,
            'source_type' => 'manual',
            'source_id' => 1,
            'reference' => 'AJU-REFUSE',
        ])->assertForbidden();

        $this->assertSame(0, DB::table('stock_movements')->where('tenant_id', $scenario['tenant']->id)->count());
    }

    public function test_cashier_cannot_open_supplier_and_purchase_screens(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])->get('/suppliers')->assertForbidden();
        $this->actingAs($scenario['cashier'])->get('/purchases')->assertForbidden();
        $this->actingAs($scenario['cashier'])->get('/transfers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
    }

    public function test_stock_adjustment_requires_a_document_and_creates_an_audited_movement(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $productId = $this->productId($tenantId, 'ajustement-produit');

        $this->actingAs($scenario['manager'])->post('/stocks/adjust', [
            'establishment_id' => $scenario['plateau']->id,
            'product_id' => $productId,
            'unit_id' => $this->unitId('PC'),
            'direction' => 'in',
            'quantity' => 2,
        ])->assertSessionHasErrors(['source_type', 'source_id', 'reference']);

        $this->actingAs($scenario['manager'])->post('/stocks/adjust', [
            'establishment_id' => $scenario['plateau']->id,
            'product_id' => $productId,
            'unit_id' => $this->unitId('PC'),
            'direction' => 'in',
            'quantity' => 3,
            'source_type' => 'manual',
            'source_id' => (int) $scenario['manager']->id,
            'reference' => 'AJU-HTTP-0001',
            'lot_number' => 'LOT-HTTP',
            'unit_cost_minor' => 700,
        ])->assertSessionHasNoErrors();

        $this->assertSame(3.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->value('quantity'));
        $this->assertDatabaseHas('stock_movements', [
            'tenant_id' => $tenantId,
            'reference' => 'AJU-HTTP-0001',
            'source_type' => 'manual',
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenantId,
            'action' => 'stock.movement_recorded',
        ]);
    }

    public function test_cross_tenant_supplier_cannot_be_updated(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $foreignSupplierId = (int) DB::table('suppliers')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'name' => 'Fournisseur externe',
            'code' => 'AWA-EXT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($scenario['manager'])->put('/suppliers/'.$foreignSupplierId, [
            'name' => 'Fournisseur détourné',
            'code' => 'AWA-EXT',
            'is_active' => true,
        ])->assertNotFound();

        $this->assertSame('Fournisseur externe', DB::table('suppliers')->where('id', $foreignSupplierId)->value('name'));
    }

    public function test_supplier_purchase_and_receipt_run_through_http_with_costed_stock(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $productId = $this->productId($tenantId, 'achat-http-produit');

        $this->actingAs($scenario['manager'])->post('/suppliers', [
            'name' => 'Fournisseur HTTP',
            'code' => 'FOU-HTTP',
            'contact_name' => 'Koffi',
            'email' => 'fournisseur@resto.test',
            'phone' => '+225000000',
            'address' => 'Abidjan',
            'is_active' => true,
        ])->assertSessionHasNoErrors();

        $supplierId = (int) DB::table('suppliers')->where('tenant_id', $tenantId)->where('code', 'FOU-HTTP')->value('id');

        $this->actingAs($scenario['manager'])->put('/suppliers/'.$supplierId, [
            'name' => 'Fournisseur HTTP mis à jour',
            'code' => 'FOU-HTTP',
            'is_active' => true,
        ])->assertSessionHasNoErrors();

        $this->actingAs($scenario['manager'])->post('/purchases/orders', [
            'supplier_id' => $supplierId,
            'establishment_id' => $scenario['plateau']->id,
            'reference' => 'BC-HTTP-0001',
            'currency_code' => 'XOF',
            'items' => [[
                'product_id' => $productId,
                'unit_id' => $this->unitId('PC'),
                'quantity' => 5,
                'unit_price_minor' => 800,
            ]],
        ])->assertSessionHasNoErrors();

        $orderId = (int) DB::table('purchase_orders')->where('tenant_id', $tenantId)->where('reference', 'BC-HTTP-0001')->value('id');
        $orderItemId = (int) DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->value('id');
        $this->assertSame('draft', DB::table('purchase_orders')->where('id', $orderId)->value('status'));

        $this->actingAs($scenario['manager'])->post('/purchases/orders/'.$orderId.'/place')->assertSessionHasNoErrors();
        $this->assertSame('ordered', DB::table('purchase_orders')->where('id', $orderId)->value('status'));

        $this->actingAs($scenario['manager'])->post('/purchases/orders/'.$orderId.'/receive', [
            'reference' => 'BR-HTTP-0001',
            'items' => [[
                'order_item_id' => $orderItemId,
                'product_id' => $productId,
                'unit_id' => $this->unitId('PC'),
                'quantity' => 5,
                'unit_price_minor' => 800,
                'lot_number' => 'LOT-HTTP',
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('received', DB::table('purchase_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(5.0, (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->where('product_id', $productId)->value('quantity'));
        $this->assertSame(800, (int) DB::table('stock_lots')->where('tenant_id', $tenantId)->where('lot_number', 'LOT-HTTP')->value('unit_cost_minor'));
        $this->assertDatabaseHas('purchase_receipts', ['tenant_id' => $tenantId, 'reference' => 'BR-HTTP-0001']);
    }

    public function test_inventory_and_transfer_are_recorded_through_http(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $inventoryProductId = $this->productId($tenantId, 'inventaire-http-produit');

        $this->actingAs($scenario['manager'])->post('/inventories', [
            'establishment_id' => $scenario['plateau']->id,
            'reference' => 'INV-HTTP-0001',
            'notes' => 'Comptage HTTP',
        ])->assertSessionHasNoErrors();

        $sessionId = (int) DB::table('inventory_sessions')->where('tenant_id', $tenantId)->where('reference', 'INV-HTTP-0001')->value('id');

        $this->actingAs($scenario['manager'])->post('/inventories/'.$sessionId.'/count', [
            'product_id' => $inventoryProductId,
            'unit_id' => $this->unitId('PC'),
            'counted_quantity' => 4,
        ])->assertSessionHasNoErrors();
        $this->actingAs($scenario['manager'])->post('/inventories/'.$sessionId.'/mark-counted')->assertSessionHasNoErrors();
        $this->actingAs($scenario['manager'])->post('/inventories/'.$sessionId.'/close')->assertSessionHasNoErrors();

        $this->assertSame('closed', DB::table('inventory_sessions')->where('id', $sessionId)->value('status'));
        $this->assertSame(4.0, (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->where('product_id', $inventoryProductId)->value('quantity'));

        $transferProductId = $this->productId($tenantId, 'transfert-http-produit');
        $this->actingAs($scenario['manager'])->post('/stocks/adjust', [
            'establishment_id' => $scenario['plateau']->id,
            'product_id' => $transferProductId,
            'unit_id' => $this->unitId('PC'),
            'direction' => 'in',
            'quantity' => 4,
            'source_type' => 'manual',
            'source_id' => (int) $scenario['manager']->id,
            'reference' => 'AJU-TRANSFERT-HTTP',
        ])->assertSessionHasNoErrors();

        $this->actingAs($scenario['manager'])->post('/transfers', [
            'from_establishment_id' => $scenario['plateau']->id,
            'to_establishment_id' => $scenario['cocody']->id,
            'reference' => 'TRF-HTTP-0001',
            'items' => [[
                'product_id' => $transferProductId,
                'unit_id' => $this->unitId('PC'),
                'quantity' => 4,
            ]],
        ])->assertSessionHasNoErrors();

        $transferId = (int) DB::table('transfers')->where('tenant_id', $tenantId)->where('reference', 'TRF-HTTP-0001')->value('id');
        $transferItemId = (int) DB::table('transfer_items')->where('transfer_id', $transferId)->value('id');

        $this->actingAs($scenario['manager'])->post('/transfers/'.$transferId.'/ship')->assertSessionHasNoErrors();
        $this->actingAs($scenario['manager'])->post('/transfers/'.$transferId.'/receive', [
            'quantities' => [$transferItemId => 2],
        ])->assertSessionHasNoErrors();

        $this->assertSame('shipped', DB::table('transfers')->where('id', $transferId)->value('status'));
        $this->assertSame(2.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $scenario['cocody']->id)
            ->where('product_id', $transferProductId)
            ->value('quantity'));
    }

    public function test_phase_six_demo_data_can_be_seeded_twice_without_duplication(): void
    {
        config()->set('resto.demo.enabled', true);

        $this->seed(DemoTenantSeeder::class);
        $tenantId = (int) DB::table('tenants')->where('slug', 'le-baobab')->value('id');

        $first = [
            'suppliers' => DB::table('suppliers')->where('tenant_id', $tenantId)->where('code', 'FOU-DEMO')->count(),
            'movements' => DB::table('stock_movements')->where('tenant_id', $tenantId)->count(),
            'orders' => DB::table('purchase_orders')->where('tenant_id', $tenantId)->where('reference', 'BC-DEMO-0001')->count(),
            'receipts' => DB::table('purchase_receipts')->where('tenant_id', $tenantId)->where('reference', 'BR-DEMO-0001')->count(),
            'stock' => (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->sum('quantity'),
        ];

        $this->seed(DemoTenantSeeder::class);

        $second = [
            'suppliers' => DB::table('suppliers')->where('tenant_id', $tenantId)->where('code', 'FOU-DEMO')->count(),
            'movements' => DB::table('stock_movements')->where('tenant_id', $tenantId)->count(),
            'orders' => DB::table('purchase_orders')->where('tenant_id', $tenantId)->where('reference', 'BC-DEMO-0001')->count(),
            'receipts' => DB::table('purchase_receipts')->where('tenant_id', $tenantId)->where('reference', 'BR-DEMO-0001')->count(),
            'stock' => (float) DB::table('stock_levels')->where('tenant_id', $tenantId)->sum('quantity'),
        ];

        $this->assertSame($first, $second);
        $this->assertSame(1, $second['suppliers']);
        $this->assertSame(2, $second['movements']);
        $this->assertSame(1, $second['orders']);
        $this->assertSame(1, $second['receipts']);
    }

    private function productId(int $tenantId, string $slug): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $this->unitId('PC'),
            'name' => 'Produit '.str_replace('-', ' ', $slug),
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
