<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseElevenSyncTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_first_replay_creates_one_draft_sale_without_touching_stock(): void
    {
        $scenario = $this->buildServiceScenario();
        Sanctum::actingAs($scenario['cashier']);

        $response = $this->postJson('/api/v1/sync/sales', $this->payload($scenario), $this->headers($scenario))
            ->assertCreated()
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.sale.status', 'draft')
            ->assertJsonPath('data.sale.source', 'offline')
            ->assertJsonPath('data.sale.total_minor', 1500);

        $saleId = (int) $response->json('data.sale.id');

        $this->assertSame(1, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame('offline', DB::table('sales')->where('id', $saleId)->value('source'));
        $this->assertNull(DB::table('sales')->where('id', $saleId)->value('validated_at'));
        $this->assertSame(1, DB::table('sale_items')->where('sale_id', $saleId)->count());
        $this->assertSame('synced', DB::table('sync_events')->where('tenant_id', $scenario['tenant']->id)->value('status'));

        foreach (DB::table('stock_levels')->where('tenant_id', $scenario['tenant']->id)->get() as $level) {
            $this->assertSame(10.0, (float) $level->quantity);
            $this->assertSame(0.0, (float) $level->reserved_quantity);
        }
    }

    public function test_replaying_the_same_offline_sale_twice_creates_only_one_sale(): void
    {
        $scenario = $this->buildServiceScenario();
        Sanctum::actingAs($scenario['cashier']);

        $payload = $this->payload($scenario);
        $headers = $this->headers($scenario);

        $first = $this->postJson('/api/v1/sync/sales', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.replayed', false);

        $second = $this->postJson('/api/v1/sync/sales', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.sale.id', $first->json('data.sale.id'));

        $this->assertSame(1, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame(1, DB::table('sync_events')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame(1, DB::table('sale_items')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame(2, DB::table('audit_logs')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('action', 'sync.sale_replayed')
            ->count());

        foreach (DB::table('stock_levels')->where('tenant_id', $scenario['tenant']->id)->get() as $level) {
            $this->assertSame(10.0, (float) $level->quantity);
            $this->assertSame(0.0, (float) $level->reserved_quantity);
        }
    }

    public function test_price_conflict_returns_409_tracks_sync_event_and_notifies_actor(): void
    {
        $scenario = $this->buildServiceScenario();
        Sanctum::actingAs($scenario['cashier']);

        $payload = $this->payload($scenario, ['lines' => [[
            'product_id' => $scenario['product_id'],
            'quantity' => 1,
            'unit_price_minor' => 1400,
        ]]]);

        $this->postJson('/api/v1/sync/sales', $payload, $this->headers($scenario))
            ->assertStatus(409)
            ->assertJsonPath('idempotency_key', $payload['idempotency_key'])
            ->assertJsonPath('conflicts.0.field', 'lines.0.unit_price_minor')
            ->assertJsonPath('conflicts.0.client', 1400)
            ->assertJsonPath('conflicts.0.server', 1500);

        $this->assertSame(0, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame('conflict', DB::table('sync_events')->where('tenant_id', $scenario['tenant']->id)->value('status'));
        $this->assertSame(10.0, (float) DB::table('stock_levels')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('product_id', $scenario['product_id'])
            ->value('quantity'));

        $this->assertSame(1, DB::table('notifications')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('user_id', $scenario['cashier']->id)
            ->where('type', 'sync_error')
            ->where('dedupe_key', 'sync-error:'.$payload['idempotency_key'].':'.$scenario['cashier']->id)
            ->count());
    }

    public function test_conflict_can_be_retried_with_the_same_idempotency_key(): void
    {
        $scenario = $this->buildServiceScenario();
        Sanctum::actingAs($scenario['cashier']);

        $payload = $this->payload($scenario, ['lines' => [[
            'product_id' => $scenario['product_id'],
            'quantity' => 2,
            'unit_price_minor' => 9999,
        ]]]);

        $this->postJson('/api/v1/sync/sales', $payload, $this->headers($scenario))->assertStatus(409);

        $payload['lines'][0]['unit_price_minor'] = 1500;

        $this->postJson('/api/v1/sync/sales', $payload, $this->headers($scenario))
            ->assertCreated()
            ->assertJsonPath('data.sale.total_minor', 3000);

        $this->assertSame(1, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
        $this->assertSame('synced', DB::table('sync_events')->where('tenant_id', $scenario['tenant']->id)->value('status'));
    }

    public function test_api_rejects_foreign_tenants_missing_headers_and_stale_clocks(): void
    {
        $scenario = $this->buildServiceScenario();
        Sanctum::actingAs($scenario['cashier']);

        $this->postJson('/api/v1/sync/sales', $this->payload($scenario), [])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Les en-têtes X-Tenant-Id et X-Establishment-Id sont requis.');

        $this->postJson('/api/v1/sync/sales', $this->payload($scenario), [
            'X-Tenant-Id' => (string) $scenario['otherTenant']->id,
            'X-Establishment-Id' => (string) $scenario['otherEstablishment']->id,
        ])->assertNotFound();

        $future = $this->payload($scenario, [
            'uuid' => '9c6d1f58-9d24-4f27-8b63-333333333333',
            'idempotency_key' => 'offline-sale-clock-future',
            'client_created_at' => now()->addHour()->toIso8601String(),
        ]);
        $this->postJson('/api/v1/sync/sales', $future, $this->headers($scenario))
            ->assertStatus(409)
            ->assertJsonPath('conflicts.0.field', 'client_created_at');

        $expired = $this->payload($scenario, [
            'uuid' => 'aa6d1f58-9d24-4f27-8b63-444444444444',
            'idempotency_key' => 'offline-sale-clock-expired',
            'client_created_at' => now()->subHours(73)->toIso8601String(),
        ]);
        $this->postJson('/api/v1/sync/sales', $expired, $this->headers($scenario))
            ->assertStatus(409)
            ->assertJsonPath('conflicts.0.field', 'client_created_at');

        $this->assertSame(0, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
    }

    public function test_api_requires_authentication_and_sales_create_permission(): void
    {
        $scenario = $this->buildServiceScenario();
        $payload = $this->payload($scenario);
        $headers = $this->headers($scenario);

        $this->postJson('/api/v1/sync/sales', $payload, $headers)->assertUnauthorized();

        $waiterRoleId = (int) DB::table('roles')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('slug', 'waiter')
            ->value('id');

        DB::table('user_establishment_roles')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('establishment_id', $scenario['plateau']->id)
            ->where('user_id', $scenario['cashier']->id)
            ->update(['role_id' => $waiterRoleId]);

        Sanctum::actingAs($scenario['cashier']);

        $this->postJson('/api/v1/sync/sales', $payload, $headers)->assertForbidden();
        $this->assertSame(0, DB::table('sales')->where('tenant_id', $scenario['tenant']->id)->count());
    }

    public function test_offline_screen_is_available_to_cashiers(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['cashier'])->get('/offline')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Offline/Index')
                ->where('context.tenant_id', $scenario['tenant']->id)
                ->where('context.establishment_id', $scenario['plateau']->id)
                ->where('context.currency_code', 'XOF')
                ->where('offline.sale_ttl_hours', 72)
                ->where('can.sync', true)
                ->has('catalog'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $scenario, array $overrides = []): array
    {
        return array_merge([
            'uuid' => '6c3d1f58-9d24-4f27-8b63-222222222222',
            'idempotency_key' => 'offline-sale-test-0001',
            'client_created_at' => now()->toIso8601String(),
            'lines' => [[
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
            ]],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<string, string>
     */
    private function headers(array $scenario): array
    {
        return [
            'X-Tenant-Id' => (string) $scenario['tenant']->id,
            'X-Establishment-Id' => (string) $scenario['plateau']->id,
        ];
    }
}
