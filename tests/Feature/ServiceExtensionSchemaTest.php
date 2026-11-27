<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class ServiceExtensionSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    /**
     * @var array<int, string>
     */
    private const EXTENSION_TABLES = [
        'service_zones',
        'dining_tables',
        'table_groups',
        'table_assignments',
        'order_status_history',
        'preparation_stations',
        'product_stations',
        'station_tickets',
        'station_ticket_items',
        'document_sequences',
        'documents',
        'document_status_history',
        'printers',
        'print_jobs',
        'notifications',
        'notification_preferences',
        'payment_allocations',
    ];

    public function test_service_extension_tables_are_present_and_tenant_scoped(): void
    {
        $this->assertCount(17, self::EXTENSION_TABLES);

        foreach (self::EXTENSION_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente du schéma d’extension.");
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "La table [{$table}] doit être isolée par tenant_id.");

            $indexes = collect(Schema::getIndexes($table))->pluck('name')->all();

            $this->assertContains(
                "{$table}_id_tenant_unique",
                $indexes,
                "L’unicité (id, tenant_id) manque sur [{$table}].",
            );
        }
    }

    public function test_role_catalog_covers_the_eight_operational_profiles(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $slugs = $this->tenantBypass(fn (): array => Role::query()
            ->where('tenant_id', $scenario['tenant']->id)
            ->pluck('slug')
            ->all());

        sort($slugs);

        $this->assertSame([
            'accountant',
            'bartender',
            'cashier',
            'chef',
            'manager',
            'owner',
            'shift_supervisor',
            'stock_manager',
            'waiter',
        ], $slugs);

        foreach (['owner', 'manager', 'shift_supervisor', 'waiter', 'chef', 'bartender', 'cashier', 'stock_manager'] as $slug) {
            $this->assertArrayHasKey($slug, $scenario['roles']);
        }
    }

    public function test_new_permissions_are_seeded(): void
    {
        $this->seed(PermissionSeeder::class);

        $this->assertSame(46, DB::table('permissions')->count());

        foreach (['tables.view', 'tables.manage', 'bar.manage', 'documents.view', 'documents.print', 'notifications.view', 'printers.manage'] as $slug) {
            $this->assertDatabaseHas('permissions', ['slug' => $slug]);
        }
    }

    public function test_document_sequence_is_unique_per_scope_but_reusable_by_another_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        DB::table('document_sequences')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'type' => 'kitchen_ticket',
            'year' => 2026,
            'last_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('document_sequences')->insert([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'type' => 'kitchen_ticket',
            'year' => 2026,
            'last_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame(2, DB::table('document_sequences')->count());

        $this->expectException(QueryException::class);

        DB::table('document_sequences')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'type' => 'kitchen_ticket',
            'year' => 2026,
            'last_number' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_order_status_history_records_transitions(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        $orderId = DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'number' => 'CMD-2026-0001',
            'channel' => 'dine_in',
            'status' => 'preparing',
            'currency_code' => 'XOF',
            'created_by' => $scenario['manager']->id,
            'placed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([['pending', 'sent'], ['sent', 'preparing']] as [$from, $to]) {
            DB::table('order_status_history')->insert([
                'tenant_id' => $scenario['tenant']->id,
                'order_id' => $orderId,
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $scenario['manager']->id,
                'changed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->assertSame(2, DB::table('order_status_history')->where('order_id', $orderId)->count());
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $orderId,
            'from_status' => 'sent',
            'to_status' => 'preparing',
        ]);
    }

    public function test_dining_table_capacity_cannot_be_negative(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        $zoneId = DB::table('service_zones')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'name' => 'Salle principale',
            'slug' => 'salle-principale',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->expectException(QueryException::class);

        DB::table('dining_tables')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'zone_id' => $zoneId,
            'name' => 'Table 1',
            'code' => 'T01',
            'capacity' => -1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
