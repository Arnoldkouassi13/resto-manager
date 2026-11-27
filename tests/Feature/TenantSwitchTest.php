<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipStatus;
use App\Enums\TenantStatus;
use App\Models\Establishment;
use App\Models\Tenant;
use App\Models\TenantUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class TenantSwitchTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_member_can_switch_to_another_accessible_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->post('/switch/tenant', ['tenant_id' => $scenario['otherTenant']->id])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('tenant_id', $scenario['otherTenant']->id);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $scenario['manager']->id,
            'action' => 'tenant.switched',
            'tenant_id' => $scenario['otherTenant']->id,
        ]);
    }

    public function test_user_cannot_switch_to_a_tenant_without_membership(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->post('/switch/tenant', ['tenant_id' => $scenario['otherTenant']->id])
            ->assertStatus(403);
    }

    public function test_user_cannot_switch_to_a_suspended_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $suspended = $this->tenantBypass(function () use ($scenario): Tenant {
            $tenant = Tenant::factory()->create([
                'name' => 'Suspendue SARL',
                'slug' => 'suspendue-sarl',
                'status' => TenantStatus::Suspended->value,
            ]);

            TenantUser::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $scenario['manager']->id,
                'status' => MembershipStatus::Active->value,
                'is_owner' => false,
                'joined_at' => now(),
            ]);

            Establishment::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Suspendue — Site',
                'slug' => 'suspendue-site',
                'code' => 'SUS-SIT',
            ]);

            return $tenant;
        });

        $this->actingAs($scenario['manager'])
            ->post('/switch/tenant', ['tenant_id' => $suspended->id])
            ->assertStatus(403);
    }

    public function test_user_can_switch_to_an_assigned_establishment(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->from('/establishments')
            ->post('/switch/establishment', ['establishment_id' => $scenario['plateau']->id])
            ->assertRedirect('/establishments')
            ->assertSessionHas('establishment_id', $scenario['plateau']->id)
            ->assertSessionHas('success');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $scenario['cashier']->id,
            'action' => 'establishment.switched',
            'auditable_id' => $scenario['plateau']->id,
        ]);
    }

    public function test_user_cannot_switch_to_an_unassigned_establishment(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->post('/switch/establishment', ['establishment_id' => $scenario['cocody']->id])
            ->assertStatus(403);
    }

    public function test_switch_payload_is_validated(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['owner'])
            ->post('/switch/tenant', ['tenant_id' => 999999])
            ->assertSessionHasErrors('tenant_id');

        $this->actingAs($scenario['owner'])
            ->post('/switch/establishment', ['establishment_id' => 999999])
            ->assertSessionHasErrors('establishment_id');
    }
}
