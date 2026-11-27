<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseTenHttpTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_manage_people_record_attendance_and_materialize_a_report(): void
    {
        $scenario = $this->buildServiceScenario();
        $manager = $scenario['manager'];
        $today = now()->toDateString();

        $this->actingAs($manager)->get('/employees')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Index')
                ->has('employees', 0)
                ->where('can.manage', true));

        $this->actingAs($manager)->post('/employees', [
            'employee_number' => 'EMP-HTTP-01',
            'name' => 'Jean Traoré',
            'position' => 'Serveur',
            'email' => 'jean@resto.test',
            'hired_at' => '2026-01-01',
            'status' => 'active',
        ])->assertSessionHasNoErrors();

        $employeeId = (int) DB::table('employees')
            ->where('tenant_id', $scenario['tenant']->id)
            ->where('employee_number', 'EMP-HTTP-01')
            ->value('id');

        $this->actingAs($manager)->get('/employees')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Index')
                ->has('employees', 1)
                ->where('employees.0.employee_number', 'EMP-HTTP-01')
                ->where('can.manage', true));

        $this->actingAs($manager)->get('/attendance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attendance/Index')
                ->where('filters.date', $today)
                ->where('can.manage', true));

        $this->actingAs($manager)->post('/attendance/check-in', [
            'employee_id' => $employeeId,
            'work_date' => $today,
        ])->assertSessionHasNoErrors();

        $attendanceId = (int) DB::table('attendances')->where('employee_id', $employeeId)->value('id');

        $this->actingAs($manager)->post('/attendance/'.$attendanceId.'/correct', [
            'new_worked_minutes' => 120,
            'reason' => 'Correction HTTP validée',
            'idempotency_key' => 'http-attendance-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame(120.0, (float) DB::table('attendances')->where('id', $attendanceId)->value('worked_minutes'));
        $this->assertStringEndsWith(
            ':http-attendance-01',
            (string) DB::table('attendance_corrections')->value('idempotency_key'),
        );

        $this->actingAs($manager)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->has('types', 7)
                ->where('filters.type', 'sales')
                ->where('can.generate', true));

        $this->actingAs($manager)->post('/reports/generate', [
            'type' => 'sales',
            'from' => $today,
            'to' => $today,
        ])->assertSessionHasNoErrors();

        $document = DB::table('documents')->where('type', 'report')->first();
        $this->assertNotNull($document);
        $this->assertStringStartsWith('RPT-', (string) $document->number);
        $this->assertSame('report', $document->type);

        $this->actingAs($manager)->get('/documents/'.$document->id.'/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($manager)->get('/reports?generated='.$document->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->where('result.id', (int) $document->id)
                ->where('result.number', $document->number)
                ->has('result.lines', 0));
    }

    public function test_cashier_cannot_access_people_attendance_or_reports(): void
    {
        $scenario = $this->buildServiceScenario();
        $cashier = $scenario['cashier'];
        $today = now()->toDateString();

        $this->actingAs($cashier)->get('/employees')->assertForbidden();
        $this->actingAs($cashier)->get('/attendance')->assertForbidden();
        $this->actingAs($cashier)->get('/reports')->assertForbidden();
        $this->actingAs($cashier)->post('/employees', [
            'employee_number' => 'EMP-FORBIDDEN',
            'name' => 'Accès refusé',
            'status' => 'active',
        ])->assertForbidden();
        $this->actingAs($cashier)->post('/reports/generate', [
            'type' => 'sales',
            'from' => $today,
            'to' => $today,
        ])->assertForbidden();

        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame(0, DB::table('documents')->where('type', 'report')->count());
    }

    public function test_foreign_people_attendance_and_reports_return_not_found(): void
    {
        $scenario = $this->buildServiceScenario();
        $manager = $scenario['manager'];
        $ownEmployeeId = $this->createEmployee(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            'EMP-HTTP-OWN',
            (int) $manager->id,
        );
        $cocodyEmployeeId = $this->createEmployee(
            (int) $scenario['tenant']->id,
            (int) $scenario['cocody']->id,
            'EMP-HTTP-COCODY',
            (int) $manager->id,
        );
        $foreignEmployeeId = $this->createEmployee(
            (int) $scenario['otherTenant']->id,
            (int) $scenario['otherEstablishment']->id,
            'EMP-HTTP-FOREIGN',
            (int) $manager->id,
        );

        $payload = [
            'employee_number' => 'EMP-HTTP-UPDATE',
            'name' => 'Tentative interétablissement',
            'status' => 'active',
        ];

        $this->actingAs($manager)->put('/employees/'.$cocodyEmployeeId, $payload)->assertNotFound();
        $this->actingAs($manager)->put('/employees/'.$foreignEmployeeId, $payload)->assertNotFound();

        $now = now();
        $foreignAttendanceId = (int) DB::table('attendances')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'employee_id' => $foreignEmployeeId,
            'work_date' => $now->toDateString(),
            'checked_in_at' => $now,
            'checked_out_at' => null,
            'worked_minutes' => 0,
            'status' => 'present',
            'created_by' => $manager->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($manager)->post('/attendance/'.$foreignAttendanceId.'/check-out')->assertNotFound();
        $this->actingAs($manager)->post('/attendance/'.$foreignAttendanceId.'/correct', [
            'new_worked_minutes' => 60,
            'reason' => 'Correction interentreprise',
            'idempotency_key' => 'http-foreign',
        ])->assertNotFound();

        $foreignDocumentId = (int) DB::table('documents')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'type' => 'report',
            'number' => 'RPT-HTTP-FOREIGN',
            'status' => 'issued',
            'issued_at' => $now,
            'metadata' => json_encode(['report_type' => 'sales', 'total_minor' => 0], JSON_THROW_ON_ERROR),
            'created_by' => $manager->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($manager)->get('/documents/'.$foreignDocumentId.'/pdf')->assertNotFound();

        $this->actingAs($manager)->post('/reports/generate', [
            'type' => 'unknown',
            'from' => $now->toDateString(),
            'to' => $now->toDateString(),
        ])->assertSessionHasErrors('type');

        $this->assertSame('active', DB::table('employees')->where('id', $ownEmployeeId)->value('status'));
    }

    private function createEmployee(int $tenantId, int $establishmentId, string $number, int $userId): int
    {
        $now = now();

        return (int) DB::table('employees')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $userId,
            'employee_number' => $number,
            'name' => 'Employé HTTP',
            'position' => 'Serveur',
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
