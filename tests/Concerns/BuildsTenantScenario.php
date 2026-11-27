<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\EstablishmentType;
use App\Enums\MembershipStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Establishment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserEstablishmentRole;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Hash;

trait BuildsTenantScenario
{
    /**
     * Construit deux entreprises isolées, leurs rôles et trois comptes.
     *
     * @return array{
     *     tenant: Tenant,
     *     otherTenant: Tenant,
     *     roles: array<string, Role>,
     *     otherRoles: array<string, Role>,
     *     plateau: Establishment,
     *     cocody: Establishment,
     *     otherEstablishment: Establishment,
     *     owner: User,
     *     manager: User,
     *     cashier: User
     * }
     */
    protected function buildRestaurantScenario(): array
    {
        $this->seed(PermissionSeeder::class);

        return $this->tenantBypass(function (): array {
            $tenant = Tenant::factory()->create([
                'name' => 'Le Baobab',
                'slug' => 'le-baobab',
                'status' => TenantStatus::Active->value,
            ]);

            $otherTenant = Tenant::factory()->create([
                'name' => 'Chez Awa',
                'slug' => 'chez-awa',
                'status' => TenantStatus::Active->value,
            ]);

            $roles = $this->createRolesFor($tenant);
            $otherRoles = $this->createRolesFor($otherTenant);

            $plateau = Establishment::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Le Baobab — Plateau',
                'slug' => 'le-baobab-plateau',
                'code' => 'BAO-PLT',
                'type' => EstablishmentType::Restaurant->value,
            ]);

            $cocody = Establishment::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Le Baobab — Cocody',
                'slug' => 'le-baobab-cocody',
                'code' => 'BAO-COC',
                'type' => EstablishmentType::Lounge->value,
            ]);

            $otherEstablishment = Establishment::factory()->create([
                'tenant_id' => $otherTenant->id,
                'name' => 'Chez Awa — Marcory',
                'slug' => 'chez-awa-marcory',
                'code' => 'AWA-MRC',
            ]);

            $owner = $this->createUser('Awa Koné', 'owner@resto.test');
            $manager = $this->createUser('Yao Kouassi', 'manager@resto.test');
            $cashier = $this->createUser('Fatou Diallo', 'cashier@resto.test');

            $this->membership($tenant, $owner, true);
            $this->membership($tenant, $manager, false);
            $this->membership($tenant, $cashier, false);
            $this->membership($otherTenant, $manager, false);

            $this->assign($tenant, $owner, $plateau, $roles['owner']);
            $this->assign($tenant, $owner, $cocody, $roles['owner']);
            $this->assign($tenant, $manager, $plateau, $roles['manager']);
            $this->assign($tenant, $cashier, $plateau, $roles['cashier']);
            $this->assign($otherTenant, $manager, $otherEstablishment, $otherRoles['manager']);

            return compact(
                'tenant',
                'otherTenant',
                'roles',
                'otherRoles',
                'plateau',
                'cocody',
                'otherEstablishment',
                'owner',
                'manager',
                'cashier',
            );
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function tenantBypass(callable $callback): mixed
    {
        return app(TenantContext::class)->bypass($callback);
    }

    /**
     * @return array<string, Role>
     */
    private function createRolesFor(Tenant $tenant): array
    {
        $roles = [];

        foreach (config('roles', []) as $slug => $definition) {
            $role = Role::query()->create([
                'tenant_id' => $tenant->id,
                'name' => $definition['label'],
                'slug' => $slug,
                'description' => $definition['description'],
                'is_system' => true,
                'level' => $definition['level'],
            ]);

            $permissionIds = in_array('*', $definition['permissions'], true)
                ? Permission::query()->pluck('id')->all()
                : Permission::query()->whereIn('slug', $definition['permissions'])->pluck('id')->all();

            $role->permissions()->syncWithPivotValues($permissionIds, ['tenant_id' => $tenant->id]);
            $roles[$slug] = $role;
        }

        return $roles;
    }

    private function createUser(string $name, string $email): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('Demo1234!'),
            'status' => UserStatus::Active->value,
        ]);
    }

    private function membership(Tenant $tenant, User $user, bool $isOwner): TenantUser
    {
        return TenantUser::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::Active->value,
            'is_owner' => $isOwner,
            'joined_at' => now()->subMonth(),
        ]);
    }

    private function assign(Tenant $tenant, User $user, Establishment $establishment, Role $role): UserEstablishmentRole
    {
        return UserEstablishmentRole::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'establishment_id' => $establishment->id,
            'role_id' => $role->id,
            'assigned_at' => now(),
        ]);
    }
}
