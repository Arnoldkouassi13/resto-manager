<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Ordering\PublicOrderingService;
use App\Support\Ordering\QrCodeService;
use App\Support\Service\OrderService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PublicOrderingTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_public_ordering_is_disabled_by_default(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->get('/commander/'.$scenario['plateau']->uuid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/OrderUnavailable')
                ->where('establishment.name', $scenario['plateau']->name)
                ->where('message', 'La commande en ligne est momentanément fermée.'));

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario))
            ->assertStatus(403);

        $this->assertDatabaseCount('order_requests', 0);
    }

    public function test_public_menu_and_table_qr_are_exposed_when_enabled(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $token = app(PublicOrderingService::class)->ensureTableToken(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $scenario['table_ids'][0],
        );

        $this->get('/commander/'.$scenario['plateau']->uuid.'?table='.$token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Order')
                ->where('establishment.uuid', $scenario['plateau']->uuid)
                ->where('table.code', 'T01')
                ->where('settings.is_enabled', true)
                ->where('onlinePaymentReady', false)
                ->has('menu', 1)
                ->has('menu.0.products', 2)
                ->has('channels', 2));

        $this->get('/commander/'.$scenario['plateau']->uuid.'?table=inconnu')
            ->assertNotFound();
    }

    public function test_public_menu_exposes_product_photos(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $platPath = 'products/service-plat.jpg';
        $boissonPath = 'products/service-boisson.jpg';

        DB::table('products')->where('id', $scenario['product_id'])->update(['image_path' => $platPath]);
        DB::table('products')->where('id', $scenario['second_product_id'])->update(['image_path' => $boissonPath]);

        $expected = [
            (int) $scenario['product_id'] => Storage::disk('public')->url($platPath),
            (int) $scenario['second_product_id'] => Storage::disk('public')->url($boissonPath),
        ];

        $this->get('/commander/'.$scenario['plateau']->uuid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Order')
                ->has('menu.0.products', 2)
                ->where('menu.0.products', function ($products) use ($expected): bool {
                    foreach ($products as $product) {
                        if (($expected[(int) $product['id']] ?? null) !== $product['image_url']) {
                            return false;
                        }
                    }

                    return true;
                })
                ->etc());
    }

    public function test_public_request_is_created_idempotently_then_accepted_into_an_order(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $token = app(PublicOrderingService::class)->ensureTableToken(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $scenario['table_ids'][0],
        );

        $payload = $this->payload($scenario, [
            'table_token' => $token,
            'customer_name' => 'Aya',
            'idempotency_key' => 'public-order-1',
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 2],
            ],
        ]);

        $this->post('/commander/'.$scenario['plateau']->uuid, $payload)
            ->assertRedirect();

        $this->post('/commander/'.$scenario['plateau']->uuid, $payload)
            ->assertRedirect();

        $this->assertDatabaseCount('order_requests', 1);
        $this->assertDatabaseCount('order_request_items', 1);

        $request = DB::table('order_requests')->first();

        $this->assertSame('pending', $request->status);
        $this->assertSame(3000, (int) $request->total_minor);
        $this->assertSame('counter', $request->payment_method);
        $this->assertSame('unpaid', $request->payment_status);
        $this->assertSame($scenario['table_ids'][0], (int) $request->dining_table_id);

        $this->actingAs($scenario['manager'])
            ->post('/order-requests/'.$request->id.'/accept')
            ->assertRedirect()
            ->assertSessionHas('success');

        $order = DB::table('orders')->first();

        $this->assertNotNull($order);
        $this->assertSame((int) $scenario['manager']->id, (int) $order->created_by);
        $this->assertSame('sent', $order->status);
        $this->assertSame(3000, (int) $order->total_minor);

        $updated = DB::table('order_requests')->where('id', $request->id)->first();

        $this->assertSame('accepted', $updated->status);
        $this->assertSame((int) $order->id, (int) $updated->accepted_order_id);
        $this->assertSame((int) $scenario['manager']->id, (int) $updated->accepted_by);

        $table = DB::table('dining_tables')->where('id', $scenario['table_ids'][0])->first();

        $this->assertSame((int) $order->id, (int) $table->current_order_id);
        $this->assertSame('preparing', $table->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order_request.accepted']);
    }

    public function test_staff_can_reject_a_public_request(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario))
            ->assertRedirect();

        $request = DB::table('order_requests')->first();

        $this->actingAs($scenario['manager'])
            ->post('/order-requests/'.$request->id.'/reject', ['reason' => 'Rupture de stock'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $updated = DB::table('order_requests')->where('id', $request->id)->first();

        $this->assertSame('rejected', $updated->status);
        $this->assertSame('Rupture de stock', $updated->rejection_reason);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order_request.rejected']);
    }

    public function test_accepting_without_a_free_table_creates_the_order_without_table(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);
        $this->activateContext($scenario);

        $token = app(PublicOrderingService::class)->ensureTableToken(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $scenario['table_ids'][0],
        );

        app(OrderService::class)->create([
            'tenant_id' => (int) $scenario['tenant']->id,
            'establishment_id' => (int) $scenario['plateau']->id,
            'created_by' => (int) $scenario['manager']->id,
            'currency_code' => 'XOF',
            'channel' => 'dine_in',
            'table_id' => (int) $scenario['table_ids'][0],
            'items' => [
                ['product_id' => (int) $scenario['product_id'], 'quantity' => 1],
            ],
        ]);

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario, [
            'table_token' => $token,
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 1],
            ],
        ]))->assertRedirect();

        $request = DB::table('order_requests')->first();

        $this->actingAs($scenario['manager'])
            ->post('/order-requests/'.$request->id.'/accept')
            ->assertRedirect()
            ->assertSessionHas('success');

        $orders = DB::table('orders')->orderBy('id')->get();

        $this->assertCount(2, $orders);
        $this->assertSame((int) $orders[0]->id, (int) DB::table('dining_tables')
            ->where('id', $scenario['table_ids'][0])
            ->value('current_order_id'));

        $accepted = DB::table('order_requests')->where('id', $request->id)->first();

        $this->assertSame('accepted', $accepted->status);
        $this->assertSame((int) $orders[1]->id, (int) $accepted->accepted_order_id);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order_request.accepted',
        ]);
    }

    public function test_online_payment_cannot_be_requested_while_disabled(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario, [
            'payment_method' => 'online',
        ]))->assertSessionHasErrors('items');

        $this->assertDatabaseCount('order_requests', 0);
    }

    public function test_online_payment_stays_blocked_until_the_provider_is_configured(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario, ['online_payment_enabled' => true]);

        config(['resto.public_ordering.online_payment_ready' => false]);

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario, [
            'payment_method' => 'online',
        ]))->assertSessionHasErrors('items');

        $this->assertDatabaseCount('order_requests', 0);

        config(['resto.public_ordering.online_payment_ready' => true]);

        $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario, [
            'payment_method' => 'online',
        ]))->assertRedirect();

        $request = DB::table('order_requests')->first();

        $this->assertSame('online', $request->payment_method);
        $this->assertSame('pending', $request->payment_status);
    }

    public function test_settings_screen_exposes_public_link_and_table_qr_codes(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['manager'])
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('ordering.is_enabled', false)
                ->where('ordering.public_url', route('public.order.show', ['establishment' => $scenario['plateau']->uuid]))
                ->where('ordering.online_payment_ready', false)
                ->has('ordering.tables', 3)
                ->where('ordering.tables.0.code', 'T01')
                ->etc());

        $qr = DB::table('dining_tables')->where('id', $scenario['table_ids'][0])->value('public_token');

        $this->assertNotEmpty($qr);
    }

    public function test_manager_can_enable_public_ordering_and_channels_are_persisted(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['manager'])
            ->put('/settings/ordering', [
                'is_enabled' => true,
                'table_ordering_enabled' => true,
                'counter_ordering_enabled' => false,
                'takeaway_ordering_enabled' => true,
                'online_payment_enabled' => false,
                'notice' => 'Préparation estimée : 15 minutes.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $row = DB::table('establishment_order_settings')->first();

        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->is_enabled);
        $this->assertFalse((bool) $row->counter_ordering_enabled);
        $this->assertTrue((bool) $row->takeaway_ordering_enabled);
        $this->assertSame('Préparation estimée : 15 minutes.', $row->notice);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order_request.settings_updated']);
    }

    public function test_manager_can_open_printable_qr_sheet(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['manager'])
            ->get('/settings/ordering/qr-sheet')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Print/QrSheet')
                ->where('establishment.name', $scenario['plateau']->name)
                ->where('establishment.tenant_name', $scenario['tenant']->name)
                ->where('publicUrl', route('public.order.show', ['establishment' => $scenario['plateau']->uuid]))
                ->has('tables', 3)
                ->where('tables.0.code', 'T01')
                ->etc());
    }

    public function test_cashier_cannot_open_printable_qr_sheet(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['cashier'])
            ->get('/settings/ordering/qr-sheet')
            ->assertStatus(403);
    }

    public function test_kiosk_route_renders_full_screen_order_screen(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $this->get('/borne/'.$scenario['plateau']->uuid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Kiosk')
                ->where('table', null)
                ->where('orderRequest', null)
                ->where('autoReturnSeconds', 30)
                ->where('kioskUrl', route('public.order.kiosk', ['establishment' => $scenario['plateau']->uuid]))
                ->has('channels', 2)
                ->where('channels.0.value', 'dine_in')
                ->where('channels.0.source', 'kiosk')
                ->etc());
    }

    public function test_kiosk_route_is_unavailable_when_counter_ordering_is_disabled(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario, ['counter_ordering_enabled' => false]);

        $this->get('/borne/'.$scenario['plateau']->uuid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/OrderUnavailable')
                ->where('message', 'La borne de commande est désactivée.'));
    }

    public function test_kiosk_order_redirects_to_kiosk_confirmation(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->enableOrdering($scenario);

        $response = $this->post('/commander/'.$scenario['plateau']->uuid, $this->payload($scenario, [
            'source' => 'kiosk',
            'channel' => 'dine_in',
        ]));

        $request = DB::table('order_requests')->first();

        $this->assertNotNull($request);

        $confirmationUrl = route('public.order.kiosk', [
            'establishment' => $scenario['plateau']->uuid,
            'confirmation' => $request->public_token,
        ]);

        $response->assertRedirect($confirmationUrl);

        $this->get($confirmationUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Kiosk')
                ->where('orderRequest.id', (int) $request->id)
                ->where('orderRequest.status', 'pending')
                ->has('orderRequest.items', 1)
                ->etc());
    }

    public function test_cashier_cannot_change_public_ordering_settings(): void
    {
        $scenario = $this->buildServiceScenario();

        $this->actingAs($scenario['cashier'])
            ->put('/settings/ordering', [
                'is_enabled' => true,
                'table_ordering_enabled' => true,
                'counter_ordering_enabled' => true,
                'takeaway_ordering_enabled' => true,
                'online_payment_enabled' => false,
            ])
            ->assertStatus(403);

        $this->assertDatabaseCount('establishment_order_settings', 0);
    }

    public function test_qr_code_service_generates_local_svg_and_data_uri(): void
    {
        $service = app(QrCodeService::class);
        $url = 'https://resto.test/commander/uuid?table=token';

        $svg = $service->svg($url);
        $dataUri = $service->dataUri($url);

        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);
        $this->assertSame($svg, base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')), true));
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $scenario, array $overrides = []): array
    {
        return array_merge([
            'channel' => 'dine_in',
            'source' => 'web',
            'table_token' => null,
            'customer_name' => null,
            'customer_phone' => null,
            'notes' => null,
            'payment_method' => 'counter',
            'idempotency_key' => null,
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 1],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, mixed>  $overrides
     */
    private function enableOrdering(array $scenario, array $overrides = []): void
    {
        app(PublicOrderingService::class)->saveSettings(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            array_merge([
                'is_enabled' => true,
                'table_ordering_enabled' => true,
                'counter_ordering_enabled' => true,
                'takeaway_ordering_enabled' => true,
                'online_payment_enabled' => false,
                'notice' => null,
            ], $overrides),
        );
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
