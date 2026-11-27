<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Tenancy\TenantContext;
use Database\Seeders\DemoTenantSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseSevenHttpTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_open_service_screens_with_scoped_payloads(): void
    {
        $scenario = $this->buildServiceScenario();
        $user = $scenario['manager'];

        $this->actingAs($user)->get('/tables')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tables/Index')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->has('zones', 1)
                ->has('zones.0.tables', 3));

        $this->actingAs($user)->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->where('can.createSale', true)
                ->where('currencyCode', 'XOF')
                ->has('orders', 0)
                ->has('products', 2)
                ->has('zones', 1));
    }

    public function test_cashier_can_view_service_screens_but_cannot_manage_tables(): void
    {
        $scenario = $this->buildServiceScenario();
        $user = $scenario['cashier'];

        $this->actingAs($user)->get('/tables')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tables/Index')
                ->where('can.view', true)
                ->where('can.manage', false));

        $this->actingAs($user)->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->where('can.createSale', true));

        $this->actingAs($user)->post('/tables/zones', [
            'name' => 'Zone interdite',
        ])->assertForbidden();

        $this->assertSame(0, DB::table('service_zones')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('slug', 'zone-interdite')
            ->count());
    }

    public function test_order_creation_send_and_split_run_through_http_with_audit(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $user = $scenario['manager'];

        $this->actingAs($user)->post('/orders', [
            'channel' => 'dine_in',
            'customer_name' => 'Famille Traoré',
            'table_id' => (int) $scenario['table_ids'][0],
            'assigned_server_id' => (int) $scenario['manager']->id,
            'items' => [
                ['product_id' => (int) $scenario['product_id'], 'quantity' => 1, 'notes' => 'Sans piment'],
                ['product_id' => (int) $scenario['second_product_id'], 'quantity' => 2],
            ],
        ])->assertSessionHasNoErrors();

        $orderId = (int) DB::table('orders')->where('tenant_id', $tenantId)->orderByDesc('id')->value('id');
        $items = DB::table('order_items')->where('order_id', $orderId)->orderBy('id')->pluck('id')->map('intval')->all();

        $this->assertSame('pending', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame('awaiting_order', DB::table('dining_tables')
            ->where('id', $scenario['table_ids'][0])
            ->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.created']);

        $this->actingAs($user)->post('/orders/'.$orderId.'/send')
            ->assertSessionHasNoErrors();

        $this->assertSame('sent', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertNotNull(DB::table('orders')->where('id', $orderId)->value('stock_reserved_at'));
        $this->assertSame('pending', DB::table('kitchen_tickets')->where('order_id', $orderId)->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.status_changed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.reserved']);

        $this->actingAs($user)->post('/orders/'.$orderId.'/split', [
            'parts' => [
                ['allocations' => [['order_item_id' => $items[0], 'quantity' => 1]]],
                ['allocations' => [['order_item_id' => $items[1], 'quantity' => 2]]],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, DB::table('sales')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count());
        $this->assertSame('draft', DB::table('sales')->where('order_id', $orderId)->value('status'));
        $this->assertSame(
            $items,
            DB::table('sale_items')->where('tenant_id', $tenantId)->orderBy('id')->pluck('order_item_id')->map('intval')->all(),
        );
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.split']);
    }

    public function test_foreign_orders_cannot_be_changed_through_http(): void
    {
        $scenario = $this->buildServiceScenario();
        $now = now();
        $tenantId = (int) $scenario['tenant']->id;

        $ownOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['plateau']->id,
            'number' => 'CMD-HTTP-PROPRE',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherEstablishmentOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['cocody']->id,
            'number' => 'CMD-HTTP-COCODY',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherTenantOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => (int) $scenario['otherTenant']->id,
            'establishment_id' => (int) $scenario['otherEstablishment']->id,
            'number' => 'CMD-HTTP-AWA',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = $scenario['manager'];

        $this->actingAs($user)->post('/orders/'.$otherEstablishmentOrderId.'/send')->assertNotFound();
        $this->actingAs($user)->post('/orders/'.$otherTenantOrderId.'/send')->assertNotFound();
        $this->actingAs($user)->post('/orders/'.$otherTenantOrderId.'/cancel', ['reason' => 'Intrusion'])->assertNotFound();

        $this->assertSame('pending', DB::table('orders')->where('id', $otherEstablishmentOrderId)->value('status'));
        $this->assertSame('pending', DB::table('orders')->where('id', $otherTenantOrderId)->value('status'));
        $this->assertSame('pending', DB::table('orders')->where('id', $ownOrderId)->value('status'));
        $this->assertSame(0, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'order.status_changed')
            ->count());
    }

    public function test_table_mutations_are_audited_and_cross_establishment_tables_return_not_found(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $user = $scenario['manager'];
        $now = now();

        $this->actingAs($user)->post('/tables/zones', [
            'name' => 'Terrasse HTTP',
            'slug' => 'terrasse-http',
            'sort_order' => 20,
        ])->assertSessionHasNoErrors();

        foreach (['T20', 'T21'] as $code) {
            $this->actingAs($user)->post('/tables', [
                'zone_id' => (int) $scenario['zone_id'],
                'name' => 'Table '.$code,
                'code' => $code,
                'capacity' => 4,
            ])->assertSessionHasNoErrors();
        }

        $firstTableId = (int) DB::table('dining_tables')->where('tenant_id', $tenantId)->where('code', 'T20')->value('id');
        $targetTableId = (int) DB::table('dining_tables')->where('tenant_id', $tenantId)->where('code', 'T21')->value('id');

        $this->actingAs($user)->post('/orders', [
            'channel' => 'dine_in',
            'table_id' => $firstTableId,
            'items' => [['product_id' => (int) $scenario['product_id'], 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $orderId = (int) DB::table('orders')->where('tenant_id', $tenantId)->orderByDesc('id')->value('id');

        $this->actingAs($user)->post('/tables/move', [
            'order_id' => $orderId,
            'table_id' => $targetTableId,
        ])->assertSessionHasNoErrors();

        $this->assertSame($orderId, (int) DB::table('dining_tables')->where('id', $targetTableId)->value('current_order_id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.moved']);

        $this->actingAs($user)->post('/tables/groups', [
            'name' => 'Groupe HTTP',
            'table_ids' => [$firstTableId, $targetTableId],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('table_groups')
            ->where('tenant_id', $tenantId)
            ->where('name', 'Groupe HTTP')
            ->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.grouped']);

        DB::table('dining_tables')->where('id', $firstTableId)->update(['status' => 'dirty', 'updated_at' => $now]);
        $this->actingAs($user)->post('/tables/'.$firstTableId.'/start-cleaning')->assertSessionHasNoErrors();
        $this->assertSame('cleaning', DB::table('dining_tables')->where('id', $firstTableId)->value('status'));
        $this->actingAs($user)->post('/tables/'.$firstTableId.'/finish-cleaning')->assertSessionHasNoErrors();
        $this->assertSame('free', DB::table('dining_tables')->where('id', $firstTableId)->value('status'));

        $cocodyZoneId = (int) DB::table('service_zones')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['cocody']->id,
            'name' => 'Zone Cocody',
            'slug' => 'zone-cocody',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $foreignTableId = (int) DB::table('dining_tables')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['cocody']->id,
            'zone_id' => $cocodyZoneId,
            'name' => 'Table Cocody',
            'code' => 'T-COC',
            'status' => 'dirty',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($user)->post('/tables/'.$foreignTableId.'/start-cleaning')->assertNotFound();
        $this->assertSame('dirty', DB::table('dining_tables')->where('id', $foreignTableId)->value('status'));
    }

    public function test_order_notes_and_status_validation_errors_are_reported(): void
    {
        $scenario = $this->buildServiceScenario();
        $user = $scenario['manager'];

        $this->actingAs($user)->post('/orders', [
            'channel' => 'takeaway',
            'items' => [['product_id' => (int) $scenario['product_id'], 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        $orderId = (int) DB::table('orders')->orderByDesc('id')->value('id');
        $itemId = (int) DB::table('order_items')->where('order_id', $orderId)->value('id');

        $this->actingAs($user)->post('/orders/'.$orderId.'/status', [
            'status' => 'served',
        ])->assertSessionHasErrors(['status']);

        $this->actingAs($user)->post('/orders/'.$orderId.'/items/'.$itemId.'/notes', [
            'notes' => 'Sans coriandre',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Sans coriandre', DB::table('order_items')->where('id', $itemId)->value('notes'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.item_notes_updated']);
    }

    public function test_phase_seven_demo_data_can_be_seeded_twice_without_duplication(): void
    {
        config()->set('resto.demo.enabled', true);

        $this->seed(DemoTenantSeeder::class);
        $tenantId = (int) DB::table('tenants')->where('slug', 'le-baobab')->value('id');
        $orderId = (int) DB::table('orders')->where('tenant_id', $tenantId)->where('number', 'CMD-DEMO-0001')->value('id');

        $first = [
            'zones' => DB::table('service_zones')->where('tenant_id', $tenantId)->count(),
            'tables' => DB::table('dining_tables')->where('tenant_id', $tenantId)->count(),
            'groups' => DB::table('table_groups')->where('tenant_id', $tenantId)->count(),
            'orders' => DB::table('orders')->where('tenant_id', $tenantId)->where('number', 'CMD-DEMO-0001')->count(),
            'items' => DB::table('order_items')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'history' => DB::table('order_status_history')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'assignments' => DB::table('table_assignments')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'tickets' => DB::table('kitchen_tickets')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
        ];

        $this->seed(DemoTenantSeeder::class);

        $second = [
            'zones' => DB::table('service_zones')->where('tenant_id', $tenantId)->count(),
            'tables' => DB::table('dining_tables')->where('tenant_id', $tenantId)->count(),
            'groups' => DB::table('table_groups')->where('tenant_id', $tenantId)->count(),
            'orders' => DB::table('orders')->where('tenant_id', $tenantId)->where('number', 'CMD-DEMO-0001')->count(),
            'items' => DB::table('order_items')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'history' => DB::table('order_status_history')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'assignments' => DB::table('table_assignments')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
            'tickets' => DB::table('kitchen_tickets')->where('tenant_id', $tenantId)->where('order_id', $orderId)->count(),
        ];

        $this->assertSame($first, $second);
        $this->assertSame(2, $second['zones']);
        $this->assertSame(6, $second['tables']);
        $this->assertSame(1, $second['groups']);
        $this->assertSame(1, $second['orders']);
        $this->assertSame(2, $second['items']);
        $this->assertSame(3, $second['history']);
        $this->assertSame(2, $second['assignments']);
        $this->assertSame(1, $second['tickets']);
        $this->assertSame('preparing', DB::table('orders')->where('id', $orderId)->value('status'));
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
}
