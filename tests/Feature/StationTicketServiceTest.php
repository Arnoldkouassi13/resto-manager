<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\OrderService;
use App\Support\Service\StationTicketService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class StationTicketServiceTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_sending_an_order_routes_each_product_to_its_station(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $result = $this->createOrderWithBothProducts(app(OrderService::class), $scenario);

        $tickets = DB::table('station_tickets')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('order_id', $result['order_id'])
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $tickets);
        $this->assertSame('new', $tickets[0]->status);
        $this->assertSame((int) $scenario['kitchen_station_id'], (int) $tickets[0]->station_id);
        $this->assertSame('BON-'.now()->year.'-00001', $tickets[0]->number);
        $this->assertSame((int) $scenario['bar_station_id'], (int) $tickets[1]->station_id);
        $this->assertSame('BON-'.now()->year.'-00002', $tickets[1]->number);

        $orderItems = DB::table('order_items')
            ->where('order_id', $result['order_id'])
            ->orderBy('id')
            ->pluck('id')
            ->map('intval')
            ->all();
        $ticketItems = DB::table('station_ticket_items')
            ->whereIn('station_ticket_id', $tickets->pluck('id')->all())
            ->orderBy('id')
            ->pluck('order_item_id')
            ->map('intval')
            ->all();

        $this->assertSame($orderItems, $ticketItems);
        $this->assertDatabaseHas('audit_logs', ['action' => 'station_ticket.created']);
    }

    public function test_kitchen_transitions_update_items_timeline_and_legacy_mirror(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $orders = app(OrderService::class);
        $result = $this->createOrderWithBothProducts($orders, $scenario);
        $ticketService = app(StationTicketService::class);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $ticketId = (int) DB::table('station_tickets')
            ->where('order_id', $result['order_id'])
            ->where('station_id', $scenario['kitchen_station_id'])
            ->value('id');

        $ticketService->transition($tenantId, $establishmentId, $ticketId, 'preparing', 'kitchen', (int) $scenario['manager']->id);
        $this->assertSame('preparing', DB::table('station_tickets')->where('id', $ticketId)->value('status'));
        $this->assertNotNull(DB::table('station_tickets')->where('id', $ticketId)->value('started_at'));
        $this->assertSame('preparing', DB::table('station_ticket_items')->where('station_ticket_id', $ticketId)->value('status'));
        $this->assertSame('preparing', DB::table('kitchen_tickets')->where('order_id', $result['order_id'])->value('status'));

        $ticketService->transition($tenantId, $establishmentId, $ticketId, 'ready', 'kitchen', (int) $scenario['manager']->id);
        $this->assertSame('ready', DB::table('station_tickets')->where('id', $ticketId)->value('status'));
        $this->assertNotNull(DB::table('station_tickets')->where('id', $ticketId)->value('ready_at'));
        $this->assertSame('ready', DB::table('station_ticket_items')->where('station_ticket_id', $ticketId)->value('status'));

        $ticketService->transition($tenantId, $establishmentId, $ticketId, 'handed', 'kitchen', (int) $scenario['manager']->id);
        $this->assertSame('handed', DB::table('station_tickets')->where('id', $ticketId)->value('status'));
        $this->assertNotNull(DB::table('station_tickets')->where('id', $ticketId)->value('handed_at'));
        $this->assertSame('served', DB::table('station_ticket_items')->where('station_ticket_id', $ticketId)->value('status'));
        $this->assertSame('ready', DB::table('kitchen_tickets')->where('order_id', $result['order_id'])->value('status'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'station_ticket.status_changed',
            'tenant_id' => $tenantId,
        ]);
    }

    public function test_bar_transition_does_not_change_order_or_kitchen_mirror(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $result = $this->createOrderWithBothProducts(app(OrderService::class), $scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $ticketId = (int) DB::table('station_tickets')
            ->where('order_id', $result['order_id'])
            ->where('station_id', $scenario['bar_station_id'])
            ->value('id');

        $service = app(StationTicketService::class);
        $service->transition($tenantId, $establishmentId, $ticketId, 'preparing', 'bar', (int) $scenario['cashier']->id);
        $service->transition($tenantId, $establishmentId, $ticketId, 'ready', 'bar', (int) $scenario['cashier']->id);

        $this->assertSame('ready', DB::table('station_tickets')->where('id', $ticketId)->value('status'));
        $this->assertSame('ready', DB::table('station_ticket_items')->where('station_ticket_id', $ticketId)->value('status'));
        $this->assertSame('sent', DB::table('orders')->where('id', $result['order_id'])->value('status'));
        $this->assertSame('pending', DB::table('kitchen_tickets')->where('order_id', $result['order_id'])->value('status'));
    }

    public function test_board_returns_only_the_requested_station_with_server_elapsed_time(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $result = $this->createOrderWithBothProducts(app(OrderService::class), $scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $ticketId = (int) DB::table('station_tickets')
            ->where('order_id', $result['order_id'])
            ->where('station_id', $scenario['kitchen_station_id'])
            ->value('id');

        DB::table('station_tickets')->where('id', $ticketId)->update([
            'received_at' => now()->subMinutes(4),
            'started_at' => now()->subMinutes(3),
        ]);

        $kitchen = app(StationTicketService::class)->board($tenantId, $establishmentId, 'kitchen');
        $bar = app(StationTicketService::class)->board($tenantId, $establishmentId, 'bar');

        $this->assertCount(1, $kitchen);
        $this->assertCount(1, $bar);
        $this->assertSame($ticketId, $kitchen[0]['id']);
        $this->assertSame('Cuisine test', $kitchen[0]['stationName']);
        $this->assertSame($result['number'], $kitchen[0]['orderNumber']);
        $this->assertGreaterThanOrEqual(240, $kitchen[0]['elapsedSeconds']);
        $this->assertCount(1, $kitchen[0]['items']);
        $this->assertSame('service plat', $kitchen[0]['items'][0]['productName']);
        $this->assertSame('Bar test', $bar[0]['stationName']);
    }

    public function test_invalid_transitions_and_foreign_stations_are_rejected(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $result = $this->createOrderWithBothProducts(app(OrderService::class), $scenario);
        $service = app(StationTicketService::class);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $barTicketId = (int) DB::table('station_tickets')
            ->where('order_id', $result['order_id'])
            ->where('station_id', $scenario['bar_station_id'])
            ->value('id');

        try {
            $service->transition($tenantId, $establishmentId, $barTicketId, 'handed', 'bar');
            $this->fail('Une transition new → handed devait être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Transition de bon impossible', $exception->getMessage());
        }

        try {
            $service->transition($tenantId, $establishmentId, $barTicketId, 'preparing', 'kitchen');
            $this->fail('Un bon du bar ne doit pas être accessible depuis la cuisine.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('introuvable dans ce poste', $exception->getMessage());
        }

        try {
            $service->transition($tenantId, (int) $scenario['cocody']->id, $barTicketId, 'preparing', 'bar');
            $this->fail('Un bon d’un autre établissement devait être refusé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('introuvable dans ce poste', $exception->getMessage());
        }

        $this->assertSame('new', DB::table('station_tickets')->where('id', $barTicketId)->value('status'));

        $this->expectException(InvalidArgumentException::class);
        $service->board($tenantId, $establishmentId, 'other');
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array{order_id: int, number: string}
     */
    private function createOrderWithBothProducts(OrderService $orders, array $scenario): array
    {
        $result = $orders->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][0],
            'assigned_server_id' => $scenario['manager']->id,
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 1, 'notes' => 'Sans piment'],
                ['product_id' => $scenario['second_product_id'], 'quantity' => 2],
            ],
        ]);

        $orders->send(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $result['order_id'],
            (int) $scenario['manager']->id,
        );

        return $result;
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
