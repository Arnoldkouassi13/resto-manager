<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseSevenSchemaTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_service_tables_expose_phase_seven_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('orders', [
            'assigned_server_id',
            'stock_reserved_at',
            'stock_reservation_details',
        ]));
        $this->assertTrue(Schema::hasColumns('order_items', [
            'unit_id',
            'recipe_version_id',
            'recipe_snapshot_id',
        ]));
        $this->assertTrue(Schema::hasColumn('sale_items', 'order_item_id'));
        $this->assertTrue(Schema::hasColumn('table_assignments', 'active_table_key'));
    }

    public function test_permission_catalog_remains_frozen(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->assertSame(46, DB::table('permissions')->count());
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $scenario['otherTenant']->id)->count());
    }

    public function test_check_constraints_reject_invalid_service_values(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $now = now();

        $this->assertDatabaseRejects(fn () => $this->insertOrder($scenario, 'unknown', 'CMD-CHECK-0001'));

        $orderId = $this->insertOrder($scenario, 'pending', 'CMD-CHECK-0002');

        $this->assertDatabaseRejects(fn () => DB::table('order_items')->insert([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'product_id' => (int) $scenario['product_id'],
            'product_name' => 'Quantité invalide',
            'quantity' => 0,
            'unit_price_minor' => 100,
            'total_minor' => 0,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        $this->assertDatabaseRejects(fn () => DB::table('dining_tables')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'zone_id' => (int) $scenario['zone_id'],
            'name' => 'Table invalide',
            'code' => 'T-CHECK',
            'capacity' => 2,
            'status' => 'occupied',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        $this->assertDatabaseRejects(fn () => DB::table('kitchen_tickets')->insert([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'status' => 'done',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        $this->assertDatabaseRejects(fn () => DB::table('order_status_history')->insert([
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
            'from_status' => 'pending',
            'to_status' => 'unknown',
            'changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        $this->assertSame('pending', DB::table('orders')->where('id', $orderId)->value('status'));
    }

    public function test_only_one_active_table_assignment_can_exist_per_table(): void
    {
        $scenario = $this->buildServiceScenario();
        $now = now();
        $tableId = (int) $scenario['table_ids'][0];
        $firstOrderId = $this->insertOrder($scenario, 'pending', 'CMD-ASSIGN-0001');
        $secondOrderId = $this->insertOrder($scenario, 'pending', 'CMD-ASSIGN-0002');

        $assignmentId = (int) DB::table('table_assignments')->insertGetId([
            'tenant_id' => (int) $scenario['tenant']->id,
            'order_id' => $firstOrderId,
            'dining_table_id' => $tableId,
            'assigned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame($tableId, (int) DB::table('table_assignments')
            ->where('id', $assignmentId)
            ->value('active_table_key'));

        $this->assertDatabaseRejects(fn () => DB::table('table_assignments')->insert([
            'tenant_id' => (int) $scenario['tenant']->id,
            'order_id' => $secondOrderId,
            'dining_table_id' => $tableId,
            'assigned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        DB::table('table_assignments')->where('id', $assignmentId)->update(['released_at' => $now]);

        DB::table('table_assignments')->insert([
            'tenant_id' => (int) $scenario['tenant']->id,
            'order_id' => $secondOrderId,
            'dining_table_id' => $tableId,
            'assigned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame(2, DB::table('table_assignments')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('dining_table_id', $tableId)
            ->count());
    }

    public function test_zone_foreign_key_rejects_a_zone_from_another_establishment(): void
    {
        $scenario = $this->buildServiceScenario();
        $now = now();

        $this->assertDatabaseRejects(fn () => DB::table('dining_tables')->insert([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['cocody']->id,
            'zone_id' => (int) $scenario['zone_id'],
            'name' => 'Table autre établissement',
            'code' => 'T-FK',
            'capacity' => 2,
            'status' => 'free',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        $this->assertSame(0, DB::table('dining_tables')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('code', 'T-FK')
            ->count());
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function insertOrder(array $scenario, string $status, string $number): int
    {
        $now = now();

        return (int) DB::table('orders')->insertGetId([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'number' => $number,
            'channel' => 'dine_in',
            'status' => $status,
            'currency_code' => 'XOF',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function assertDatabaseRejects(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Une écriture invalide devait être refusée par la base.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
