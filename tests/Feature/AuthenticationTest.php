<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_login_screen_is_rendered(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('demoAccounts', [])
                ->where('canResetPassword', false));
    }

    public function test_active_member_can_authenticate(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $response = $this->post('/login', [
            'email' => $scenario['owner']->email,
            'password' => 'Demo1234!',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($scenario['owner']);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $scenario['owner']->id,
            'action' => 'auth.login',
        ]);
    }

    public function test_invalid_password_is_rejected(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->from('/login')
            ->post('/login', [
                'email' => $scenario['owner']->email,
                'password' => 'mauvais-mot-de-passe',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_suspended_user_cannot_authenticate(): void
    {
        $user = User::factory()->suspended()->create([
            'email' => 'suspendu@resto.test',
            'password' => Hash::make('Demo1234!'),
        ]);

        $this->from('/login')
            ->post('/login', [
                'email' => $user->email,
                'password' => 'Demo1234!',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_is_rate_limited(): void
    {
        config(['resto.security.login_max_attempts' => 2]);

        $scenario = $this->buildRestaurantScenario();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post('/login', [
                'email' => $scenario['owner']->email,
                'password' => 'incorrect',
            ]);
        }

        $this->from('/login')
            ->post('/login', [
                'email' => $scenario['owner']->email,
                'password' => 'incorrect',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->get('/login')
            ->assertRedirect('/dashboard');
    }

    public function test_user_can_logout(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->post('/logout')
            ->assertRedirect('/login');

        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $scenario['owner']->id,
            'action' => 'auth.logout',
        ]);
    }
}
