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
use App\Support\Catalog\CatalogKeys;
use App\Support\Settings\SettingCatalog;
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
     * @param  array{name: string, company_name: string, email: string, password: string, draft?: array<string, mixed>}  $data
     * @return array{tenant: Tenant, user: User, membership: TenantUser, establishment: Establishment}
     */
    public function register(array $data): array
    {
        $email = Str::lower($data['email']);
        $draft = isset($data['draft']) && is_array($data['draft']) ? $data['draft'] : [];

        return $this->tenants->bypass(fn (): array => DB::transaction(function () use ($data, $email, $draft): array {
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

            if ($draft !== []) {
                $this->importDraft($tenant, $establishment, $draft);
            }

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

    /**
     * Importe le brouillon configuré pendant l’essai, sans jamais écrire avant
     * la création effective du locataire. Toutes les valeurs ont déjà été
     * validées par TrialDraft côté serveur.
     *
     * @param  array<string, mixed>  $draft
     */
    private function importDraft(Tenant $tenant, Establishment $establishment, array $draft): void
    {
        $currencyCode = strtoupper((string) ($draft['currency_code'] ?? '')) ?: (string) config('resto.currency.code', 'XOF');
        $timezone = (string) ($draft['timezone'] ?? '') ?: (string) config('resto.timezone', 'Africa/Abidjan');
        $locale = (string) ($draft['locale'] ?? '') ?: (string) config('resto.locale', 'fr');

        $establishment->forceFill(['currency' => $currencyCode, 'timezone' => $timezone])->save();
        $tenant->forceFill(['currency' => $currencyCode, 'timezone' => $timezone, 'locale' => $locale])->save();

        $unitIds = DB::table('units')->pluck('id', 'code');
        $importedProducts = 0;

        foreach (($draft['products'] ?? []) as $index => $product) {
            if (! is_array($product)) {
                continue;
            }

            $name = trim((string) ($product['name'] ?? ''));
            $unitCode = strtoupper((string) ($product['unit_code'] ?? ''));

            if ($name === '' || ! isset($unitIds[$unitCode])) {
                continue;
            }

            $isService = (bool) ($product['is_service'] ?? false);
            $slug = Str::slug($name).'-'.($index + 1);

            $productId = DB::table('products')->insertGetId([
                'tenant_id' => $tenant->getKey(),
                'category_id' => null,
                'base_unit_id' => (int) $unitIds[$unitCode],
                'name' => $name,
                'slug' => $slug !== '' ? $slug : 'produit-'.($index + 1),
                'sku' => sprintf('ESS-%04d', $index + 1),
                'description' => null,
                'is_service' => $isService,
                'track_stock' => $isService ? false : (bool) ($product['track_stock'] ?? true),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('product_prices')->insert([
                'tenant_id' => $tenant->getKey(),
                'product_id' => $productId,
                'variant_id' => null,
                'establishment_id' => $establishment->getKey(),
                'currency_code' => $currencyCode,
                'price_minor' => max(0, (int) ($product['price_minor'] ?? 0)),
                'cost_minor' => null,
                'tax_rate_id' => null,
                'effective_at' => null,
                'is_active' => true,
                'price_scope_key' => CatalogKeys::priceScopeKey(null, $establishment->getKey(), $currencyCode, null),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $importedProducts++;
        }

        $importedSettings = 0;

        foreach (($draft['settings'] ?? []) as $key => $value) {
            if (! is_string($key) || ! in_array($key, SettingCatalog::keys(), true)) {
                continue;
            }

            $definition = SettingCatalog::definition($key);

            DB::table('establishment_settings')->insert([
                'tenant_id' => $tenant->getKey(),
                'establishment_id' => $establishment->getKey(),
                'key' => $key,
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'value_type' => $definition['type'],
                'group_name' => $definition['group'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $importedSettings++;
        }

        $this->audit->log(
            'trial.draft_imported',
            $establishment,
            [],
            ['products' => $importedProducts, 'settings' => $importedSettings],
            [
                'tenant_id' => $tenant->getKey(),
                'establishment_id' => $establishment->getKey(),
            ],
            'Brouillon de l’essai importé dans le nouvel espace.',
        );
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
