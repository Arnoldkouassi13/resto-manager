<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_health_endpoint_is_public(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
            ])
            ->assertJsonStructure(['status', 'timestamp']);
    }

    public function test_me_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_me_endpoint_returns_the_authenticated_user_and_tenants(): void
    {
        $scenario = $this->buildRestaurantScenario();

        Sanctum::actingAs($scenario['manager']);

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'manager@resto.test')
            ->assertJsonPath('data.user.is_platform_admin', false)
            ->assertJsonCount(2, 'data.tenants')
            ->assertJsonFragment(['slug' => 'le-baobab'])
            ->assertJsonFragment(['slug' => 'chez-awa']);
    }

    public function test_me_endpoint_only_lists_active_memberships(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->tenantBypass(function () use ($scenario): void {
            $scenario['otherTenant']->users()->updateExistingPivot($scenario['manager']->id, [
                'status' => 'suspended',
            ]);
        });

        Sanctum::actingAs($scenario['manager']);

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonCount(1, 'data.tenants')
            ->assertJsonMissing(['slug' => 'chez-awa']);
    }
}
