<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_tables_are_present(): void
    {
        $tables = [
            'users',
            'tenants',
            'establishments',
            'tenant_users',
            'roles',
            'permissions',
            'role_permissions',
            'user_establishment_roles',
            'tenant_settings',
            'establishment_settings',
            'audit_logs',
            'personal_access_tokens',
            'migrations',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente du schéma.");
        }
    }

    public function test_tenant_unique_indexes_are_present(): void
    {
        $expectations = [
            'tenants' => 'tenants_slug_unique',
            'establishments' => 'establishments_tenant_slug_unique',
            'tenant_users' => 'tenant_users_user_tenant_unique',
            'roles' => 'roles_tenant_slug_unique',
            'user_establishment_roles' => 'uer_user_est_role_unique',
        ];

        foreach ($expectations as $table => $index) {
            $names = collect(Schema::getIndexes($table))->pluck('name')->all();

            $this->assertContains($index, $names, "L’index [{$index}] est absent de [{$table}].");
        }
    }

    public function test_composite_tenant_foreign_keys_are_present(): void
    {
        $columns = collect(Schema::getForeignKeys('user_establishment_roles'))
            ->pluck('columns')
            ->map(fn (array $foreignColumns) => array_values($foreignColumns))
            ->all();

        $this->assertContains(['user_id', 'tenant_id'], $columns);
        $this->assertContains(['establishment_id', 'tenant_id'], $columns);
        $this->assertContains(['role_id', 'tenant_id'], $columns);
    }

    public function test_currency_and_timezone_defaults_are_business_defaults(): void
    {
        $this->assertSame('XOF', config('resto.currency.code'));
        $this->assertSame(0, config('resto.currency.exponent'));
        $this->assertSame('Africa/Abidjan', config('resto.timezone'));
        $this->assertSame('fr', config('resto.locale'));
    }

    public function test_plan_catalogue_enforces_establishment_limits(): void
    {
        $this->assertSame(1, config('resto.plans.starter.max_establishments'));
        $this->assertGreaterThan(1, config('resto.plans.pro.max_establishments'));
        $this->assertFalse(config('resto.plans.starter.offline_sales'));
    }
}
