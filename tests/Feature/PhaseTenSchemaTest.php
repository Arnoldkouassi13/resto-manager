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

class PhaseTenSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_people_pieces_and_report_documents_have_the_expected_schema(): void
    {
        foreach (['employees', 'attendances', 'attendance_corrections', 'documents'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente.");
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'));
        }

        foreach (['previous_worked_minutes', 'new_worked_minutes', 'delta_minutes', 'reason', 'idempotency_key', 'corrected_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('attendance_corrections', $column), "La colonne [{$column}] est absente.");
        }

        $expectations = [
            'employees' => ['employees_scope_status_idx'],
            'attendances' => ['attendances_id_tenant_unique', 'attendances_scope_date_idx'],
            'attendance_corrections' => [
                'attendance_corrections_idempotency_unique',
                'attendance_corrections_id_tenant_unique',
                'attendance_corrections_attendance_idx',
                'attendance_corrections_date_idx',
            ],
            'documents' => ['documents_tenant_type_date_idx'],
        ];

        foreach ($expectations as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->pluck('name')->all();

            foreach ($indexes as $index) {
                $this->assertContains($index, $actual, "L’index [{$index}] est absent de [{$table}].");
            }
        }
    }

    public function test_report_is_an_accepted_document_type_with_a_traceable_issue_date(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        DB::table('documents')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'type' => 'report',
            'number' => 'RPT-SCHEMA-0001',
            'status' => 'issued',
            'issued_at' => $now,
            'created_by' => $scenario['manager']->id,
            'metadata' => json_encode(['report_type' => 'sales', 'total_minor' => 0], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame(
            'RPT-SCHEMA-0001',
            DB::table('documents')->where('number', 'RPT-SCHEMA-0001')->value('number'),
        );
    }

    public function test_attendance_status_and_time_checks_reject_invalid_pieces(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $employeeId = $this->createEmployee($tenantId, $establishmentId, 'EMP-SCHEMA-01', $userId);
        $now = now();

        try {
            DB::table('attendances')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'employee_id' => $employeeId,
                'work_date' => '2026-01-07',
                'checked_in_at' => $now,
                'checked_out_at' => null,
                'worked_minutes' => -1,
                'status' => 'present',
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->fail('Une durée négative devait être refusée.');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('attendances')->count());
        }

        $attendanceId = (int) DB::table('attendances')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'employee_id' => $employeeId,
            'work_date' => '2026-01-07',
            'checked_in_at' => $now,
            'checked_out_at' => $now->copy()->addHour(),
            'worked_minutes' => 60,
            'status' => 'present',
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->expectException(QueryException::class);

        DB::table('attendance_corrections')->insert([
            'tenant_id' => $tenantId,
            'attendance_id' => $attendanceId,
            'employee_id' => $employeeId,
            'establishment_id' => $establishmentId,
            'work_date' => '2026-01-07',
            'previous_worked_minutes' => 60,
            'new_worked_minutes' => 60,
            'delta_minutes' => 0,
            'reason' => 'Aucun changement',
            'idempotency_key' => 'test:schema:zero-delta',
            'corrected_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_permission_and_role_catalogs_remain_frozen_during_phase_ten(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->assertSame(46, DB::table('permissions')->count());
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $scenario['tenant']->id)->count());

        foreach (['employees.view', 'employees.manage', 'attendance.manage', 'reports.view', 'audit.view'] as $slug) {
            $this->assertDatabaseHas('permissions', ['slug' => $slug]);
        }
    }

    private function createEmployee(int $tenantId, int $establishmentId, string $number, int $userId): int
    {
        $now = now();

        return (int) DB::table('employees')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $userId,
            'employee_number' => $number,
            'name' => 'Employé schéma',
            'position' => 'Test',
            'email' => null,
            'phone' => null,
            'hired_at' => null,
            'left_at' => null,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
