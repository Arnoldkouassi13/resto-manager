<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\AlertService;
use App\Support\Service\NotificationService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseElevenNotificationTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_emission_is_deduplicated_per_recipient_and_respects_in_app_preferences(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $managerId = (int) $scenario['manager']->id;
        $notifications = app(NotificationService::class);

        $this->assertSame([
            'order_ready' => true,
            'order_late' => true,
            'stock_low' => true,
            'stock_out' => true,
            'cash_close' => true,
            'sync_error' => true,
        ], $notifications->preferences($tenantId, $managerId));

        $first = $notifications->emit(
            $tenantId,
            (int) $scenario['plateau']->id,
            'order_ready',
            'Commande prête',
            'Commande de test.',
            [],
            'unit-order-ready',
            $managerId,
        );

        $this->assertSame(['created' => 1, 'recipients' => 1], $first);
        $this->assertSame(1, DB::table('notifications')->where('tenant_id', $tenantId)->count());

        $second = $notifications->emit(
            $tenantId,
            (int) $scenario['plateau']->id,
            'order_ready',
            'Commande prête',
            'Commande de test.',
            [],
            'unit-order-ready',
            $managerId,
        );

        $this->assertSame(0, $second['created']);
        $this->assertSame(1, DB::table('notifications')->where('tenant_id', $tenantId)->count());

        $notifications->updatePreferences($tenantId, $managerId, ['order_ready' => false]);
        $disabled = $notifications->emit(
            $tenantId,
            (int) $scenario['plateau']->id,
            'order_ready',
            'Commande prête',
            'Ne doit pas être créée.',
            [],
            'unit-order-ready-disabled',
            $managerId,
        );

        $this->assertSame(0, $disabled['created']);
        $this->assertFalse($notifications->preferences($tenantId, $managerId)['order_ready']);
        $this->assertSame(1, DB::table('notifications')->where('tenant_id', $tenantId)->count());
    }

    public function test_alert_service_derives_late_orders_stock_alerts_and_cash_close(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $managerId = (int) $scenario['manager']->id;
        $now = now();

        app(AlertService::class)->orderReady($tenantId, $establishmentId, 991, 'CMD-ALERTE-991');

        DB::table('orders')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'CMD-RETARD-992',
            'channel' => 'dine_in',
            'status' => 'preparing',
            'currency_code' => 'XOF',
            'created_by' => $managerId,
            'placed_at' => $now->copy()->subMinutes(35),
            'created_at' => $now->copy()->subMinutes(35),
            'updated_at' => $now,
        ]);

        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->orderBy('id')
            ->pluck('id');

        DB::table('stock_levels')->where('id', $levels[0])->update(['quantity' => 3]);
        DB::table('stock_levels')->where('id', $levels[1])->update(['quantity' => 0]);

        DB::table('cash_sessions')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'opened_by' => $managerId,
            'reference' => 'CS-ALERTE-001',
            'currency_code' => 'XOF',
            'status' => 'open',
            'opened_at' => $now->copy()->subHours(13),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $result = app(AlertService::class)->scan($tenantId, $establishmentId);

        $this->assertGreaterThan(0, $result['order_late']);
        $this->assertGreaterThan(0, $result['stock_low']);
        $this->assertGreaterThan(0, $result['stock_out']);
        $this->assertGreaterThan(0, $result['cash_close']);

        foreach (['order_ready', 'order_late', 'stock_low', 'stock_out', 'cash_close'] as $type) {
            $this->assertGreaterThan(0, DB::table('notifications')->where('tenant_id', $tenantId)->where('type', $type)->count());
        }

        $before = DB::table('notifications')->where('tenant_id', $tenantId)->count();
        app(AlertService::class)->scan($tenantId, $establishmentId);
        $this->assertSame($before, DB::table('notifications')->where('tenant_id', $tenantId)->count());
    }

    public function test_notifications_screen_lists_reads_and_updates_preferences(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $managerId = (int) $scenario['manager']->id;
        $now = now();

        $notificationId = (int) DB::table('notifications')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $managerId,
            'type' => 'sync_error',
            'dedupe_key' => 'screen-sync-error:'.$managerId,
            'title' => 'Conflit de synchronisation',
            'body' => 'Prix modifié côté serveur.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignId = (int) DB::table('notifications')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'user_id' => $managerId,
            'type' => 'sync_error',
            'dedupe_key' => 'foreign-sync-error:'.$managerId,
            'title' => 'Notification étrangère',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($scenario['manager'])->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Notifications/Index')
                ->has('notifications', 1)
                ->where('notifications.0.title', 'Conflit de synchronisation')
                ->where('unread_count', 1)
                ->where('preferences.order_ready', true)
                ->where('types', ['order_ready', 'order_late', 'stock_low', 'stock_out', 'cash_close', 'sync_error']));

        $this->actingAs($scenario['manager'])
            ->post('/notifications/preferences', ['preferences' => ['order_ready' => false]])
            ->assertRedirect();

        $this->assertFalse((bool) DB::table('notification_preferences')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $managerId)
            ->where('type', 'order_ready')
            ->value('enabled'));

        $this->actingAs($scenario['manager'])
            ->post('/notifications/'.$notificationId.'/read')
            ->assertRedirect();

        $this->assertNotNull(DB::table('notifications')->where('id', $notificationId)->value('read_at'));

        $this->actingAs($scenario['manager'])
            ->post('/notifications/'.$foreignId.'/read')
            ->assertNotFound();
    }
}
