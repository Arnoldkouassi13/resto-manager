<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class TrialFlowTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ReferenceDataSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_guest_can_configure_a_trial_without_an_account(): void
    {
        $this->get(route('trial.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Trial')
                ->where('googleEnabled', false)
                ->where('defaultCurrency', 'XOF')
                ->has('units')
                ->has('currencies')
                ->has('timezones'));
    }

    public function test_authenticated_member_is_redirected_away_from_the_trial(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->get(route('trial.index'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_prepared_draft_is_validated_and_kept_in_session(): void
    {
        $response = $this->post(route('trial.prepare'), [
            'draft' => [
                'company_name' => 'Le Baobab',
                'owner_name' => 'Awa Koné',
                'email' => 'AWA@example.test',
                'currency_code' => 'XOF',
                'timezone' => 'Africa/Abidjan',
                'locale' => 'fr',
                'products' => [
                    ['name' => 'Attiéké poisson', 'price_minor' => 1500, 'unit_code' => 'PC'],
                ],
                'settings' => ['auto_print_receipt' => true, 'printer_paper_size' => '80mm'],
            ],
        ]);

        $response->assertRedirect()
            ->assertSessionHas('trial_draft.company_name', 'Le Baobab')
            ->assertSessionHas('trial_draft.email', 'awa@example.test')
            ->assertSessionHas('trial_draft.products.0.price_minor', 1500);
    }

    public function test_registration_imports_the_trial_draft_inside_the_new_tenant(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Awa Koné',
            'company_name' => 'Le Baobab',
            'email' => 'awa@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'draft' => [
                'company_name' => 'Le Baobab',
                'owner_name' => 'Awa Koné',
                'email' => 'awa@example.test',
                'currency_code' => 'XOF',
                'timezone' => 'Africa/Abidjan',
                'locale' => 'fr',
                'products' => [
                    ['name' => 'Attiéké poisson', 'price_minor' => 1500, 'unit_code' => 'PC', 'track_stock' => true],
                ],
                'settings' => [
                    'auto_print_receipt' => true,
                    'printer_paper_size' => '80mm',
                ],
            ],
        ])->assertRedirect(route('dashboard'));

        $tenant = Tenant::query()->where('slug', 'le-baobab')->firstOrFail();

        $this->assertDatabaseHas('products', [
            'tenant_id' => $tenant->getKey(),
            'name' => 'Attiéké poisson',
            'track_stock' => 1,
        ]);

        $this->assertDatabaseHas('product_prices', [
            'tenant_id' => $tenant->getKey(),
            'price_minor' => 1500,
            'currency_code' => 'XOF',
        ]);

        $receiptSetting = DB::table('establishment_settings')
            ->where('tenant_id', $tenant->getKey())
            ->where('key', 'auto_print_receipt')
            ->first();

        $this->assertNotNull($receiptSetting);
        $this->assertTrue(json_decode((string) $receiptSetting->value, true));

        $actions = DB::table('audit_logs')
            ->where('tenant_id', $tenant->getKey())
            ->pluck('action')
            ->all();

        $this->assertContains('trial.draft_imported', $actions);
    }
}
