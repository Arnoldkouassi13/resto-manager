<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\CashSessionService;
use App\Support\Service\OrderService;
use App\Support\Service\SaleCheckoutService;
use App\Support\Stocks\StockReceiptService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class StockReceiptFlowTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_receipt_posts_lots_and_costs_once_and_is_idempotent(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $payload = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'request_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'lines' => [
                [
                    'product_id' => $scenario['product_id'],
                    'unit_id' => $scenario['unit_id'],
                    'quantity' => 4,
                    'unit_cost_minor' => 750,
                    'lot_number' => 'LOT-R1',
                    'expiry_date' => now()->addDays(30)->toDateString(),
                ],
                [
                    'product_id' => $scenario['second_product_id'],
                    'unit_id' => $scenario['unit_id'],
                    'quantity' => 2,
                    'unit_cost_minor' => 900,
                    'lot_number' => 'LOT-R2',
                    'expiry_date' => null,
                ],
            ],
        ];

        /** @var StockReceiptService $receipts */
        $receipts = app(StockReceiptService::class);
        $first = $receipts->store($payload);

        $this->assertFalse($first['replayed']);
        $this->assertStringStartsWith('RCV-', $first['number']);
        $this->assertSame(2, $first['lines']);
        $this->assertSame(6.0, $first['quantity']);
        $this->assertCount(2, $first['movement_ids']);

        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->get()
            ->keyBy(fn ($level) => (int) $level->product_id);

        $this->assertSame(14.0, (float) $levels->get($scenario['product_id'])->quantity);
        $this->assertSame(12.0, (float) $levels->get($scenario['second_product_id'])->quantity);

        $lots = DB::table('stock_lots')
            ->where('tenant_id', $tenantId)
            ->whereIn('lot_number', ['LOT-R1', 'LOT-R2'])
            ->get()
            ->keyBy('lot_number');

        $this->assertSame(4.0, (float) $lots->get('LOT-R1')->quantity);
        $this->assertSame(750, (int) $lots->get('LOT-R1')->unit_cost_minor);
        $this->assertNotNull($lots->get('LOT-R1')->expiry_date);
        $this->assertSame(2.0, (float) $lots->get('LOT-R2')->quantity);
        $this->assertSame(900, (int) $lots->get('LOT-R2')->unit_cost_minor);

        $document = DB::table('documents')->where('id', $first['id'])->first();
        $metadata = json_decode((string) $document->metadata, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('reception', $document->type);
        $this->assertSame('goods_receipt', $document->source_type);
        $this->assertSame($payload['request_id'], $metadata['request_id']);
        $this->assertSame(2, count($metadata['lines']));

        $audit = DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'stock.receipt_recorded')
            ->first();

        $this->assertNotNull($audit);
        $auditMetadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($payload['request_id'], $auditMetadata['request_id']);

        $replay = $receipts->store($payload);

        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['number'], $replay['number']);
        $this->assertSame($first['movement_ids'], $replay['movement_ids']);
        $this->assertSame(14.0, (float) DB::table('stock_levels')
            ->where('product_id', $scenario['product_id'])
            ->value('quantity'));
        $this->assertSame(2, DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'goods_receipt')
            ->count());
        $this->assertSame(1, DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('type', 'reception')
            ->count());
    }

    public function test_http_flow_exposes_receipts_and_enforces_permissions_and_boundaries(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $payload = [
            'request_id' => (string) Str::uuid(),
            'lines' => [
                [
                    'product_id' => $scenario['product_id'],
                    'unit_id' => $scenario['unit_id'],
                    'quantity' => 3,
                    'unit_cost_minor' => 650,
                    'lot_number' => 'LOT-HTTP',
                    'expiry_date' => null,
                ],
            ],
        ];

        $this->actingAs($scenario['manager'])->post('/stocks/receipts', $payload)->assertRedirect();

        $number = (string) DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('type', 'reception')
            ->value('number');

        $this->assertSame(1, DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'goods_receipt')
            ->count());
        $this->assertSame(13.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $scenario['product_id'])
            ->value('quantity'));

        $this->actingAs($scenario['manager'])->get('/stocks/receipts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('StockReceipts/Index')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->has('options.products', 2)
                ->has('receipts', 1)
                ->where('receipts.0.number', $number)
                ->where('receipts.0.lines', 1));

        $this->actingAs($scenario['cashier'])->get('/stocks/receipts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.manage', false));

        $this->actingAs($scenario['cashier'])->post('/stocks/receipts', [
            'request_id' => (string) Str::uuid(),
            'lines' => $payload['lines'],
        ])->assertForbidden();

        $foreignProductId = DB::table('products')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'base_unit_id' => $scenario['unit_id'],
            'name' => 'Produit étranger',
            'slug' => 'produit-etranger-'.Str::lower(Str::random(6)),
            'sku' => 'ETR-'.Str::upper(Str::random(6)),
            'is_service' => false,
            'track_stock' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($scenario['manager'])->post('/stocks/receipts', [
            'request_id' => (string) Str::uuid(),
            'lines' => [[
                'product_id' => $foreignProductId,
                'unit_id' => $scenario['unit_id'],
                'quantity' => 1,
            ]],
        ])->assertSessionHasErrors('lines.0.product_id');

        $this->withSession(['establishment_id' => $scenario['cocody']->id])
            ->actingAs($scenario['owner'])
            ->post('/stocks/receipts', [
                'request_id' => (string) Str::uuid(),
                'establishment_id' => $scenario['plateau']->id,
                'lines' => $payload['lines'],
            ])
            ->assertNotFound();

        $this->assertSame(1, DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'goods_receipt')
            ->count());
    }

    public function test_dashboard_and_orders_show_remaining_stock_and_unavailable_products(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        DB::table('stock_levels')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('product_id', $scenario['second_product_id'])
            ->update(['quantity' => 0, 'reserved_quantity' => 0]);

        $this->actingAs($scenario['manager'])->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('operations.stock_outages', 1)
                ->has('operations.stock_remaining', 2)
                ->where('operations.stock_remaining.0.id', $scenario['second_product_id'])
                ->where('operations.stock_remaining.0.remaining', 0)
                ->where('operations.stock_remaining.0.is_available', false)
                ->where('operations.stock_remaining.1.id', $scenario['product_id'])
                ->where('operations.stock_remaining.1.remaining', 10)
                ->where('operations.stock_remaining.1.is_available', true)
                ->where('can.manage_stocks', true));

        $this->actingAs($scenario['manager'])->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('products.0.id', $scenario['second_product_id'])
                ->where('products.0.is_available', false)
                ->where('products.0.remaining', 0)
                ->where('products.1.id', $scenario['product_id'])
                ->where('products.1.is_available', true));

        $this->actingAs($scenario['manager'])->post('/orders', [
            'channel' => 'dine_in',
            'items' => [[
                'product_id' => $scenario['second_product_id'],
                'quantity' => 1,
            ]],
        ])->assertSessionHasErrors('order');

        $this->assertSame(0, DB::table('orders')
            ->where('tenant_id', $scenario['tenant']->id)
            ->count());
    }

    public function test_validated_sale_consumes_received_stock_and_dashboard_reflects_it(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $this->openSession($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        /** @var StockReceiptService $receipts */
        $receipts = app(StockReceiptService::class);
        $receipts->store([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'request_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'lines' => [[
                'product_id' => $scenario['product_id'],
                'unit_id' => $scenario['unit_id'],
                'quantity' => 4,
                'unit_cost_minor' => 700,
                'lot_number' => 'LOT-SALE',
                'expiry_date' => null,
            ]],
        ]);

        $this->assertSame(14.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $scenario['product_id'])
            ->value('quantity'));

        $orders = app(OrderService::class);
        $order = $orders->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][0],
            'assigned_server_id' => $userId,
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 2,
            ]],
        ]);
        $orders->send($tenantId, $establishmentId, $order['order_id'], $userId);

        $orderItemId = (int) DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order['order_id'])
            ->value('id');

        $saleId = $this->createSale($scenario, [[
            'product_id' => $scenario['product_id'],
            'quantity' => 2,
            'unit_price_minor' => 1500,
            'total_minor' => 3000,
            'order_item_id' => $orderItemId,
        ]], $order['order_id'], 'VTE-STK-END');

        /** @var SaleCheckoutService $checkout */
        $checkout = app(SaleCheckoutService::class);
        $summary = $checkout->validate(
            $tenantId,
            $establishmentId,
            $saleId,
            $userId,
            ['payments' => [['method' => 'cash', 'amount_minor' => 3000]]],
            false,
        );

        $this->assertSame('validated', $summary['status']);
        $this->assertSame(12.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $scenario['product_id'])
            ->value('quantity'));

        $this->actingAs($scenario['manager'])->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('operations.stock_remaining.1.id', $scenario['product_id'])
                ->where('operations.stock_remaining.1.remaining', 12)
                ->where('operations.stock_remaining.1.is_available', true));
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function activateContext(array $scenario): void
    {
        $context = app(TenantContext::class);
        $context->setTenant($scenario['tenant']);
        $context->setEstablishment($scenario['plateau']);
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function openSession(array $scenario, int $openingBalanceMinor = 1000): object
    {
        $service = app(CashSessionService::class);
        $service->open(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $scenario['manager']->id,
            $openingBalanceMinor,
            'XOF',
        );

        return $service->requireOpen(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
        );
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function createSale(
        array $scenario,
        array $lines,
        int $orderId,
        string $number,
    ): int {
        $tenantId = (int) $scenario['tenant']->id;
        $now = now();
        $subtotalMinor = array_sum(array_column($lines, 'total_minor'));

        $saleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $scenario['plateau']->id,
            'order_id' => $orderId,
            'number' => $number,
            'status' => 'draft',
            'currency_code' => 'XOF',
            'exchange_rate' => 1,
            'subtotal_minor' => $subtotalMinor,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => $subtotalMinor,
            'idempotency_key' => 'test:sale:'.$number,
            'created_by' => $scenario['manager']->id,
            'validated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($lines as $line) {
            DB::table('sale_items')->insert([
                'tenant_id' => $tenantId,
                'sale_id' => $saleId,
                'product_id' => $line['product_id'],
                'order_item_id' => $line['order_item_id'] ?? null,
                'recipe_version_id' => null,
                'recipe_snapshot_id' => null,
                'product_name' => (string) DB::table('products')->where('id', $line['product_id'])->value('name'),
                'quantity' => $line['quantity'],
                'unit_price_minor' => $line['unit_price_minor'],
                'tax_rate' => null,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => $line['total_minor'],
                'currency_code' => 'XOF',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $saleId;
    }
}
