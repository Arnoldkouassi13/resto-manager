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
        [
            'table' => 'sales',
            'name' => 'sales_status_valid',
            'expression' => "status IN ('draft', 'validated', 'refunded', 'cancelled')",
        ],
        [
            'table' => 'sales',
            'name' => 'sales_validation_state_valid',
            'expression' => "(status IN ('validated', 'refunded') AND validated_at IS NOT NULL) OR (status IN ('draft', 'cancelled') AND validated_at IS NULL)",
        ],
        [
            'table' => 'sales',
            'name' => 'sales_totals_coherent',
            'expression' => 'total_minor = subtotal_minor + tax_minor - discount_minor AND discount_minor <= subtotal_minor + tax_minor',
        ],
        [
            'table' => 'payments',
            'name' => 'payments_method_valid',
            'expression' => "method IN ('cash', 'card', 'mobile_money')",
        ],
        [
            'table' => 'payments',
            'name' => 'payments_status_valid',
            'expression' => "status IN ('pending', 'confirmed', 'failed', 'cancelled', 'refunded')",
        ],
        [
            'table' => 'payments',
            'name' => 'payments_confirmation_state_valid',
            'expression' => "(status IN ('confirmed', 'refunded') AND confirmed_at IS NOT NULL) OR (status IN ('pending', 'failed', 'cancelled') AND confirmed_at IS NULL)",
        ],
        [
            'table' => 'refunds',
            'name' => 'refunds_status_valid',
            'expression' => "status IN ('pending', 'processed', 'failed')",
        ],
        [
            'table' => 'refunds',
            'name' => 'refunds_processed_state_valid',
            'expression' => "(status = 'processed' AND processed_at IS NOT NULL) OR (status IN ('pending', 'failed') AND processed_at IS NULL)",
        ],
        [
            'table' => 'cash_sessions',
            'name' => 'cash_sessions_status_valid',
            'expression' => "status IN ('open', 'closed')",
        ],
        [
            'table' => 'cash_sessions',
            'name' => 'cash_sessions_closure_state_valid',
            'expression' => "(status = 'open' AND closed_at IS NULL) OR (status = 'closed' AND closed_at IS NOT NULL)",
        ],
        [
            'table' => 'cash_sessions',
            'name' => 'cash_sessions_balances_nonnegative',
            'expression' => 'opening_balance_minor >= 0 AND theoretical_balance_minor >= 0 AND (counted_balance_minor IS NULL OR counted_balance_minor >= 0)',
        ],
        [
            'table' => 'cash_movements',
            'name' => 'cash_movements_type_valid',
            'expression' => "type IN ('in', 'out')",
        ],
        [
            'table' => 'documents',
            'name' => 'documents_type_valid',
            'expression' => "type IN ('receipt', 'invoice', 'bill', 'kitchen_ticket', 'bar_ticket', 'supplier_order', 'reception', 'refund', 'other')",
        ],
        [
            'table' => 'documents',
            'name' => 'documents_status_valid',
            'expression' => "status IN ('draft', 'issued', 'printed', 'cancelled')",
        ],
        [
            'table' => 'documents',
            'name' => 'documents_issue_state_valid',
            'expression' => "(status = 'draft' AND issued_at IS NULL) OR (status IN ('issued', 'printed', 'cancelled') AND issued_at IS NOT NULL)",
        ],
        [
            'table' => 'print_jobs',
            'name' => 'print_jobs_status_valid',
            'expression' => "status IN ('queued', 'printing', 'printed', 'failed', 'cancelled')",
        ],
        [
            'table' => 'mobile_money_payments',
            'name' => 'mobile_money_payments_status_valid',
            'expression' => "status IN ('pending', 'confirmed', 'failed', 'cancelled')",
        ],
        [
            'table' => 'mobile_money_payments',
            'name' => 'mobile_money_payments_confirmation_state_valid',
            'expression' => "(status IN ('confirmed') AND confirmed_at IS NOT NULL) OR (status IN ('pending', 'failed', 'cancelled') AND confirmed_at IS NULL)",
        ],
    ];

    public function up(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_establishment_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'open' THEN establishment_id ELSE NULL END")
                ->after('status');
            $table->unique(['tenant_id', 'open_establishment_id'], 'cash_sessions_one_open_scope_unique');
            $table->index(['tenant_id', 'establishment_id', 'status'], 'cash_sessions_scope_status_idx');
        });

        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->index(['tenant_id', 'cash_session_id', 'type'], 'cash_movements_session_type_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['tenant_id', 'sale_id', 'status'], 'payments_tenant_sale_status_idx');
        });

        Schema::table('refunds', function (Blueprint $table): void {
            $table->index(['tenant_id', 'payment_id'], 'refunds_tenant_payment_idx');
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->index(['tenant_id', 'source_type', 'source_id'], 'documents_tenant_source_idx');
        });

        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->index(['tenant_id', 'document_id'], 'print_jobs_tenant_document_idx');
        });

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

        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->dropIndex('print_jobs_tenant_document_idx');
        });
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_tenant_source_idx');
        });
        Schema::table('refunds', function (Blueprint $table): void {
            $table->dropIndex('refunds_tenant_payment_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_tenant_sale_status_idx');
        });
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->dropIndex('cash_movements_session_type_idx');
        });
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->dropUnique('cash_sessions_one_open_scope_unique');
            $table->dropIndex('cash_sessions_scope_status_idx');
            $table->dropColumn('open_establishment_id');
        });
    }
};
