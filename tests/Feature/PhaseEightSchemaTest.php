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

class PhaseEightSchemaTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_station_ticket_schema_exposes_the_new_queue_index_and_scope_keys(): void
    {
        foreach (['station_tickets', 'station_ticket_items', 'preparation_stations', 'product_stations'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente.");
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'));
        }

        $indexes = collect(Schema::getIndexes('station_tickets'))->pluck('name')->all();

        $this->assertContains('station_tickets_tenant_order_idx', $indexes);
        $this->assertContains('station_tickets_queue_idx', $indexes);
        $this->assertContains('station_tickets_scope_number_unique', $indexes);
        $this->assertContains('station_tickets_id_tenant_unique', $indexes);

        $sequenceIndexes = collect(Schema::getIndexes('document_sequences'))->pluck('name')->all();
        $this->assertContains('document_sequences_scope_unique', $sequenceIndexes);
    }

    public function test_invalid_station_ticket_status_is_rejected_by_the_database(): void
    {
        $scenario = $this->buildServiceScenario();
        $orderId = $this->createPendingOrder($scenario);

        $this->expectException(QueryException::class);

        DB::table('station_tickets')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'order_id' => $orderId,
            'station_id' => $scenario['kitchen_station_id'],
            'number' => 'BON-TEST-INVALID',
            'status' => 'done',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_station_ticket_timeline_cannot_go_backwards(): void
    {
        $scenario = $this->buildServiceScenario();
        $orderId = $this->createPendingOrder($scenario);

        $this->expectException(QueryException::class);

        DB::table('station_tickets')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'order_id' => $orderId,
            'station_id' => $scenario['bar_station_id'],
            'number' => 'BON-TEST-TIMELINE',
            'status' => 'ready',
            'received_at' => now()->subMinute(),
            'started_at' => now(),
            'ready_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_permission_and_role_catalogs_are_frozen_at_46_and_9(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->assertSame(46, DB::table('permissions')->count());
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $scenario['tenant']->id)->count());

        foreach (['kitchen.manage', 'bar.manage', 'orders.view'] as $slug) {
            $this->assertDatabaseHas('permissions', ['slug' => $slug]);
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function createPendingOrder(array $scenario): int
    {
        return (int) DB::table('orders')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'number' => 'CMD-PHASE-8-SCHEMA',
            'status' => 'pending',
            'channel' => 'dine_in',
            'total_minor' => 1500,
            'currency_code' => 'XOF',
            'created_by' => $scenario['manager']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
