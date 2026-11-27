<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\OrderService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class OrderServiceTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_creation_freezes_prices_and_records_history(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $result = app(OrderService::class)->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'customer_name' => 'Famille Traoré',
            'table_id' => $scenario['table_ids'][0],
            'assigned_server_id' => $scenario['manager']->id,
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 2,
                'notes' => 'Sans piment',
            ]],
        ]);

        $order = DB::table('orders')->where('id', $result['order_id'])->first();
        $item = DB::table('order_items')->where('order_id', $result['order_id'])->first();

        $this->assertSame('pending', $order->status);
        $this->assertSame(3000, (int) $order->total_minor);
        $this->assertSame('CMD-'.now()->year.'-00001', $order->number);
        $this->assertSame(1500, (int) $item->unit_price_minor);
        $this->assertSame((int) $scenario['unit_id'], (int) $item->unit_id);
        $this->assertSame('Sans piment', $item->notes);
        $this->assertSame(1, DB::table('order_status_history')
            ->where('order_id', $result['order_id'])
            ->where('to_status', 'pending')
            ->count());
        $this->assertSame('awaiting_order', DB::table('dining_tables')
            ->where('id', $scenario['table_ids'][0])
            ->value('status'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.created',
            'tenant_id' => $scenario['tenant']->id,
        ]);
    }

    public function test_send_reserves_stock_and_cancellation_releases_it(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(OrderService::class);

        $result = $service->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][0],
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 2,
            ]],
        ]);

        $service->send(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            (int) $scenario['manager']->id,
        );

        $this->assertSame(2.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('product_id', $scenario['product_id'])
            ->value('reserved_quantity'));
        $this->assertNotNull(DB::table('orders')->where('id', $result['order_id'])->value('stock_reserved_at'));
        $this->assertSame('preparing', DB::table('dining_tables')->where('id', $scenario['table_ids'][0])->value('status'));
        $this->assertSame('sent', DB::table('order_items')->where('order_id', $result['order_id'])->value('status'));
        $this->assertSame('pending', DB::table('kitchen_tickets')->where('order_id', $result['order_id'])->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.reserved']);

        $service->cancel(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            (int) $scenario['manager']->id,
            'Client parti.',
        );

        $this->assertSame(0.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('product_id', $scenario['product_id'])
            ->value('reserved_quantity'));
        $this->assertNull(DB::table('orders')->where('id', $result['order_id'])->value('stock_reserved_at'));
        $this->assertSame('cancelled', DB::table('orders')->where('id', $result['order_id'])->value('status'));
        $this->assertSame('cancelled', DB::table('order_items')->where('order_id', $result['order_id'])->value('status'));
        $this->assertSame('free', DB::table('dining_tables')->where('id', $scenario['table_ids'][0])->value('status'));
        $this->assertNotNull(DB::table('table_assignments')
            ->where('order_id', $result['order_id'])
            ->value('released_at'));
        $this->assertSame(3, DB::table('order_status_history')->where('order_id', $result['order_id'])->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.released']) ;
    }

    public function test_full_transition_flow_updates_items_ticket_and_table(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(OrderService::class);

        $result = $service->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][1],
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
            ]],
        ]);

        foreach (['sent', 'preparing', 'ready', 'awaiting_payment', 'served'] as $status) {
            $service->transition(
                (int) $scenario['tenant']->id,
                (int) $scenario['plateau']->id,
                $result['order_id'],
                $status,
                (int) $scenario['manager']->id,
            );
        }

        $this->assertSame('served', DB::table('orders')->where('id', $result['order_id'])->value('status'));
        $this->assertNotNull(DB::table('orders')->where('id', $result['order_id'])->value('served_at'));
        $this->assertSame('served', DB::table('order_items')->where('order_id', $result['order_id'])->value('status'));
        $this->assertSame('ready', DB::table('kitchen_tickets')->where('order_id', $result['order_id'])->value('status'));
        $this->assertSame('dirty', DB::table('dining_tables')->where('id', $scenario['table_ids'][1])->value('status'));
        $this->assertNull(DB::table('dining_tables')->where('id', $scenario['table_ids'][1])->value('current_order_id'));
        $this->assertSame(6, DB::table('order_status_history')->where('order_id', $result['order_id'])->count());
        $this->assertSame(5, DB::table('audit_logs')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('action', 'order.status_changed')
            ->count());
    }

    public function test_split_creates_one_sale_per_part_with_original_order_item_links(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(OrderService::class);

        $result = $service->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 2],
                ['product_id' => $scenario['second_product_id'], 'quantity' => 1],
            ],
        ]);

        $items = DB::table('order_items')->where('order_id', $result['order_id'])->orderBy('id')->get();
        $dishItemId = (int) $items[0]->id;
        $drinkItemId = (int) $items[1]->id;

        $saleIds = $service->split([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'order_id' => $result['order_id'],
            'created_by' => (int) $scenario['manager']->id,
            'parts' => [
                ['allocations' => [['order_item_id' => $dishItemId, 'quantity' => 1]]],
                ['allocations' => [
                    ['order_item_id' => $dishItemId, 'quantity' => 1],
                    ['order_item_id' => $drinkItemId, 'quantity' => 1],
                ]],
            ],
        ]);

        $this->assertCount(2, $saleIds);
        $this->assertSame(1500, (int) DB::table('sales')->where('id', $saleIds[0])->value('total_minor'));
        $this->assertSame(2100, (int) DB::table('sales')->where('id', $saleIds[1])->value('total_minor'));
        $this->assertSame(
            [$dishItemId, $dishItemId, $drinkItemId],
            DB::table('sale_items')->whereIn('sale_id', $saleIds)->orderBy('id')->pluck('order_item_id')->map('intval')->all(),
        );
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.split',
            'tenant_id' => $scenario['tenant']->id,
        ]);

        $this->expectException(RuntimeException::class);

        $service->split([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'order_id' => $result['order_id'],
            'created_by' => (int) $scenario['manager']->id,
            'parts' => [
                ['allocations' => [['order_item_id' => $dishItemId, 'quantity' => 2]]],
            ],
        ]);
    }

    public function test_server_change_and_item_notes_are_audited_and_locked_after_send(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(OrderService::class);

        $result = $service->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'assigned_server_id' => $scenario['manager']->id,
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
            ]],
        ]);

        $service->changeServer(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            (int) $scenario['cashier']->id,
            (int) $scenario['manager']->id,
        );
        $service->updateItemNotes(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            $result['item_ids'][0],
            'Sans oignon',
            (int) $scenario['manager']->id,
        );

        $this->assertSame((int) $scenario['cashier']->id, (int) DB::table('orders')
            ->where('id', $result['order_id'])
            ->value('assigned_server_id'));
        $this->assertSame('Sans oignon', DB::table('order_items')->where('id', $result['item_ids'][0])->value('notes'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.server_changed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.item_notes_updated']);

        $service->send(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            (int) $scenario['manager']->id,
        );

        $this->expectException(RuntimeException::class);

        $service->updateItemNotes(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            $result['item_ids'][0],
            'Trop tard',
            (int) $scenario['manager']->id,
        );
    }

    public function test_invalid_transition_and_cross_establishment_lookup_are_rejected(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(OrderService::class);

        $result = $service->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
            ]],
        ]);

        try {
            $service->transition(
                (int) $scenario['tenant']->id,
                (int) $scenario['plateau']->id,
                $result['order_id'],
                'served',
                (int) $scenario['manager']->id,
            );
            $this->fail('Une transition « pending → served » devait être refusée.');
        } catch (RuntimeException) {
            $this->assertSame('pending', DB::table('orders')->where('id', $result['order_id'])->value('status'));
        }

        $this->expectException(RuntimeException::class);

        $service->find(
            (int) $scenario['tenant']->id,
            (int) $scenario['cocody']->id,
            $result['order_id'],
        );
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
};
