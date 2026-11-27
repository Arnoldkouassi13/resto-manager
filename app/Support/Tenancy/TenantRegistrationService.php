<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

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
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TenantRegistrationService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * Crée un locataire autonome, son propriétaire et son premier établissement.
     *
     * @param  array{name: string, company_name: string, email: string, password: string}  $data
     * @return array{tenant: Tenant, user: User, membership: TenantUser, establishment: Establishment}
     */
    public function register(array $data): array
    {
        $email = Str::lower($data['email']);

        return $this->tenants->bypass(fn (): array => DB::transaction(function () use ($data, $email): array {
            $tenant = Tenant::query()->create([
                'name' => $data['company_name'],
                'slug' => $this->uniqueTenantSlug($data['company_name']),
                'legal_name' => $data['company_name'],
                'email' => $email,
                'country_code' => 'CI',
                'currency' => (string) config('resto.currency.code', 'XOF'),
                'timezone' => (string) config('resto.timezone', 'Africa/Abidjan'),
                'locale' => (string) config('resto.locale', 'fr'),
                'status' => TenantStatus::Trial->value,
                'plan_code' => 'starter',
                'trial_ends_at' => now()->addDays(14),
            ]);

            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $email,
                'password' => $data['password'],
                'status' => UserStatus::Active->value,
                'locale' => (string) config('resto.locale', 'fr'),
                'timezone' => (string) config('resto.timezone', 'Africa/Abidjan'),
                'email_verified_at' => now(),
                'last_login_at' => now(),
            ]);

            $establishment = Establishment::query()->create([
                'tenant_id' => $tenant->getKey(),
                'name' => Str::limit($data['company_name'], 100, '').' — Principal',
                'slug' => 'principal',
                'code' => 'PRINC-001',
                'type' => EstablishmentType::Restaurant->value,
                'country_code' => 'CI',
                'currency' => (string) config('resto.currency.code', 'XOF'),
                'timezone' => (string) config('resto.timezone', 'Africa/Abidjan'),
                'is_active' => true,
                'opened_at' => now(),
            ]);

            $membership = TenantUser::query()->create([
                'tenant_id' => $tenant->getKey(),
                'user_id' => $user->getKey(),
                'status' => MembershipStatus::Active->value,
                'is_owner' => true,
                'joined_at' => now(),
            ]);

            $roles = $this->provisionRoles($tenant);

            UserEstablishmentRole::query()->create([
                'tenant_id' => $tenant->getKey(),
                'user_id' => $user->getKey(),
                'establishment_id' => $establishment->getKey(),
                'role_id' => $roles['owner']->getKey(),
                'assigned_by' => $user->getKey(),
                'assigned_at' => now(),
            ]);

            $this->audit->log(
                action: 'auth.register',
                subject: $membership,
                newValues: [
                    'tenant_id' => $tenant->getKey(),
                    'user_id' => $user->getKey(),
                    'establishment_id' => $establishment->getKey(),
                ],
                metadata: ['email' => $email, 'company_name' => $data['company_name']],
                description: 'Inscription libre : entreprise, établissement initial et compte propriétaire créés.',
            );

            return compact('tenant', 'user', 'membership', 'establishment');
        }));
    }

    /**
     * @return array<string, Role>
     */
    private function provisionRoles(Tenant $tenant): array
    {
        $roles = [];

        foreach (config('roles', []) as $slug => $definition) {
            $role = Role::query()->create([
                'tenant_id' => $tenant->getKey(),
                'name' => (string) $definition['label'],
                'slug' => (string) $slug,
                'description' => (string) $definition['description'],
                'is_system' => true,
                'level' => (int) $definition['level'],
            ]);

            $permissionSlugs = $definition['permissions'];
            $permissionIds = in_array('*', $permissionSlugs, true)
                ? Permission::query()->pluck('id')->all()
                : Permission::query()->whereIn('slug', $permissionSlugs)->pluck('id')->all();

            $role->permissions()->syncWithPivotValues($permissionIds, ['tenant_id' => $tenant->getKey()]);
            $roles[$slug] = $role;
        }

        return $roles;
    }

    private function uniqueTenantSlug(string $companyName): string
    {
        $base = Str::limit(Str::slug($companyName), 70, '');

        if ($base === '') {
            $base = 'resto-manager';
        }

        $slug = $base;
        $suffix = 2;

        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
