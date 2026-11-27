<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Service\DeliveryService;
use App\Support\Service\OrderService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class DeliveryFlowTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_delivery_flow_tracks_the_course_and_closes_the_order(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $driverId = $this->createDriver($scenario);

        $orders = app(OrderService::class);
        $order = $orders->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'currency_code' => 'XOF',
            'channel' => 'delivery',
            'customer_name' => 'Famille Traoré',
            'items' => [['product_id' => (int) $scenario['product_id'], 'quantity' => 2]],
        ]);

        foreach (['sent', 'preparing', 'ready'] as $status) {
            $orders->transition($tenantId, $establishmentId, $order['order_id'], $status, $userId);
        }

        $deliveries = app(DeliveryService::class);
        $created = $deliveries->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'order_id' => $order['order_id'],
            'zone_id' => (int) $scenario['zone_id'],
            'address' => 'Cocody, près du carrefour',
            'customer_name' => 'Famille Traoré',
            'customer_phone' => '+225 01 02 03 04',
            'notes' => 'Appeler en arrivant',
        ]);

        $delivery = DB::table('deliveries')->where('id', $created['delivery_id'])->first();

        $this->assertSame('to_assign', $delivery->status);
        $this->assertSame(3000, (int) $delivery->total_minor);
        $this->assertSame(3000, (int) $delivery->amount_to_remit_minor);
        $this->assertSame('CMD-'.now()->year.'-00001', $order['number']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'delivery.created',
            'tenant_id' => $tenantId,
        ]);

        $deliveries->assignDriver($tenantId, $establishmentId, $created['delivery_id'], $driverId, $userId);
        $this->assertSame('assigned', DB::table('deliveries')->where('id', $created['delivery_id'])->value('status'));

        foreach (['picked_up', 'on_the_way', 'delivered'] as $status) {
            $deliveries->transition($tenantId, $establishmentId, $created['delivery_id'], $status, $userId);
        }

        $this->assertSame('delivered', DB::table('deliveries')->where('id', $created['delivery_id'])->value('status'));
        $this->assertNotNull(DB::table('deliveries')->where('id', $created['delivery_id'])->value('delivered_at'));
        $this->assertSame('served', DB::table('orders')->where('id', $order['order_id'])->value('status'));
        $this->assertSame(5, DB::table('delivery_status_history')->where('delivery_id', $created['delivery_id'])->count());
        $this->assertSame(3, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'delivery.status_changed')
            ->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'delivery.driver_assigned']);
    }

    public function test_delivery_cancellation_cancels_the_order_and_releases_stock(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $orders = app(OrderService::class);
        $order = $orders->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'currency_code' => 'XOF',
            'channel' => 'delivery',
            'items' => [['product_id' => (int) $scenario['product_id'], 'quantity' => 2]],
        ]);
        $orders->send($tenantId, $establishmentId, $order['order_id'], $userId);

        $deliveries = app(DeliveryService::class);
        $created = $deliveries->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'order_id' => $order['order_id'],
            'address' => 'Abidjan',
        ]);

        $deliveries->cancel($tenantId, $establishmentId, $created['delivery_id'], $userId, 'Client injoignable');

        $this->assertSame('cancelled', DB::table('deliveries')->where('id', $created['delivery_id'])->value('status'));
        $this->assertNotNull(DB::table('deliveries')->where('id', $created['delivery_id'])->value('cancelled_at'));
        $this->assertSame('cancelled', DB::table('orders')->where('id', $order['order_id'])->value('status'));
        $this->assertSame(0.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $scenario['product_id'])
            ->value('reserved_quantity'));
        $this->assertSame(2, DB::table('delivery_status_history')->where('delivery_id', $created['delivery_id'])->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'delivery.cancelled', 'tenant_id' => $tenantId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.released', 'tenant_id' => $tenantId]);
    }

    public function test_invalid_transition_duplicate_delivery_and_cross_scope_are_rejected(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $orders = app(OrderService::class);
        $order = $orders->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'currency_code' => 'XOF',
            'channel' => 'delivery',
            'items' => [['product_id' => (int) $scenario['product_id'], 'quantity' => 1]],
        ]);

        $deliveries = app(DeliveryService::class);
        $payload = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'order_id' => $order['order_id'],
            'address' => 'Yopougon',
        ];
        $created = $deliveries->create($payload);

        try {
            $deliveries->transition($tenantId, $establishmentId, $created['delivery_id'], 'delivered', $userId);
            $this->fail('Une transition « to_assign → delivered » devait être refusée.');
        } catch (RuntimeException) {
            $this->assertSame('to_assign', DB::table('deliveries')->where('id', $created['delivery_id'])->value('status'));
        }

        try {
            $deliveries->create($payload);
            $this->fail('Une seconde livraison pour la même commande devait être refusée.');
        } catch (RuntimeException) {
            $this->assertSame(1, DB::table('deliveries')->where('order_id', $order['order_id'])->count());
        }

        $foreignOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'number' => 'CMD-LIV-ETRANGER',
            'channel' => 'delivery',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);

        $deliveries->create($payload + [
            'order_id' => $foreignOrderId,
        ]);
    }

    public function test_manager_can_follow_deliveries_through_http_and_cross_tenant_delivery_is_hidden(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $driverId = $this->createDriver($scenario);
        $orderId = $this->createDeliveryOrder($scenario, 'CMD-LIV-HTTP', $establishmentId);
        $foreignDeliveryId = $this->createForeignDelivery($scenario);

        $this->actingAs($scenario['manager'])->get('/deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Deliveries/Index')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->where('currencyCode', 'XOF')
                ->has('deliveries', 0)
                ->has('availableOrders', 1)
                ->has('zones', 1)
                ->has('drivers', 1));

        $this->actingAs($scenario['manager'])->post('/deliveries', [
            'order_id' => $orderId,
            'zone_id' => (int) $scenario['zone_id'],
            'driver_employee_id' => $driverId,
            'customer_name' => 'Awa Diallo',
            'customer_phone' => '+225 05 06 07 08',
            'address' => 'Marcory, zone 4',
            'notes' => 'Porte bleue',
        ])->assertSessionHasNoErrors();

        $deliveryId = (int) DB::table('deliveries')->where('tenant_id', $tenantId)->orderByDesc('id')->value('id');

        $this->assertSame('assigned', DB::table('deliveries')->where('id', $deliveryId)->value('status'));
        $this->assertSame(1500, (int) DB::table('deliveries')->where('id', $deliveryId)->value('amount_to_remit_minor'));

        $this->actingAs($scenario['manager'])->post('/deliveries/'.$deliveryId.'/status', [
            'status' => 'picked_up',
        ])->assertSessionHasNoErrors();

        $this->assertSame('picked_up', DB::table('deliveries')->where('id', $deliveryId)->value('status'));

        $this->actingAs($scenario['manager'])->get('/deliveries')
            ->assertInertia(fn (Assert $page) => $page->has('deliveries', 1)->has('deliveries.0.history', 2));

        $this->actingAs($scenario['manager'])->post('/deliveries/'.$foreignDeliveryId.'/status', [
            'status' => 'picked_up',
        ])->assertNotFound();
        $this->actingAs($scenario['manager'])->post('/deliveries/'.$foreignDeliveryId.'/cancel', [
            'reason' => 'Intrusion',
        ])->assertNotFound();

        $this->assertSame('to_assign', DB::table('deliveries')->where('id', $foreignDeliveryId)->value('status'));
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'delivery.status_changed')
            ->count());
    }

    public function test_delivery_creation_rejects_foreign_or_non_delivery_orders(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $now = now();

        $dineInOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['plateau']->id,
            'number' => 'CMD-LIV-SUR-PLACE',
            'channel' => 'dine_in',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $foreignOrderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'number' => 'CMD-LIV-AWA',
            'channel' => 'delivery',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($scenario['manager'])->post('/deliveries', [
            'order_id' => $dineInOrderId,
            'address' => 'Abidjan',
        ])->assertSessionHasErrors(['order_id']);

        $this->actingAs($scenario['manager'])->post('/deliveries', [
            'order_id' => $foreignOrderId,
            'address' => 'Abidjan',
        ])->assertSessionHasErrors(['order_id']);

        $this->assertSame(0, DB::table('deliveries')
            ->where('tenant_id', $tenantId)
            ->count());
    }

    public function test_viewer_without_manage_permission_cannot_create_a_delivery(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;

        $viewer = User::query()->create([
            'name' => 'Cuisinier lecture seule',
            'email' => 'chef@resto.test',
            'password' => Hash::make('Demo1234!'),
            'status' => UserStatus::Active->value,
        ]);

        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $viewer->id,
            'status' => MembershipStatus::Active->value,
            'is_owner' => false,
            'joined_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_establishment_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $viewer->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'role_id' => (int) $scenario['roles']['chef']->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = $this->createDeliveryOrder($scenario, 'CMD-LIV-LECTURE', (int) $scenario['plateau']->id);

        $this->actingAs($viewer)->get('/deliveries')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Deliveries/Index')
                ->where('can.view', true)
                ->where('can.manage', false));

        $this->actingAs($viewer)->post('/deliveries', [
            'order_id' => $orderId,
            'address' => 'Abidjan',
        ])->assertForbidden();

        $this->assertSame(0, DB::table('deliveries')->where('tenant_id', $tenantId)->count());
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
    private function createDriver(array $scenario): int
    {
        return (int) DB::table('employees')->insertGetId([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'user_id' => null,
            'employee_number' => 'EMP-LIV-1',
            'name' => 'Livreur Test',
            'position' => 'Livreur',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function createDeliveryOrder(array $scenario, string $number, int $establishmentId): int
    {
        $now = now();

        return (int) DB::table('orders')->insertGetId([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => $establishmentId,
            'number' => $number,
            'channel' => 'delivery',
            'status' => 'ready',
            'customer_name' => 'Client test',
            'total_minor' => 1500,
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function createForeignDelivery(array $scenario): int
    {
        $now = now();
        $tenantId = (int) $scenario['otherTenant']->id;
        $establishmentId = (int) $scenario['otherEstablishment']->id;

        $orderId = (int) DB::table('orders')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'CMD-LIV-ETRANGERE',
            'channel' => 'delivery',
            'status' => 'pending',
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('deliveries')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'order_id' => $orderId,
            'number' => 'LIV-ETRANGERE',
            'status' => 'to_assign',
            'address' => 'Abidjan',
            'total_minor' => 1500,
            'amount_to_remit_minor' => 1500,
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
