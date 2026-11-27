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
        ['table' => 'dining_tables', 'name' => 'dining_tables_capacity_nonnegative', 'expression' => 'capacity >= 0'],
        ['table' => 'station_ticket_items', 'name' => 'station_ticket_items_quantity_positive', 'expression' => 'quantity > 0'],
        ['table' => 'payment_allocations', 'name' => 'payment_allocations_amount_nonnegative', 'expression' => 'amount_minor >= 0'],
        ['table' => 'document_sequences', 'name' => 'document_sequences_last_number_nonnegative', 'expression' => 'last_number >= 0'],
        ['table' => 'print_jobs', 'name' => 'print_jobs_attempts_nonnegative', 'expression' => 'attempts >= 0'],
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
