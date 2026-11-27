<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\DemoTenantSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class PhaseElevenSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_notification_sync_and_offline_sales_columns_exist(): void
    {
        foreach (['notifications', 'notification_preferences', 'sync_events', 'sales'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente.");
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'));
        }

        $this->assertTrue(Schema::hasColumn('notifications', 'dedupe_key'));
        $this->assertTrue(Schema::hasColumn('notification_preferences', 'channel'));
        $this->assertTrue(Schema::hasColumn('sync_events', 'idempotency_key'));
        $this->assertTrue(Schema::hasColumn('sales', 'source'));
        $this->assertTrue(Schema::hasColumn('sales', 'client_created_at'));
    }

    public function test_check_constraints_reject_unknown_types_statuses_and_sources(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $now = now();

        $this->assertQueryFails(function () use ($tenantId, $establishmentId, $userId, $now): void {
            DB::table('notifications')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'user_id' => $userId,
                'type' => 'alert.test',
                'title' => 'Type invalide',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->assertQueryFails(function () use ($tenantId, $userId, $now): void {
            DB::table('notification_preferences')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'type' => 'order_ready',
                'channel' => 'email',
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->assertQueryFails(function () use ($tenantId, $now): void {
            DB::table('sync_events')->insert([
                'tenant_id' => $tenantId,
                'uuid' => '8a1f9b22-1b2c-4e0a-9f4d-111111111111',
                'entity_type' => 'sale',
                'idempotency_key' => 'invalid-status-event',
                'status' => 'unknown',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->assertQueryFails(function () use ($tenantId, $establishmentId, $userId, $now): void {
            DB::table('sales')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'number' => 'VTE-INVALID-SOURCE',
                'currency_code' => 'XOF',
                'idempotency_key' => 'invalid-source-sale',
                'created_by' => $userId,
                'source' => 'unknown',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function test_dedupe_keys_are_unique_per_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $now = now();

        $row = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $userId,
            'type' => 'order_ready',
            'title' => 'Commande prête',
            'dedupe_key' => 'duplicate-key:'.$userId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('notifications')->insert($row);

        $this->assertQueryFails(function () use ($row): void {
            DB::table('notifications')->insert($row);
        });
    }

    public function test_permission_and_role_catalogs_remain_frozen(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->assertSame(46, Permission::query()->count());
        $this->assertSame(9, $this->tenantBypass(fn () => Role::query()
            ->where('tenant_id', $scenario['tenant']->id)
            ->count()));
        $this->assertSame(0, Permission::query()->where('slug', 'like', 'sync.%')->where('slug', '!=', 'sync.manage')->count());
        $this->assertSame(0, Permission::query()->whereIn('slug', ['notifications.manage', 'offline.view', 'pwa.manage'])->count());
    }

    public function test_demo_seed_is_idempotent_for_phase_eleven_rows(): void
    {
        config(['resto.demo.enabled' => true]);

        $this->seed(DemoTenantSeeder::class);

        $tenantId = (int) DB::table('tenants')->where('slug', 'le-baobab')->value('id');

        $before = [
            'notifications' => DB::table('notifications')->where('tenant_id', $tenantId)->count(),
            'notification_preferences' => DB::table('notification_preferences')->where('tenant_id', $tenantId)->count(),
            'sync_events' => DB::table('sync_events')->where('tenant_id', $tenantId)->count(),
        ];

        $this->seed(DemoTenantSeeder::class);

        foreach ($before as $table => $count) {
            $this->assertSame($count, DB::table($table)->where('tenant_id', $tenantId)->count(), "Table {$table} dupliquée.");
        }

        $this->assertGreaterThan(0, $before['notifications']);
        $this->assertGreaterThan(0, $before['sync_events']);
    }

    private function assertQueryFails(callable $callback): void
    {
        try {
            $callback();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Une QueryException était attendue.');
    }
}
