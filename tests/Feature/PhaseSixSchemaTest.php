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

class PhaseSixSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    private const TABLES = [
        'suppliers',
        'stock_levels',
        'stock_lots',
        'stock_movements',
        'inventory_sessions',
        'inventory_counts',
        'transfers',
        'transfer_items',
        'purchase_orders',
        'purchase_order_items',
        'purchase_receipts',
        'purchase_receipt_items',
    ];

    private const CHECKS = [
        'stock_movements' => ['stock_movements_quantity_nonzero', 'stock_movements_document_required', 'stock_movements_cost_nonnegative'],
        'stock_lots' => ['stock_lots_quantity_nonnegative', 'stock_lots_cost_nonnegative'],
        'stock_levels' => ['stock_levels_quantity_nonnegative', 'stock_levels_reserved_nonnegative'],
        'inventory_sessions' => ['inventory_sessions_status_valid'],
        'inventory_counts' => ['inventory_counts_theoretical_nonnegative', 'inventory_counts_counted_nonnegative'],
        'transfers' => ['transfers_status_valid'],
        'transfer_items' => ['transfer_items_quantity_positive', 'transfer_items_received_bounded'],
        'purchase_orders' => ['purchase_orders_status_valid'],
        'purchase_order_items' => ['purchase_order_items_quantity_positive', 'purchase_order_items_received_bounded', 'purchase_order_items_price_nonnegative'],
        'purchase_receipt_items' => ['purchase_receipt_items_quantity_positive', 'purchase_receipt_items_price_nonnegative'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_twelve_phase_six_tables_exist_with_tenant_isolation(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), sprintf('La table %s doit exister.', $table));
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), sprintf('%s doit être cloisonnée.', $table));
        }
    }

    public function test_every_phase_six_table_has_a_composite_id_tenant_unique_index(): void
    {
        foreach (self::TABLES as $table) {
            $indexes = collect(Schema::getIndexes($table))
                ->first(fn ($index) => ($index['name'] ?? null) === $table.'_id_tenant_unique');

            $this->assertNotNull($indexes, sprintf('%s doit porter une clé (id, tenant_id).', $table));
            $this->assertSame(['id', 'tenant_id'], $indexes['columns']);
        }
    }

    public function test_required_references_and_status_checks_are_installed(): void
    {
        foreach (self::CHECKS as $table => $names) {
            $installed = $this->checkNames($table);

            foreach ($names as $name) {
                $this->assertContains($name, $installed, sprintf('%s est absente de %s.', $name, $table));
            }
        }
    }

    public function test_stock_scope_distinguishes_variants_and_movements_are_idempotent(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $unitId = (int) DB::table('units')->where('code', 'PC')->value('id');
        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'base_unit_id' => $unitId,
            'name' => 'Café',
            'slug' => 'cafe-stock-schema',
            'sku' => 'CAF-SCHEMA',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $variantId = DB::table('product_variants')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'name' => 'Grand',
            'sku' => 'CAF-SCHEMA-G',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([null, $variantId] as $variant) {
            DB::table('stock_levels')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'variant_id' => $variant,
                'variant_key' => $variant === null ? '' : (string) $variant,
                'unit_id' => $unitId,
                'quantity' => 1,
                'reserved_quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(2, DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->count());

        $movement = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'type' => 'adjustment_in',
            'quantity' => 1,
            'source_type' => 'manual',
            'source_id' => (int) $scenario['manager']->id,
            'reference' => 'AJU-SCHEMA-001',
            'idempotency_key' => 'phase6-schema-key',
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('stock_movements')->insert($movement);

        try {
            DB::table('stock_movements')->insert($movement);
            $this->fail('Une clé d’idempotence dupliquée doit être rejetée par la base.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('stock_movements')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', 'phase6-schema-key')
                ->count());
        }
    }

    /**
     * @return array<int, string>
     */
    private function checkNames(string $table): array
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $definition = DB::table('sqlite_master')->where('name', $table)->where('type', 'table')->value('sql');
            preg_match_all('/CONSTRAINT\s+`?([a-z0-9_]+)`?\s+CHECK/i', (string) $definition, $matches);

            return $matches[1];
        }

        return collect(DB::select(
            'SELECT CONSTRAINT_NAME as name FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = ?',
            [$table, 'CHECK'],
        ))->map(fn ($row) => (string) $row->name)->all();
    }
}
