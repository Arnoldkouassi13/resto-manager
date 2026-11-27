<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

final class SecurityTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    public function test_security_headers_are_sent_on_public_and_authenticated_responses(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeaderMissing('X-Powered-By');

        $scenario = $this->buildRestaurantScenario();
        Sanctum::actingAs($scenario['owner']);

        $this->getJson('/api/v1/tokens')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_hsts_is_not_sent_outside_production(): void
    {
        $this->getJson('/api/v1/health')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_foreign_hosts_are_rejected_before_any_redirect(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['HTTP_HOST' => 'evil.example.com']);
        $response = $this->app->make(HttpKernel::class)->handle($request);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_trusted_proxies_are_read_from_configuration(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.env' => 'production',
            'resto.security.trusted_proxies' => ['127.0.0.1'],
        ]);

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->getJson('/api/v1/health')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_api_requests_are_rate_limited(): void
    {
        config(['resto.security.api_max_attempts' => 2]);

        $scenario = $this->buildRestaurantScenario();
        Sanctum::actingAs($scenario['owner']);

        $this->getJson('/api/v1/tokens')->assertOk();
        $this->getJson('/api/v1/tokens')->assertOk();
        $this->getJson('/api/v1/tokens')->assertStatus(429);
    }

    public function test_sync_requests_are_rate_limited(): void
    {
        config(['resto.security.sync_max_attempts' => 2]);

        $scenario = $this->buildRestaurantScenario();
        Sanctum::actingAs($scenario['owner']);

        $headers = [
            'X-Tenant-Id' => (int) $scenario['tenant']->id,
            'X-Establishment-Id' => (int) $scenario['plateau']->id,
        ];
        $payload = [
            'uuid' => '7e0e0d12-9d6a-4c9b-8f7d-cecec90f0001',
            'idempotency_key' => 'throttle-sync-key',
            'client_created_at' => now()->toIso8601String(),
            'lines' => [['product_uuid' => '00000000-0000-4000-8000-000000000000', 'quantity' => 1]],
        ];

        $this->withHeaders($headers)->postJson('/api/v1/sync/sales', $payload);
        $this->withHeaders($headers)->postJson('/api/v1/sync/sales', $payload);
        $this->withHeaders($headers)->postJson('/api/v1/sync/sales', $payload)->assertStatus(429);
    }

    public function test_failed_login_is_audited_without_logging_the_password(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->from('/login')->post('/login', [
            'email' => $scenario['owner']->email,
            'password' => 'motdepasse-secret',
        ])->assertRedirect('/login');

        $log = DB::table('audit_logs')
            ->where('action', 'auth.login_failed')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame((int) $scenario['owner']->id, (int) $log->auditable_id);
        $this->assertSame('auth.login_failed', $log->action);

        /** @var array<string, mixed> $metadata */
        $metadata = json_decode((string) $log->metadata, true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($scenario['owner']->email, $metadata['email']);
        $this->assertStringNotContainsString('motdepasse-secret', (string) $log->metadata);
    }

    public function test_password_is_never_written_to_the_audit_log(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->post('/login', [
            'email' => $scenario['owner']->email,
            'password' => 'Demo1234!',
        ])->assertRedirect('/dashboard');

        foreach (DB::table('audit_logs')->get(['old_values', 'new_values', 'metadata']) as $row) {
            $serialized = (string) $row->old_values.(string) $row->new_values.(string) $row->metadata;
            $this->assertStringNotContainsString('Demo1234!', $serialized);
        }
    }
}
