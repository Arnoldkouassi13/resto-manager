<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\AttendanceService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class AttendanceServiceTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_check_in_check_out_and_absence_stay_unique_per_employee_and_day(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $firstEmployee = $this->createEmployee($tenantId, $establishmentId, 'EMP-ATT-01', $userId);
        $secondEmployee = $this->createEmployee($tenantId, $establishmentId, 'EMP-ATT-02', $userId);
        $service = app(AttendanceService::class);

        $checkIn = $service->checkIn($tenantId, $establishmentId, $firstEmployee, '2026-01-07', $userId);
        $this->assertSame('present', DB::table('attendances')->where('id', $checkIn['id'])->value('status'));

        try {
            $service->checkIn($tenantId, $establishmentId, $firstEmployee, '2026-01-07', $userId);
            $this->fail('Un second pointage le même jour devait être refusé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('déjà enregistré', $exception->getMessage());
        }

        $checkOut = $service->checkOut($tenantId, $establishmentId, $checkIn['id'], $userId);
        $this->assertLessThan(1, $checkOut['worked_minutes']);
        $this->assertNotNull(DB::table('attendances')->where('id', $checkIn['id'])->value('checked_out_at'));

        try {
            $service->checkOut($tenantId, $establishmentId, $checkIn['id'], $userId);
            $this->fail('Une seconde sortie devait être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('déjà enregistrée', $exception->getMessage());
        }

        $absence = $service->markAbsent($tenantId, $establishmentId, $secondEmployee, '2026-01-07', 'Maladie justifiée', $userId);
        $this->assertSame(2, DB::table('attendances')->count());

        $recheck = $service->checkIn($tenantId, $establishmentId, $secondEmployee, '2026-01-07', $userId);
        $this->assertSame($absence['id'], $recheck['id']);
        $this->assertSame('present', DB::table('attendances')->where('id', $absence['id'])->value('status'));
        $this->assertSame(2, DB::table('attendances')->count());

        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.check_in']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.check_out']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.absent']);
    }

    public function test_correction_keeps_an_immutable_piece_and_is_idempotent(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $employeeId = $this->createEmployee($tenantId, $establishmentId, 'EMP-ATT-03', $userId);
        $service = app(AttendanceService::class);

        $attendanceId = $service->checkIn($tenantId, $establishmentId, $employeeId, '2026-01-07', $userId)['id'];
        $service->checkOut($tenantId, $establishmentId, $attendanceId, $userId);

        $correction = $service->correct(
            $tenantId,
            $establishmentId,
            $attendanceId,
            495,
            'Heure supplémentaire validée',
            'test:attendance:0001',
            $userId,
        );

        $this->assertEqualsWithDelta(0.0, $correction['previous_minutes'], 0.1);
        $this->assertEqualsWithDelta(495.0, $correction['new_minutes'], 0.1);
        $this->assertEqualsWithDelta(495.0, $correction['delta_minutes'], 0.1);
        $this->assertSame(495.0, (float) DB::table('attendances')->where('id', $attendanceId)->value('worked_minutes'));

        $piece = DB::table('attendance_corrections')->where('id', $correction['id'])->first();
        $this->assertSame('Heure supplémentaire validée', $piece->reason);
        $this->assertSame('test:attendance:0001', $piece->idempotency_key);
        $this->assertSame($employeeId, (int) $piece->employee_id);

        $replayed = $service->correct(
            $tenantId,
            $establishmentId,
            $attendanceId,
            600,
            'Tentative de correction différente',
            'test:attendance:0001',
            $userId,
        );

        $this->assertSame($correction['id'], $replayed['id']);
        $this->assertSame(1, DB::table('attendance_corrections')->count());
        $this->assertSame(495.0, (float) DB::table('attendances')->where('id', $attendanceId)->value('worked_minutes'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.corrected']);

        try {
            $service->correct(
                $tenantId,
                $establishmentId,
                $attendanceId,
                500,
                'Crt',
                'test:attendance:0002',
                $userId,
            );
            $this->fail('Un motif trop court devait être refusé.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('motif de correction', $exception->getMessage());
        }
    }

    public function test_foreign_attendance_cannot_be_corrected_from_another_scope(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $service = app(AttendanceService::class);

        $ownEmployee = $this->createEmployee($tenantId, $establishmentId, 'EMP-ATT-04', $userId);
        $foreignAttendanceId = (int) $this->tenantBypass(function () use ($scenario): int {
            $now = now();

            return (int) DB::table('attendances')->insertGetId([
                'tenant_id' => $scenario['otherTenant']->id,
                'establishment_id' => $scenario['otherEstablishment']->id,
                'employee_id' => $this->createEmployee(
                    (int) $scenario['otherTenant']->id,
                    (int) $scenario['otherEstablishment']->id,
                    'EMP-ATT-FOREIGN',
                    (int) $scenario['manager']->id,
                ),
                'work_date' => '2026-01-07',
                'checked_in_at' => $now,
                'checked_out_at' => null,
                'worked_minutes' => 0,
                'status' => 'present',
                'created_by' => $scenario['manager']->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->assertGreaterThan(0, $ownEmployee);

        try {
            $service->correct(
                $tenantId,
                $establishmentId,
                $foreignAttendanceId,
                120,
                'Correction interentreprise',
                'test:attendance:foreign',
                $userId,
            );
            $this->fail('Une présence d’une autre entreprise ne devait pas être corrigeable.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('introuvable', $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function activateContext(array $scenario): void
    {
        $context = app(TenantContext::class);
        $context->setTenant($scenario['tenant']);
        $context->setEstablishment($scenario['plateau']);
    }

    private function createEmployee(int $tenantId, int $establishmentId, string $number, int $userId): int
    {
        $now = now();

        return (int) DB::table('employees')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'user_id' => $userId,
            'employee_number' => $number,
            'name' => 'Employé pointage',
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
