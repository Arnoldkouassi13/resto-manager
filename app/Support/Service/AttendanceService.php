<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pointage du personnel : une seule présence par employé et par jour, et
 * toute correction est conservée comme pièce immuable avant modification.
 */
final class AttendanceService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{id: int, work_date: string, checked_in_at: string}
     */
    public function checkIn(
        int $tenantId,
        int $establishmentId,
        int $employeeId,
        string $workDate,
        int $userId,
    ): array {
        $this->assertActiveEmployee($tenantId, $establishmentId, $employeeId);

        return DB::transaction(function () use ($tenantId, $establishmentId, $employeeId, $workDate, $userId): array {
            $scope = [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'employee_id' => $employeeId,
                'work_date' => $workDate,
            ];
            $attendance = DB::table('attendances')->where($scope)->lockForUpdate()->first();

            if ($attendance !== null && $attendance->checked_in_at !== null) {
                throw new RuntimeException('Un pointage est déjà enregistré pour cette date.');
            }

            $now = now();

            if ($attendance === null) {
                $id = (int) DB::table('attendances')->insertGetId($scope + [
                    'checked_in_at' => $now,
                    'checked_out_at' => null,
                    'worked_minutes' => 0,
                    'status' => 'present',
                    'notes' => null,
                    'created_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $id = (int) $attendance->id;
                DB::table('attendances')->where('id', $id)->update([
                    'checked_in_at' => $now,
                    'checked_out_at' => null,
                    'worked_minutes' => 0,
                    'status' => 'present',
                    'updated_at' => $now,
                ]);
            }

            $this->audit->log(
                'attendance.check_in',
                null,
                [],
                ['attendance_id' => $id, 'work_date' => $workDate],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'employee_id' => $employeeId,
                ],
                sprintf('Entrée enregistrée pour le %s.', $workDate),
            );

            return ['id' => $id, 'work_date' => $workDate, 'checked_in_at' => (string) $now];
        });
    }

    /**
     * @return array{id: int, worked_minutes: int}
     */
    public function checkOut(
        int $tenantId,
        int $establishmentId,
        int $attendanceId,
        int $userId,
    ): array {
        return DB::transaction(function () use ($tenantId, $establishmentId, $attendanceId): array {
            $attendance = $this->lockedAttendance($tenantId, $establishmentId, $attendanceId);

            if ($attendance->checked_in_at === null) {
                throw new RuntimeException('Aucune entrée n’est enregistrée pour cette présence.');
            }

            if ($attendance->checked_out_at !== null) {
                throw new RuntimeException('La sortie est déjà enregistrée pour cette date.');
            }

            $now = now();
            $workedMinutes = max(0, Carbon::parse((string) $attendance->checked_in_at)->diffInMinutes($now, false));

            DB::table('attendances')->where('id', $attendanceId)->update([
                'checked_out_at' => $now,
                'worked_minutes' => $workedMinutes,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'attendance.check_out',
                null,
                ['worked_minutes' => (float) $attendance->worked_minutes],
                ['attendance_id' => $attendanceId, 'worked_minutes' => $workedMinutes],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'employee_id' => (int) $attendance->employee_id,
                ],
                sprintf('Sortie enregistrée : %d minutes.', $workedMinutes),
            );

            return ['id' => $attendanceId, 'worked_minutes' => $workedMinutes];
        });
    }

    /**
     * @return array{id: int, work_date: string, status: string}
     */
    public function markAbsent(
        int $tenantId,
        int $establishmentId,
        int $employeeId,
        string $workDate,
        string $reason,
        int $userId,
    ): array {
        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('Le motif d’absence doit contenir au moins 5 caractères.');
        }

        $this->assertActiveEmployee($tenantId, $establishmentId, $employeeId);

        return DB::transaction(function () use ($tenantId, $establishmentId, $employeeId, $workDate, $reason, $userId): array {
            $scope = [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'employee_id' => $employeeId,
                'work_date' => $workDate,
            ];
            $attendance = DB::table('attendances')->where($scope)->lockForUpdate()->first();

            if ($attendance !== null && $attendance->checked_in_at !== null) {
                throw new RuntimeException('Une présence est déjà enregistrée pour cette date.');
            }

            $now = now();

            if ($attendance === null) {
                $id = (int) DB::table('attendances')->insertGetId($scope + [
                    'checked_in_at' => null,
                    'checked_out_at' => null,
                    'worked_minutes' => 0,
                    'status' => 'absent',
                    'notes' => trim($reason),
                    'created_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $id = (int) $attendance->id;
                DB::table('attendances')->where('id', $id)->update([
                    'status' => 'absent',
                    'notes' => trim($reason),
                    'updated_at' => $now,
                ]);
            }

            $this->audit->log(
                'attendance.absent',
                null,
                [],
                ['attendance_id' => $id, 'work_date' => $workDate],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'employee_id' => $employeeId,
                    'reason' => trim($reason),
                ],
                sprintf('Absence enregistrée pour le %s.', $workDate),
            );

            return ['id' => $id, 'work_date' => $workDate, 'status' => 'absent'];
        });
    }

    /**
     * @return array{id: int, attendance_id: int, previous_minutes: float, new_minutes: float, delta_minutes: float}
     */
    public function correct(
        int $tenantId,
        int $establishmentId,
        int $attendanceId,
        float $newWorkedMinutes,
        string $reason,
        string $idempotencyKey,
        int $userId,
    ): array {
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);

        if ($newWorkedMinutes < 0) {
            throw new InvalidArgumentException('Le nombre de minutes corrigé ne peut pas être négatif.');
        }

        if (mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('Le motif de correction doit contenir au moins 5 caractères.');
        }

        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 80) {
            throw new InvalidArgumentException('Clé de correction invalide.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $attendanceId, $newWorkedMinutes, $reason, $idempotencyKey, $userId): array {
            $attendance = $this->lockedAttendance($tenantId, $establishmentId, $attendanceId);

            $existing = DB::table('attendance_corrections')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->attendance_id !== $attendanceId) {
                    throw new InvalidArgumentException('Cette clé de correction appartient à une autre présence.');
                }

                return [
                    'id' => (int) $existing->id,
                    'attendance_id' => (int) $existing->attendance_id,
                    'previous_minutes' => (float) $existing->previous_worked_minutes,
                    'new_minutes' => (float) $existing->new_worked_minutes,
                    'delta_minutes' => (float) $existing->delta_minutes,
                ];
            }

            $previousMinutes = round((float) $attendance->worked_minutes, 2);
            $newWorkedMinutes = round($newWorkedMinutes, 2);
            $deltaMinutes = round($newWorkedMinutes - $previousMinutes, 2);

            if (abs($deltaMinutes) < 0.01) {
                throw new InvalidArgumentException('La correction ne change pas le nombre de minutes.');
            }

            $now = now();

            try {
                $correctionId = (int) DB::table('attendance_corrections')->insertGetId([
                    'tenant_id' => $tenantId,
                    'attendance_id' => $attendanceId,
                    'employee_id' => (int) $attendance->employee_id,
                    'establishment_id' => $establishmentId,
                    'work_date' => $attendance->work_date,
                    'previous_worked_minutes' => $previousMinutes,
                    'new_worked_minutes' => $newWorkedMinutes,
                    'delta_minutes' => $deltaMinutes,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                    'corrected_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (QueryException $exception) {
                throw new RuntimeException('Cette correction est déjà enregistrée.', 0, $exception);
            }

            DB::table('attendances')->where('id', $attendanceId)->update([
                'worked_minutes' => $newWorkedMinutes,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'attendance.corrected',
                null,
                ['worked_minutes' => $previousMinutes],
                [
                    'attendance_id' => $attendanceId,
                    'worked_minutes' => $newWorkedMinutes,
                    'correction_id' => $correctionId,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'employee_id' => (int) $attendance->employee_id,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                ],
                sprintf('Correction de pointage enregistrée : %+.2f minutes.', $deltaMinutes),
            );

            return [
                'id' => $correctionId,
                'attendance_id' => $attendanceId,
                'previous_minutes' => $previousMinutes,
                'new_minutes' => $newWorkedMinutes,
                'delta_minutes' => $deltaMinutes,
            ];
        });
    }

    private function lockedAttendance(int $tenantId, int $establishmentId, int $attendanceId): object
    {
        $attendance = DB::table('attendances')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $attendanceId)
            ->lockForUpdate()
            ->first();

        if ($attendance === null) {
            throw new RuntimeException('Pointage introuvable dans cet établissement.');
        }

        return $attendance;
    }

    private function assertActiveEmployee(int $tenantId, int $establishmentId, int $employeeId): void
    {
        $employee = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $employeeId)
            ->where('status', 'active')
            ->first();

        if ($employee === null) {
            throw new RuntimeException('Employé actif introuvable dans cet établissement.');
        }
    }
}
