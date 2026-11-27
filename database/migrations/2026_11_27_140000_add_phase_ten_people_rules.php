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
            'table' => 'employees',
            'name' => 'employees_status_valid',
            'expression' => "status IN ('active', 'inactive')",
        ],
        [
            'table' => 'employees',
            'name' => 'employees_dates_coherent',
            'expression' => 'left_at IS NULL OR hired_at IS NULL OR left_at >= hired_at',
        ],
        [
            'table' => 'attendances',
            'name' => 'attendances_status_valid',
            'expression' => "status IN ('present', 'absent', 'half_day', 'leave')",
        ],
        [
            'table' => 'attendances',
            'name' => 'attendances_time_coherent',
            'expression' => 'checked_out_at IS NULL OR checked_in_at IS NULL OR checked_out_at >= checked_in_at',
        ],
        [
            'table' => 'attendances',
            'name' => 'attendances_worked_nonnegative',
            'expression' => 'worked_minutes >= 0',
        ],
        [
            'table' => 'attendance_corrections',
            'name' => 'attendance_corrections_delta_coherent',
            'expression' => 'delta_minutes = new_worked_minutes - previous_worked_minutes AND delta_minutes <> 0',
        ],
        [
            'table' => 'attendance_corrections',
            'name' => 'attendance_corrections_reason_length',
            'expression' => 'LENGTH(reason) >= 5',
        ],
        [
            'table' => 'documents',
            'name' => 'documents_type_valid',
            'expression' => "type IN ('receipt', 'invoice', 'bill', 'kitchen_ticket', 'bar_ticket', 'supplier_order', 'reception', 'refund', 'report', 'other')",
        ],
    ];

    private const OLD_DOCUMENTS_TYPE_CHECK = "type IN ('receipt', 'invoice', 'bill', 'kitchen_ticket', 'bar_ticket', 'supplier_order', 'reception', 'refund', 'other')";

    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id'], 'attendances_id_tenant_unique');
            $table->index(['tenant_id', 'establishment_id', 'work_date'], 'attendances_scope_date_idx');
        });

        Schema::create('attendance_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('attendance_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('establishment_id');
            $table->date('work_date');
            $table->decimal('previous_worked_minutes', 8, 2)->unsigned();
            $table->decimal('new_worked_minutes', 8, 2)->unsigned();
            $table->decimal('delta_minutes', 8, 2);
            $table->text('reason');
            $table->string('idempotency_key', 80);
            $table->foreignId('corrected_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key'], 'attendance_corrections_idempotency_unique');
            $table->unique(['id', 'tenant_id'], 'attendance_corrections_id_tenant_unique');
            $table->index(['tenant_id', 'attendance_id'], 'attendance_corrections_attendance_idx');
            $table->index(['tenant_id', 'work_date'], 'attendance_corrections_date_idx');
            $table->foreign(['attendance_id', 'tenant_id'], 'attendance_corrections_attendance_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('attendances')
                ->restrictOnDelete();
            $table->foreign(['employee_id', 'tenant_id'], 'attendance_corrections_employee_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'attendance_corrections_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->index(['tenant_id', 'establishment_id', 'status'], 'employees_scope_status_idx');
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->index(['tenant_id', 'type', 'created_at'], 'documents_tenant_type_date_idx');
        });

        $dropCheck = $this->dropCheckStatement();
        DB::statement(sprintf($dropCheck, 'documents', 'documents_type_valid'));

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
        $dropCheck = $this->dropCheckStatement();

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        Schema::dropIfExists('attendance_corrections');

        DB::statement(sprintf(
            'ALTER TABLE documents ADD CONSTRAINT documents_type_valid CHECK (%s)',
            self::OLD_DOCUMENTS_TYPE_CHECK,
        ));

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_tenant_type_date_idx');
        });
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropIndex('attendances_scope_date_idx');
            $table->dropUnique('attendances_id_tenant_unique');
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_scope_status_idx');
        });
    }

    private function dropCheckStatement(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';
    }
};
