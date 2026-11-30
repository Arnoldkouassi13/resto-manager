<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\Trials\TrialDraft;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ReferenceDataSeeder::class);
        $this->seed(PermissionSeeder::class);

        config()->set('services.google.client_id', 'client-id');
        config()->set('services.google.client_secret', 'client-secret');
    }

    public function test_redirect_builds_a_pkce_authorization_url(): void
    {
        $response = $this->get(route('google.redirect'));

        $response->assertRedirect()
            ->assertSessionHas('google_oauth.state')
            ->assertSessionHas('google_oauth.code_verifier');

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth', $location);
        $this->assertSame('client-id', $query['client_id'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('openid email profile', $query['scope'] ?? null);
        $this->assertNotEmpty($query['code_challenge'] ?? null);
    }

    public function test_callback_creates_an_account_from_a_prepared_trial_draft(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token'], 200),
            'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
                'email' => 'awa@example.test',
                'email_verified' => true,
                'name' => 'Awa Koné',
            ], 200),
        ]);

        $state = 'state-1234567890';
        $verifier = str_repeat('v', 56);

        $response = $this->withSession([
            'google_oauth' => ['state' => $state, 'code_verifier' => $verifier],
            TrialDraft::SESSION_KEY => [
                'company_name' => 'Le Baobab',
                'owner_name' => 'Awa Koné',
                'email' => 'awa@example.test',
                'currency_code' => 'XOF',
                'timezone' => 'Africa/Abidjan',
                'locale' => 'fr',
                'products' => [
                    ['name' => 'Attiéké poisson', 'price_minor' => 1500, 'unit_code' => 'PC'],
                ],
                'settings' => [],
            ],
        ])->get(route('google.callback', ['code' => 'google-code', 'state' => $state]));

        $response->assertRedirect(route('dashboard'))
            ->assertSessionMissing(TrialDraft::SESSION_KEY);

        $this->assertDatabaseHas('users', ['email' => 'awa@example.test', 'name' => 'Awa Koné']);

        $tenant = Tenant::query()->where('slug', 'le-baobab')->firstOrFail();

        $this->assertDatabaseHas('products', [
            'tenant_id' => $tenant->getKey(),
            'name' => 'Attiéké poisson',
        ]);
    }

    public function test_callback_rejects_a_mismatched_state(): void
    {
        Http::fake();

        $this->withSession([
            'google_oauth' => ['state' => 'expected-state', 'code_verifier' => str_repeat('v', 56)],
        ])->get(route('google.callback', ['code' => 'google-code', 'state' => 'other-state']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_login_and_register_pages_offer_google_when_configured(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('googleEnabled', true)
                ->where('googleUrl', route('google.redirect')));

        $this->get(route('register'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('googleEnabled', true)
                ->where('googleUrl', route('google.redirect')));
    }

    public function test_login_and_register_pages_mark_google_unavailable_without_credentials(): void
    {
        config()->set('services.google.client_id', null);
        config()->set('services.google.client_secret', null);

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('googleEnabled', false));

        $this->get(route('register'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('googleEnabled', false));
    }
}
