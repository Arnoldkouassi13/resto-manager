<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\OrderService;
use App\Support\Service\TableService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class TableServiceTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_board_groups_tables_by_active_zone_and_follows_the_order(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $result = app(OrderService::class)->create([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'created_by' => $scenario['manager']->id,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][0],
            'items' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
            ]],
        ]);

        $board = app(TableService::class)->board(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
        );

        $this->assertCount(1, $board);
        $this->assertSame('salle-principale', $board[0]['slug']);
        $this->assertCount(3, $board[0]['tables']);

        $table = collect($board[0]['tables'])->firstWhere('id', $scenario['table_ids'][0]);

        $this->assertSame('T01', $table['code']);
        $this->assertSame('awaiting_order', $table['status']);
        $this->assertSame($result['order_id'], $table['order_id']);
        $this->assertSame($result['number'], $table['order_number']);
    }

    public function test_zone_and_table_creation_are_audited_and_scope_checked(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(TableService::class);

        $zone = $service->createZone([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'name' => 'Terrasse',
            'slug' => 'terrasse-service',
            'sort_order' => 20,
            'created_by' => (int) $scenario['manager']->id,
        ]);

        $table = $service->createTable([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'zone_id' => $zone['zone_id'],
            'name' => 'Table terrasse',
            'code' => 'T10',
            'capacity' => 6,
            'created_by' => (int) $scenario['manager']->id,
        ]);

        $this->assertSame('T10', $table['code']);
        $this->assertDatabaseHas('dining_tables', [
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'code' => 'T10',
            'status' => 'free',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tables.zone_created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.created']);

        try {
            $service->createTable([
                'tenant_id' => (int) $scenario['tenant']->id,
                'establishment_id' => (int) $scenario['plateau']->id,
                'zone_id' => $zone['zone_id'],
                'name' => 'Doublon',
                'code' => 'T10',
                'created_by' => (int) $scenario['manager']->id,
            ]);
            $this->fail('Un code de table en doublon devait être refusé.');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, DB::table('dining_tables')
                ->where('tenant_id', $scenario['tenant']->id)
                ->where('code', 'T10')
                ->count());
        }

        $this->expectException(InvalidArgumentException::class);

        $service->createTable([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['cocody']->id,
            'zone_id' => $zone['zone_id'],
            'name' => 'Zone étrangère',
            'code' => 'T11',
            'created_by' => (int) $scenario['manager']->id,
        ]);
    }

    public function test_assignment_move_and_release_keep_a_single_active_assignment(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(TableService::class);

        $sourceId = (int) $scenario['table_ids'][0];
        $targetId = (int) $scenario['table_ids'][1];
        $orderId = $this->createPendingOrder($scenario);

        $service->assignOrder(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $sourceId,
            $orderId,
            (int) $scenario['manager']->id,
        );

        $service->moveOrder(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $orderId,
            $targetId,
            (int) $scenario['manager']->id,
        );

        $this->assertSame('free', DB::table('dining_tables')->where('id', $sourceId)->value('status'));
        $this->assertNull(DB::table('dining_tables')->where('id', $sourceId)->value('current_order_id'));
        $this->assertSame($orderId, (int) DB::table('dining_tables')->where('id', $targetId)->value('current_order_id'));
        $this->assertSame(1, DB::table('table_assignments')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('order_id', $orderId)
            ->whereNull('released_at')
            ->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.assigned']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.moved']);

        $service->releaseOrder(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $orderId,
            (int) $scenario['manager']->id,
        );

        $this->assertSame('free', DB::table('dining_tables')->where('id', $targetId)->value('status'));
        $this->assertNull(DB::table('dining_tables')->where('id', $targetId)->value('current_order_id'));
        $this->assertNotNull(DB::table('table_assignments')
            ->where('order_id', $orderId)
            ->value('released_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.released']);
    }

    public function test_grouping_is_tracked_and_closed_with_the_last_assignment(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(TableService::class);

        $firstTableId = (int) $scenario['table_ids'][0];
        $secondTableId = (int) $scenario['table_ids'][1];
        $firstOrderId = $this->createPendingOrder($scenario);
        $secondOrderId = $this->createPendingOrder($scenario);

        $service->assignOrder((int) $scenario['tenant']->id, (int) $scenario['plateau']->id, $firstTableId, $firstOrderId);
        $service->assignOrder((int) $scenario['tenant']->id, (int) $scenario['plateau']->id, $secondTableId, $secondOrderId);

        $group = $service->groupTables(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            [
                'name' => 'Groupe service',
                'table_ids' => [$firstTableId, $secondTableId],
                'created_by' => (int) $scenario['manager']->id,
            ],
            (int) $scenario['manager']->id,
        );

        $this->assertSame(2, DB::table('table_assignments')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('table_group_id', $group['group_id'])
            ->whereNull('released_at')
            ->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.grouped']);

        $service->releaseOrder((int) $scenario['tenant']->id, (int) $scenario['plateau']->id, $firstOrderId);
        $this->assertNull(DB::table('table_groups')->where('id', $group['group_id'])->value('closed_at'));

        $service->releaseOrder((int) $scenario['tenant']->id, (int) $scenario['plateau']->id, $secondOrderId);
        $this->assertNotNull(DB::table('table_groups')->where('id', $group['group_id'])->value('closed_at'));
    }

    public function test_cleaning_flow_is_guarded_and_scoped(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $service = app(TableService::class);
        $tableId = (int) $scenario['table_ids'][2];

        try {
            $service->startCleaning((int) $scenario['tenant']->id, (int) $scenario['plateau']->id, $tableId);
            $this->fail('Une table libre ne devait pas entrer en nettoyage.');
        } catch (RuntimeException) {
            $this->assertSame('free', DB::table('dining_tables')->where('id', $tableId)->value('status'));
        }

        DB::table('dining_tables')->where('id', $tableId)->update(['status' => 'dirty']);

        $service->startCleaning(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $tableId,
            (int) $scenario['manager']->id,
        );
        $this->assertSame('cleaning', DB::table('dining_tables')->where('id', $tableId)->value('status'));

        $service->finishCleaning(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $tableId,
            (int) $scenario['manager']->id,
        );
        $this->assertSame('free', DB::table('dining_tables')->where('id', $tableId)->value('status'));
        $this->assertSame(2, DB::table('audit_logs')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('action', 'table.status_changed')
            ->count());

        $this->expectException(RuntimeException::class);

        $service->find((int) $scenario['tenant']->id, (int) $scenario['cocody']->id, $tableId);
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function createPendingOrder(array $scenario): int
    {
        $result = app(OrderService::class)->create([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'created_by' => (int) $scenario['manager']->id,
            'currency_code' => 'XOF',
            'items' => [[
                'product_id' => (int) $scenario['product_id'],
                'quantity' => 1,
            ]],
        ]);

        return (int) $result['order_id'];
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
