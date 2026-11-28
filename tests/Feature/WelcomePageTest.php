<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class WelcomePageTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_guest_sees_the_public_landing_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Welcome')
                ->where('trialUrl', route('trial.index'))
                ->where('loginUrl', route('login')));
    }

    public function test_authenticated_member_is_redirected_to_the_dashboard(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->get('/')
            ->assertRedirect(route('dashboard'));
    }
}
