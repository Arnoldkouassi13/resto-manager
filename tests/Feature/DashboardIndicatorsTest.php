<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class DashboardIndicatorsTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    public function test_dashboard_shows_real_table_ticket_stock_and_notification_indicators(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->createOperationalFixtures($scenario);

        $this->actingAs($scenario['manager'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('operations.tables.total', 2)
                ->where('operations.tables.free', 1)
                ->where('operations.tables.occupied', 1)
                ->where('operations.open_tickets', 1)
                ->where('operations.stock_outages', 1)
                ->where('unreadNotifications', 1)
                ->has('notifications', 1)
                ->where('notifications.0.title', 'Alerte test')
                ->where('can.view_settings', true)
                ->where('can.manage_printers', true)
                ->where('can.view_notifications', true)
                ->where('stats.roles', 9));
    }

    public function test_a_notification_can_only_be_marked_as_read_by_its_owner_in_the_active_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $fixtures = $this->createOperationalFixtures($scenario);

        $this->actingAs($scenario['manager'])
            ->post('/notifications/'.$fixtures['notification'].'/read')
            ->assertRedirect();

        $this->assertNotNull(DB::table('notifications')
            ->where('id', $fixtures['notification'])
            ->value('read_at'));
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'notification.read')
            ->where('tenant_id', $scenario['tenant']->id)
            ->count());

        $this->actingAs($scenario['manager'])
            ->post('/notifications/'.$fixtures['foreignNotification'].'/read')
            ->assertNotFound();

        $this->assertNull(DB::table('notifications')
            ->where('id', $fixtures['foreignNotification'])
            ->value('read_at'));
    }

    public function test_cashier_sees_notifications_without_management_links(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $fixtures = $this->createOperationalFixtures($scenario);

        $notification = DB::table('notifications')
            ->where('id', $fixtures['notification'])
            ->first(['dedupe_key']);

        $segments = explode(':', (string) $notification->dedupe_key);
        $dedupeKey = implode(':', array_slice($segments, 0, 3)).':'.$scenario['cashier']->id;

        DB::table('notifications')
            ->where('id', $fixtures['notification'])
            ->update([
                'user_id' => $scenario['cashier']->id,
                'dedupe_key' => $dedupeKey,
            ]);

        $this->actingAs($scenario['cashier'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('unreadNotifications', 1)
                ->has('notifications', 1)
                ->where('can.view_settings', false)
                ->where('can.manage_printers', false)
                ->where('can.view_notifications', true));
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array{notification: int, foreignNotification: int}
     */
    private function createOperationalFixtures(array $scenario): array
    {
        $now = now();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $zoneId = DB::table('service_zones')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'name' => 'Salle principale',
            'slug' => 'salle-principale',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([['T01', 'free'], ['T02', 'preparing']] as [$code, $status]) {
            DB::table('dining_tables')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'zone_id' => $zoneId,
                'name' => 'Table '.$code,
                'code' => $code,
                'capacity' => 4,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $stationId = DB::table('preparation_stations')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'code' => 'KITCHEN',
            'name' => 'Cuisine',
            'kind' => 'kitchen',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'CMD-TEST-0001',
            'channel' => 'dine_in',
            'status' => 'preparing',
            'currency_code' => 'XOF',
            'created_by' => $scenario['manager']->id,
            'placed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('station_tickets')->insert([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'station_id' => $stationId,
            'number' => 'TK-TEST-0001',
            'status' => 'new',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $unitId = DB::table('units')->insertGetId([
            'code' => 'PIECE',
            'name' => 'Pièce',
            'dimension' => 'count',
            'decimals' => 0,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $unitId,
            'name' => 'Attiéké test',
            'slug' => 'attieke-test',
            'is_service' => false,
            'track_stock' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stockLevelId = DB::table('stock_levels')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'quantity' => 0,
            'reserved_quantity' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $notificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $scenario['manager']->id,
            'type' => 'stock_out',
            'dedupe_key' => 'stock_out:'.$now->toDateString().':'.$stockLevelId.':'.$scenario['manager']->id,
            'title' => 'Alerte test',
            'body' => 'Vérification des indicateurs.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignNotificationId = DB::table('notifications')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'user_id' => $scenario['manager']->id,
            'type' => 'sync_error',
            'dedupe_key' => 'alert.foreign:'.$scenario['manager']->id,
            'title' => 'Alerte étrangère',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'notification' => (int) $notificationId,
            'foreignNotification' => (int) $foreignNotificationId,
        ];
    }
}
