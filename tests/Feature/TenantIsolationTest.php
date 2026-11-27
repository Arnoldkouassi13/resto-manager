<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\CrossTenantAccessException;
use App\Exceptions\TenantContextMissingException;
use App\Models\Establishment;
use App\Models\Role;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use BuildsTenantScenario, RefreshDatabase;

    public function test_global_scope_only_returns_the_active_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $context = app(TenantContext::class);

        $context->setTenant($scenario['tenant']);

        $establishmentIds = Establishment::query()->pluck('id')->all();

        $this->assertContains($scenario['plateau']->id, $establishmentIds);
        $this->assertContains($scenario['cocody']->id, $establishmentIds);
        $this->assertNotContains($scenario['otherEstablishment']->id, $establishmentIds);
        $this->assertSame(9, Role::query()->count());

        $context->setTenant($scenario['otherTenant']);

        $this->assertSame([$scenario['otherEstablishment']->id], Establishment::query()->pluck('id')->all());
    }

    public function test_query_without_tenant_context_is_refused(): void
    {
        $this->buildRestaurantScenario();

        app(TenantContext::class)->clear();

        $this->expectException(TenantContextMissingException::class);

        Establishment::query()->count();
    }

    public function test_creating_a_tenant_model_without_context_is_refused(): void
    {
        $scenario = $this->buildRestaurantScenario();

        app(TenantContext::class)->clear();

        $this->expectException(TenantContextMissingException::class);

        Establishment::factory()->create([
            'tenant_id' => $scenario['tenant']->id,
            'slug' => 'sans-contexte',
            'code' => 'SANS-CTX',
        ]);
    }

    public function test_creating_a_model_for_another_tenant_is_refused(): void
    {
        $scenario = $this->buildRestaurantScenario();

        app(TenantContext::class)->setTenant($scenario['tenant']);

        $this->expectException(CrossTenantAccessException::class);

        Establishment::factory()->create([
            'tenant_id' => $scenario['otherTenant']->id,
            'slug' => 'intrus',
            'code' => 'INTRUS',
        ]);
    }

    public function test_tenant_id_is_immutable_after_creation(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $context = app(TenantContext::class);

        $establishment = $this->tenantBypass(
            fn () => Establishment::query()->findOrFail($scenario['plateau']->id),
        );

        $context->setTenant($scenario['tenant']);
        $establishment->tenant_id = $scenario['otherTenant']->id;

        $this->expectException(\LogicException::class);

        $establishment->save();
    }

    public function test_composite_foreign_key_rejects_cross_tenant_assignment(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->expectException(QueryException::class);

        DB::table('user_establishment_roles')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'user_id' => $scenario['owner']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'role_id' => $scenario['roles']['owner']->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_permissions_are_scoped_to_the_active_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $context = app(TenantContext::class);

        $context->setTenant($scenario['tenant']);

        $this->assertTrue($scenario['owner']->hasPermission('establishments.manage'));
        $this->assertTrue($scenario['manager']->hasPermission('establishments.manage'));
        $this->assertTrue($scenario['manager']->hasPermission('audit.view'));
        $this->assertTrue($scenario['cashier']->hasPermission('sales.create'));
        $this->assertFalse($scenario['cashier']->hasPermission('establishments.manage'));
        $this->assertFalse($scenario['cashier']->hasPermission('audit.view'));

        $context->setTenant($scenario['otherTenant']);

        $this->assertFalse($scenario['owner']->hasPermission('establishments.manage'));
        $this->assertTrue($scenario['manager']->hasPermission('establishments.manage'));
    }

    public function test_accessible_establishments_are_limited_to_assignments(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $context = app(TenantContext::class);

        $context->setTenant($scenario['tenant']);

        $ownerIds = $scenario['owner']->accessibleEstablishmentIds($scenario['tenant']);
        sort($ownerIds);

        $expected = [$scenario['plateau']->id, $scenario['cocody']->id];
        sort($expected);

        $this->assertSame($expected, $ownerIds);
        $this->assertSame(
            [$scenario['plateau']->id],
            $scenario['cashier']->accessibleEstablishmentIds($scenario['tenant']),
        );
    }
}
