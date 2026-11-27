<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        ['table' => 'stock_movements', 'name' => 'stock_movements_quantity_nonzero', 'expression' => 'quantity <> 0'],
        ['table' => 'stock_movements', 'name' => 'stock_movements_document_required', 'expression' => "source_type IS NOT NULL AND source_id IS NOT NULL AND reference IS NOT NULL AND reference <> ''"],
        ['table' => 'stock_movements', 'name' => 'stock_movements_cost_nonnegative', 'expression' => 'unit_cost_minor IS NULL OR unit_cost_minor >= 0'],
        ['table' => 'stock_lots', 'name' => 'stock_lots_cost_nonnegative', 'expression' => 'unit_cost_minor IS NULL OR unit_cost_minor >= 0'],
        ['table' => 'inventory_sessions', 'name' => 'inventory_sessions_status_valid', 'expression' => "status IN ('open', 'counted', 'closed')"],
        ['table' => 'transfers', 'name' => 'transfers_status_valid', 'expression' => "status IN ('draft', 'shipped', 'received', 'cancelled')"],
        ['table' => 'purchase_orders', 'name' => 'purchase_orders_status_valid', 'expression' => "status IN ('draft', 'ordered', 'partially_received', 'received', 'cancelled')"],
        ['table' => 'transfer_items', 'name' => 'transfer_items_quantity_positive', 'expression' => 'quantity > 0'],
        ['table' => 'transfer_items', 'name' => 'transfer_items_received_bounded', 'expression' => 'received_quantity <= quantity'],
        ['table' => 'purchase_order_items', 'name' => 'purchase_order_items_quantity_positive', 'expression' => 'quantity > 0'],
        ['table' => 'purchase_order_items', 'name' => 'purchase_order_items_received_bounded', 'expression' => 'received_quantity <= quantity'],
        ['table' => 'purchase_order_items', 'name' => 'purchase_order_items_price_nonnegative', 'expression' => 'unit_price_minor >= 0'],
        ['table' => 'purchase_receipt_items', 'name' => 'purchase_receipt_items_quantity_positive', 'expression' => 'quantity > 0'],
        ['table' => 'purchase_receipt_items', 'name' => 'purchase_receipt_items_price_nonnegative', 'expression' => 'unit_price_minor >= 0'],
    ];

    /**
     * @var array<int, array{table: string, name: string, columns: array<int, string>}>
     */
    private const TENANT_ID_UNIQUES = [
        ['table' => 'stock_lots', 'name' => 'stock_lots_id_tenant_unique', 'columns' => ['id', 'tenant_id']],
        ['table' => 'stock_movements', 'name' => 'stock_movements_id_tenant_unique', 'columns' => ['id', 'tenant_id']],
        ['table' => 'inventory_counts', 'name' => 'inventory_counts_id_tenant_unique', 'columns' => ['id', 'tenant_id']],
        ['table' => 'transfer_items', 'name' => 'transfer_items_id_tenant_unique', 'columns' => ['id', 'tenant_id']],
        ['table' => 'purchase_receipt_items', 'name' => 'purchase_receipt_items_id_tenant_unique', 'columns' => ['id', 'tenant_id']],
    ];

    public function up(): void
    {
        Schema::table('stock_levels', function (Blueprint $table): void {
            $table->string('variant_key', 40)->default('')->after('variant_id');
        });

        // Une clé textuelle évite l'unicité multiple des NULL et rend la variante
        // réellement discriminante dans la portée du niveau de stock.
        DB::table('stock_levels')->update([
            'variant_key' => DB::raw("COALESCE(CAST(variant_id AS CHAR), '')"),
        ]);

        Schema::table('stock_levels', function (Blueprint $table): void {
            $table->dropUnique('stock_levels_scope_unique');
            $table->unique(
                ['tenant_id', 'establishment_id', 'product_id', 'unit_id', 'variant_key'],
                'stock_levels_scope_variant_unique',
            );
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('idempotency_key', 120)->nullable()->after('reference');
            $table->unsignedBigInteger('unit_cost_minor')->nullable()->after('idempotency_key');
            $table->unique(['tenant_id', 'idempotency_key'], 'stock_movements_idempotency_unique');
        });

        Schema::table('stock_lots', function (Blueprint $table): void {
            $table->unsignedBigInteger('unit_cost_minor')->nullable()->after('quantity');
        });

        foreach (self::TENANT_ID_UNIQUES as $unique) {
            Schema::table($unique['table'], function (Blueprint $table) use ($unique): void {
                $table->unique($unique['columns'], $unique['name']);
            });
        }

        foreach (self::CHECKS as $check) {
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s)',
                $check['table'],
                $check['name'],
                $check['expression'],
            ));
        }
    }

    public function down(): void
    {
        $dropCheck = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        foreach (array_reverse(self::TENANT_ID_UNIQUES) as $unique) {
            Schema::table($unique['table'], function (Blueprint $table) use ($unique): void {
                $table->dropUnique($unique['name']);
            });
        }

        Schema::table('stock_lots', function (Blueprint $table): void {
            $table->dropColumn('unit_cost_minor');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropUnique('stock_movements_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'unit_cost_minor']);
        });

        $duplicateScopes = DB::table('stock_levels')
            ->select('tenant_id', 'establishment_id', 'product_id', 'unit_id')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('tenant_id', 'establishment_id', 'product_id', 'unit_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicateScopes) {
            throw new RuntimeException('Rollback impossible : des niveaux de stock distincts utilisent la même variante.');
        }

        Schema::table('stock_levels', function (Blueprint $table): void {
            $table->dropUnique('stock_levels_scope_variant_unique');
            $table->unique(
                ['tenant_id', 'establishment_id', 'product_id', 'unit_id'],
                'stock_levels_scope_unique',
            );
            $table->dropColumn('variant_key');
        });
    }
};
