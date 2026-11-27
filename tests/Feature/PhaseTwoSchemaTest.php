<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class PhaseTwoSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    /**
     * @var array<int, string>
     */
    private const BUSINESS_TABLES = [
        'attendances',
        'audit_logs',
        'cash_movements',
        'cash_sessions',
        'categories',
        'countries',
        'currencies',
        'devices',
        'employees',
        'establishment_settings',
        'establishments',
        'exchange_rates',
        'expense_categories',
        'expenses',
        'inventory_counts',
        'inventory_sessions',
        'kitchen_tickets',
        'mobile_money_payments',
        'order_items',
        'orders',
        'payments',
        'permissions',
        'personal_access_tokens',
        'plans',
        'product_prices',
        'product_variants',
        'production_orders',
        'products',
        'purchase_order_items',
        'purchase_orders',
        'purchase_receipt_items',
        'purchase_receipts',
        'recipe_items',
        'recipe_versions',
        'recipes',
        'refunds',
        'role_permissions',
        'roles',
        'sale_items',
        'sales',
        'stock_levels',
        'stock_lots',
        'stock_movements',
        'subscription_invoices',
        'suppliers',
        'sync_events',
        'tax_rates',
        'tenant_settings',
        'tenant_users',
        'tenants',
        'timezones',
        'transfer_items',
        'transfers',
        'treasury_accounts',
        'treasury_transactions',
        'unit_conversions',
        'units',
        'user_establishment_roles',
        'users',
    ];

    /**
     * Tables sans tenant_id : référentiels globaux, identité plateforme et tokens.
     *
     * @var array<int, string>
     */
    private const GLOBAL_TABLES = [
        'countries',
        'currencies',
        'exchange_rates',
        'timezones',
        'units',
        'unit_conversions',
        'tax_rates',
        'plans',
        'users',
        'tenants',
        'permissions',
        'personal_access_tokens',
    ];

    public function test_phase_two_business_tables_are_present(): void
    {
        $this->assertCount(59, self::BUSINESS_TABLES);

        foreach (self::BUSINESS_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente du schéma Phase 2.");
        }
    }

    public function test_reference_tables_are_global_and_business_tables_are_tenant_scoped(): void
    {
        foreach (self::GLOBAL_TABLES as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'tenant_id'), "La table globale [{$table}] ne doit pas avoir de tenant_id.");
        }

        foreach (array_diff(self::BUSINESS_TABLES, self::GLOBAL_TABLES) as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "La table [{$table}] doit être isolée par tenant_id.");
        }
    }

    public function test_phase_two_unique_indexes_are_present(): void
    {
        $expectations = [
            'stock_levels' => 'stock_levels_scope_variant_unique',
            'sales' => 'sales_tenant_idempotency_unique',
            'cash_sessions' => 'cash_sessions_opening_unique',
            'payments' => 'payments_id_tenant_unique',
            'employees' => 'employees_id_tenant_unique',
            'sync_events' => 'sync_events_tenant_idempotency_unique',
        ];

        foreach ($expectations as $table => $index) {
            $names = collect(Schema::getIndexes($table))->pluck('name')->all();

            $this->assertContains($index, $names, "L’index [{$index}] est absent de [{$table}].");
        }
    }

    public function test_phase_two_composite_foreign_keys_are_present(): void
    {
        $expectations = [
            'stock_lots' => ['stock_level_id', 'tenant_id'],
            'sale_items' => ['sale_id', 'tenant_id'],
            'payments' => ['sale_id', 'tenant_id'],
            'purchase_order_items' => ['purchase_order_id', 'tenant_id'],
            'recipe_items' => ['recipe_version_id', 'tenant_id'],
            'devices' => ['user_id', 'tenant_id'],
            'role_permissions' => ['role_id', 'tenant_id'],
        ];

        foreach ($expectations as $table => $expectedColumns) {
            $foreignKeys = collect(Schema::getForeignKeys($table))
                ->map(fn (array $foreignKey): array => array_values($foreignKey['columns']))
                ->all();

            $this->assertContains($expectedColumns, $foreignKeys, "La FK composite sur [{$table}] est absente.");
        }
    }

    public function test_accounting_pieces_keep_exchange_rate_and_sale_snapshots(): void
    {
        foreach (['sales', 'purchase_orders', 'purchase_receipts', 'expenses', 'refunds'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'exchange_rate'), "Le taux de change historique manque sur [{$table}].");
        }

        foreach (['tax_rate', 'recipe_snapshot_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('sale_items', $column), "L’instantané [{$column}] manque sur sale_items.");
        }
    }

    public function test_reference_data_seeder_is_complete_and_idempotent(): void
    {
        $this->seed(ReferenceDataSeeder::class);

        $this->assertDatabaseHas('countries', ['code' => 'CI', 'currency_code' => 'XOF', 'timezone' => 'Africa/Abidjan']);
        $this->assertDatabaseHas('currencies', ['code' => 'XOF', 'exponent' => 0]);
        $this->assertDatabaseHas('timezones', ['name' => 'Africa/Abidjan']);
        $this->assertDatabaseHas('units', ['code' => 'KG', 'dimension' => 'mass']);
        $this->assertDatabaseHas('plans', ['code' => 'starter', 'offline_sales' => false]);

        $this->assertSame(18.0, (float) DB::table('tax_rates')->where('country_code', 'CI')->where('code', 'TVA_NORMAL')->value('percentage'));
        $this->assertSame(9.0, (float) DB::table('tax_rates')->where('country_code', 'CI')->where('code', 'TVA_REDUIT')->value('percentage'));
        $this->assertSame(655.957, (float) DB::table('exchange_rates')->value('rate'));

        $tables = ['countries', 'currencies', 'exchange_rates', 'timezones', 'units', 'unit_conversions', 'tax_rates', 'plans'];
        $counts = fn (): array => collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();

        $before = $counts();
        $this->seed(ReferenceDataSeeder::class);

        $this->assertSame($before, $counts(), 'Le seeder de référence doit être idempotent.');
    }

    public function test_stock_quantity_cannot_become_negative(): void
    {
        $stockLevelId = $this->createStockLevel();

        $this->assertDatabaseHas('stock_levels', ['id' => $stockLevelId, 'quantity' => 0]);

        $this->expectException(QueryException::class);

        DB::table('stock_levels')->where('id', $stockLevelId)->update(['quantity' => -1]);
    }

    public function test_sale_idempotency_key_is_unique_per_tenant(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        $sale = [
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'number' => 'V-2026-0001',
            'status' => 'draft',
            'currency_code' => 'XOF',
            'idempotency_key' => 'offline-sale-001',
            'created_by' => $scenario['owner']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('sales')->insert($sale);
        $this->assertDatabaseHas('sales', ['tenant_id' => $sale['tenant_id'], 'idempotency_key' => $sale['idempotency_key']]);

        $otherTenantSale = array_merge($sale, [
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'number' => 'V-2026-0002',
            'created_by' => $scenario['manager']->id,
        ]);
        DB::table('sales')->insert($otherTenantSale);
        $this->assertDatabaseHas('sales', ['tenant_id' => $otherTenantSale['tenant_id'], 'idempotency_key' => $sale['idempotency_key']]);

        $this->expectException(QueryException::class);

        DB::table('sales')->insert(array_merge($sale, ['number' => 'V-2026-0003']));
    }

    private function createStockLevel(): int
    {
        $this->seed(ReferenceDataSeeder::class);

        $scenario = $this->buildRestaurantScenario();
        $now = now();
        $unitId = (int) DB::table('units')->where('code', 'PC')->value('id');

        $categoryId = DB::table('categories')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'name' => 'Plats',
            'slug' => 'plats',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'category_id' => $categoryId,
            'base_unit_id' => $unitId,
            'name' => 'Attiéké',
            'slug' => 'attieke',
            'track_stock' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('stock_levels')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'quantity' => 0,
            'reserved_quantity' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
