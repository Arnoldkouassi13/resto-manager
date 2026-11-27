<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseEightHttpTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_open_kitchen_and_bar_boards_with_scoped_tickets(): void
    {
        $scenario = $this->buildServiceScenario();
        $orderId = $this->createAndSendOrder($scenario);
        $user = $scenario['manager'];

        $this->actingAs($user)->get('/kitchen')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Preparation/Index')
                ->where('kind', 'kitchen')
                ->where('can.manage', true)
                ->has('tickets', 1)
                ->where('tickets.0.status', 'new')
                ->where('tickets.0.stationName', 'Cuisine test')
                ->has('tickets.0.items', 1));

        $this->actingAs($user)->get('/bar')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Preparation/Index')
                ->where('kind', 'bar')
                ->where('can.manage', true)
                ->has('tickets', 1)
                ->where('tickets.0.status', 'new')
                ->where('tickets.0.stationName', 'Bar test'));

        $this->actingAs($user)->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->has('orders', 1)
                ->where('tickets.'.$orderId.'.0.stationKind', 'kitchen'));
    }

    public function test_kitchen_and_bar_transitions_run_through_http_with_audit(): void
    {
        $scenario = $this->buildServiceScenario();
        $orderId = $this->createAndSendOrder($scenario);
        $user = $scenario['manager'];

        $kitchenTicketId = (int) DB::table('station_tickets')
            ->where('order_id', $orderId)
            ->where('station_id', $scenario['kitchen_station_id'])
            ->value('id');
        $barTicketId = (int) DB::table('station_tickets')
            ->where('order_id', $orderId)
            ->where('station_id', $scenario['bar_station_id'])
            ->value('id');

        $this->actingAs($user)->post('/kitchen/tickets/'.$kitchenTicketId.'/status', ['status' => 'preparing'])
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/bar/tickets/'.$barTicketId.'/status', ['status' => 'preparing'])
            ->assertSessionHasNoErrors();

        $this->assertSame('preparing', DB::table('station_tickets')->where('id', $kitchenTicketId)->value('status'));
        $this->assertSame('preparing', DB::table('station_tickets')->where('id', $barTicketId)->value('status'));
        $this->assertSame('sent', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame(2, DB::table('audit_logs')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('action', 'station_ticket.status_changed')
            ->count());
    }

    public function test_cashier_cannot_open_preparation_boards_or_change_tickets(): void
    {
        $scenario = $this->buildServiceScenario();
        $orderId = $this->createAndSendOrder($scenario);
        $ticketId = (int) DB::table('station_tickets')->where('order_id', $orderId)->value('id');

        $this->actingAs($scenario['cashier'])->get('/kitchen')->assertForbidden();
        $this->actingAs($scenario['cashier'])->get('/bar')->assertForbidden();
        $this->actingAs($scenario['cashier'])->post('/kitchen/tickets/'.$ticketId.'/status', ['status' => 'preparing'])
            ->assertForbidden();
        $this->actingAs($scenario['cashier'])->post('/bar/tickets/'.$ticketId.'/status', ['status' => 'preparing'])
            ->assertForbidden();

        $this->assertSame('new', DB::table('station_tickets')->where('id', $ticketId)->value('status'));
    }

    public function test_foreign_tickets_return_not_found(): void
    {
        $scenario = $this->buildServiceScenario();
        $now = now();

        $otherEstablishmentStationId = (int) DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['cocody']->id,
            'code' => 'KITCHEN-COCODY',
            'name' => 'Cuisine Cocody',
            'kind' => 'kitchen',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherEstablishmentOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['cocody']->id,
            'number' => 'CMD-PHASE-8-COCODY',
            'status' => 'sent',
            'channel' => 'dine_in',
            'currency_code' => 'XOF',
            'created_by' => $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $foreignTicketId = $this->insertTicket(
            (int) $scenario['tenant']->id,
            $otherEstablishmentOrderId,
            $otherEstablishmentStationId,
            'BON-PHASE-8-COCODY',
        );

        $otherTenantStationId = (int) DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'code' => 'BAR-AWA',
            'name' => 'Bar Awa',
            'kind' => 'bar',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherTenantOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'number' => 'CMD-PHASE-8-AWA',
            'status' => 'sent',
            'channel' => 'dine_in',
            'currency_code' => 'XOF',
            'created_by' => $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherTenantTicketId = $this->insertTicket(
            (int) $scenario['otherTenant']->id,
            $otherTenantOrderId,
            $otherTenantStationId,
            'BON-PHASE-8-AWA',
        );

        $user = $scenario['manager'];

        $this->actingAs($user)->post('/kitchen/tickets/'.$foreignTicketId.'/status', ['status' => 'preparing'])
            ->assertNotFound();
        $this->actingAs($user)->post('/bar/tickets/'.$otherTenantTicketId.'/status', ['status' => 'preparing'])
            ->assertNotFound();

        $this->assertSame('new', DB::table('station_tickets')->where('id', $foreignTicketId)->value('status'));
        $this->assertSame('new', DB::table('station_tickets')->where('id', $otherTenantTicketId)->value('status'));
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function createAndSendOrder(array $scenario): int
    {
        $this->actingAs($scenario['manager'])->post('/orders', [
            'channel' => 'dine_in',
            'table_id' => $scenario['table_ids'][0],
            'assigned_server_id' => $scenario['manager']->id,
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 1],
                ['product_id' => $scenario['second_product_id'], 'quantity' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $orderId = (int) DB::table('orders')
            ->where('tenant_id', $scenario['tenant']->id)
            ->orderByDesc('id')
            ->value('id');

        $this->actingAs($scenario['manager'])->post('/orders/'.$orderId.'/send')
            ->assertSessionHasNoErrors();

        return $orderId;
    }

    private function insertTicket(int $tenantId, int $orderId, int $stationId, string $number): int
    {
        return (int) DB::table('station_tickets')->insertGetId([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'station_id' => $stationId,
            'number' => $number,
            'status' => 'new',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
