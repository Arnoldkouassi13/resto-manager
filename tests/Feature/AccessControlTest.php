<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/establishments')->assertRedirect('/login');
        $this->get('/team')->assertRedirect('/login');
        $this->get('/system')->assertRedirect('/login');
    }

    public function test_owner_sees_the_dashboard_with_real_statistics(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('stats.establishments', 2)
                ->where('stats.members', 3)
                ->where('stats.roles', 9)
                ->where('stats.permissions', 46)
                ->where('can.view_establishments', true)
                ->where('can.manage_establishments', true)
                ->where('can.view_users', true)
                ->where('can.view_audit', true)
                ->has('establishments', 2)
                ->has('health.checks', 6)
                ->where('tenant.name', 'Le Baobab'));
    }

    public function test_cashier_can_open_dashboard_but_not_management_pages(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('can.view_establishments', false)
                ->where('can.view_users', false)
                ->where('can.view_audit', false)
                ->has('auth.permissions', 14));

        foreach (['/establishments', '/team', '/system'] as $path) {
            $this->actingAs($scenario['cashier'])
                ->get($path)
                ->assertStatus(403)
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Errors/Error')
                    ->where('status', 403));
        }
    }

    public function test_manager_can_open_organisation_and_diagnostic_pages(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->get('/establishments')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Establishments/Index')
                ->where('summary.total', 2)
                ->where('canManage', true)
                ->has('establishments', 2));

        $this->actingAs($scenario['manager'])
            ->get('/team')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Team/Index')
                ->where('summary.members', 3)
                ->where('canManage', true)
                ->has('members.data', 3)
                ->has('roles', 9));

        $this->actingAs($scenario['manager'])
            ->get('/system')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('System/Index')
                ->has('health.checks', 6)
                ->has('security', 7)
                ->has('extensions', 7)
                ->where('database.driver', config('database.default')));
    }

    public function test_suspended_user_is_logged_out_by_the_active_middleware(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $scenario['cashier']->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($scenario['cashier'])
            ->get('/dashboard')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_platform_admin_bypasses_permission_checks(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $admin = User::factory()->create([
            'name' => 'Admin Plateforme',
            'email' => 'admin@resto.test',
            'is_platform_admin' => true,
        ]);

        $this->tenantBypass(function () use ($scenario, $admin): void {
            $scenario['tenant']->users()->attach($admin->id, [
                'status' => 'active',
                'is_owner' => false,
                'joined_at' => now(),
            ]);
        });

        $this->actingAs($admin)
            ->get('/system')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('System/Index'));
    }
}
