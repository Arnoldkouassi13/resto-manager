<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_registration_screen_is_rendered(): void
    {
        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Register'));
    }

    public function test_authenticated_user_is_redirected_away_from_registration(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/register')
            ->assertRedirect('/dashboard');
    }

    public function test_guest_can_create_company_owner_and_first_establishment(): void
    {
        $this->seed(PermissionSeeder::class);

        $this->post('/register', [
            'name' => 'Nouvelle Propriétaire',
            'company_name' => 'Resto Test Inscription',
            'email' => 'Owner@Resto-Test.test',
            'password' => 'MotDePasse123!',
            'password_confirmation' => 'MotDePasse123!',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticated();

        $user = User::query()->where('email', 'owner@resto-test.test')->firstOrFail();
        $this->assertSame('Nouvelle Propriétaire', $user->name);
        $this->assertSame(UserStatus::Active->value, $user->status->value);
        $this->assertTrue(Hash::check('MotDePasse123!', (string) $user->password));

        $tenant = Tenant::query()->where('slug', 'resto-test-inscription')->firstOrFail();
        $this->assertSame('Resto Test Inscription', $tenant->name);
        $this->assertSame(TenantStatus::Trial->value, $tenant->status->value);
        $this->assertSame('starter', $tenant->plan_code);
        $this->assertNotNull($tenant->trial_ends_at);

        $this->assertDatabaseHas('tenant_users', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'is_owner' => 1,
        ]);
        $this->assertDatabaseHas('establishments', [
            'tenant_id' => $tenant->id,
            'slug' => 'principal',
            'code' => 'PRINC-001',
            'type' => 'restaurant',
            'is_active' => 1,
        ]);

        $ownerRoleId = DB::table('roles')
            ->where('tenant_id', $tenant->id)
            ->where('slug', 'owner')
            ->value('id');

        $this->assertNotNull($ownerRoleId);
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('user_establishment_roles', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role_id' => $ownerRoleId,
        ]);
        $this->assertSame(
            Permission::query()->count(),
            DB::table('role_permissions')->where('tenant_id', $tenant->id)->where('role_id', $ownerRoleId)->count(),
        );
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'action' => 'auth.register',
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard'));
    }

    public function test_duplicate_email_is_rejected_without_creating_tenant(): void
    {
        User::factory()->create(['email' => 'deja@resto.test']);

        $this->from('/register')
            ->post('/register', [
                'name' => 'Autre Propriétaire',
                'company_name' => 'Autre Entreprise',
                'email' => 'DEJA@resto.test',
                'password' => 'MotDePasse123!',
                'password_confirmation' => 'MotDePasse123!',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['email' => 'Cette adresse e-mail est déjà utilisée.']);

        $this->assertGuest();
        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_empty_payload_is_rejected_without_creating_tenant(): void
    {
        $this->from('/register')
            ->post('/register', [])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['name', 'company_name', 'email', 'password', 'password_confirmation']);

        $this->assertSame(0, Tenant::query()->count());
        $this->assertSame(0, User::query()->count());
    }

    public function test_password_confirmation_must_match(): void
    {
        $this->from('/register')
            ->post('/register', [
                'name' => 'Propriétaire Confirmation',
                'company_name' => 'Entreprise Confirmation',
                'email' => 'confirmation@resto.test',
                'password' => 'MotDePasse123!',
                'password_confirmation' => 'AutreMotDePasse123!',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['password' => 'La confirmation du mot de passe ne correspond pas.']);

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_registration_ignores_privileged_input(): void
    {
        $this->post('/register', [
            'name' => 'Propriétaire Simple',
            'company_name' => 'Entreprise Simple',
            'email' => 'simple@resto.test',
            'password' => 'MotDePasse123!',
            'password_confirmation' => 'MotDePasse123!',
            'is_platform_admin' => true,
            'status' => 'suspended',
            'plan_code' => 'enterprise',
        ])->assertRedirect('/dashboard');

        $user = User::query()->where('email', 'simple@resto.test')->firstOrFail();
        $this->assertFalse($user->isPlatformAdmin());
        $this->assertSame(UserStatus::Active->value, $user->status->value);

        $tenant = Tenant::query()->where('email', 'simple@resto.test')->firstOrFail();
        $this->assertSame('starter', $tenant->plan_code);
        $this->assertSame(1, DB::table('tenant_users')->where('tenant_id', $tenant->id)->count());
    }

    public function test_new_owner_is_isolated_from_existing_tenants(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->post('/register', [
            'name' => 'Propriétaire Isolé',
            'company_name' => 'Entreprise Isolée',
            'email' => 'isole@resto.test',
            'password' => 'MotDePasse123!',
            'password_confirmation' => 'MotDePasse123!',
        ])->assertRedirect('/dashboard');

        $newUser = User::query()->where('email', 'isole@resto.test')->firstOrFail();
        $this->assertSame(
            0,
            DB::table('tenant_users')
                ->where('tenant_id', $scenario['tenant']->id)
                ->where('user_id', $newUser->id)
                ->count(),
        );

        $this->post('/switch/tenant', ['tenant_id' => $scenario['tenant']->id])
            ->assertForbidden();
    }

    public function test_registration_is_rate_limited(): void
    {
        config([
            'resto.security.register_max_attempts' => 2,
            'resto.security.register_decay_seconds' => 60,
        ]);

        $payload = [
            'name' => 'Propriétaire Limité',
            'company_name' => 'Entreprise Limitée',
            'email' => ' limite@resto.test ',
            'password' => 'MotDePasse123!',
            'password_confirmation' => 'MotDePasse123!-incorrect',
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post('/register', $payload);
        }

        $this->post('/register', $payload)->assertStatus(429);

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_mfa_enforcement_sends_new_owner_to_setup(): void
    {
        config(['resto.security.enforce_mfa' => true]);

        $this->post('/register', [
            'name' => 'Propriétaire MFA',
            'company_name' => 'Entreprise MFA',
            'email' => 'mfa@resto.test',
            'password' => 'MotDePasse123!',
            'password_confirmation' => 'MotDePasse123!',
        ])->assertRedirect('/mfa/setup');

        $this->assertAuthenticated();
        $this->get('/dashboard')->assertRedirect('/mfa/setup');
    }
}
