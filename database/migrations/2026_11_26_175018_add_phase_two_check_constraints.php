<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        ['table' => 'stock_levels', 'name' => 'stock_levels_quantity_nonnegative', 'expression' => 'quantity >= 0'],
        ['table' => 'stock_levels', 'name' => 'stock_levels_reserved_nonnegative', 'expression' => 'reserved_quantity >= 0'],
        ['table' => 'stock_lots', 'name' => 'stock_lots_quantity_nonnegative', 'expression' => 'quantity >= 0'],
        ['table' => 'inventory_counts', 'name' => 'inventory_counts_theoretical_nonnegative', 'expression' => 'theoretical_quantity >= 0'],
        ['table' => 'inventory_counts', 'name' => 'inventory_counts_counted_nonnegative', 'expression' => 'counted_quantity >= 0'],
        ['table' => 'order_items', 'name' => 'order_items_quantity_nonnegative', 'expression' => 'quantity >= 0'],
        ['table' => 'sale_items', 'name' => 'sale_items_quantity_nonnegative', 'expression' => 'quantity >= 0'],
        ['table' => 'sales', 'name' => 'sales_totals_nonnegative', 'expression' => 'subtotal_minor >= 0 AND tax_minor >= 0 AND discount_minor >= 0 AND total_minor >= 0'],
        ['table' => 'payments', 'name' => 'payments_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'refunds', 'name' => 'refunds_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'cash_movements', 'name' => 'cash_movements_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'expenses', 'name' => 'expenses_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'treasury_transactions', 'name' => 'treasury_transactions_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'exchange_rates', 'name' => 'exchange_rates_rate_positive', 'expression' => 'rate > 0'],
        ['table' => 'unit_conversions', 'name' => 'unit_conversions_factor_positive', 'expression' => 'factor > 0'],
        ['table' => 'tax_rates', 'name' => 'tax_rates_percentage_range', 'expression' => 'percentage >= 0 AND percentage <= 100'],
    ];

    public function up(): void
    {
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
        $template = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($template, $check['table'], $check['name']));
        }
    }
};
