<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\AttendanceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();
        $workDate = $this->workDate((string) $request->query('date', ''));

        $attendances = DB::table('attendances')
            ->join('employees', 'employees.id', '=', 'attendances.employee_id')
            ->where('attendances.tenant_id', $tenantId)
            ->where('attendances.establishment_id', $establishmentId)
            ->where('attendances.work_date', $workDate)
            ->orderBy('employees.name')
            ->get([
                'attendances.id',
                'attendances.work_date',
                'attendances.checked_in_at',
                'attendances.checked_out_at',
                'attendances.worked_minutes',
                'attendances.status',
                'attendances.notes',
                'employees.id as employee_id',
                'employees.employee_number',
                'employees.name as employee_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'work_date' => (string) $row->work_date,
                'employee_id' => (int) $row->employee_id,
                'employee_number' => (string) $row->employee_number,
                'employee_name' => (string) $row->employee_name,
                'checked_in_at' => $row->checked_in_at,
                'checked_out_at' => $row->checked_out_at,
                'worked_minutes' => (float) $row->worked_minutes,
                'status' => (string) $row->status,
                'notes' => $row->notes,
            ])
            ->all();

        $employees = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'employee_number', 'name'])
            ->map(fn ($employee) => [
                'value' => (int) $employee->id,
                'label' => (string) $employee->name.' · '.(string) $employee->employee_number,
            ])
            ->all();

        $corrections = DB::table('attendance_corrections')
            ->join('employees', 'employees.id', '=', 'attendance_corrections.employee_id')
            ->where('attendance_corrections.tenant_id', $tenantId)
            ->where('attendance_corrections.establishment_id', $establishmentId)
            ->orderByDesc('attendance_corrections.id')
            ->limit(30)
            ->get([
                'attendance_corrections.id',
                'attendance_corrections.attendance_id',
                'attendance_corrections.work_date',
                'attendance_corrections.previous_worked_minutes',
                'attendance_corrections.new_worked_minutes',
                'attendance_corrections.delta_minutes',
                'attendance_corrections.reason',
                'attendance_corrections.idempotency_key',
                'employees.name as employee_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'attendance_id' => (int) $row->attendance_id,
                'work_date' => (string) $row->work_date,
                'employee_name' => (string) $row->employee_name,
                'previous_minutes' => (float) $row->previous_worked_minutes,
                'new_minutes' => (float) $row->new_worked_minutes,
                'delta_minutes' => (float) $row->delta_minutes,
                'reason' => (string) $row->reason,
                'idempotency_key' => (string) $row->idempotency_key,
            ])
            ->all();

        return Inertia::render('Attendance/Index', [
            'attendances' => $attendances,
            'employees' => $employees,
            'corrections' => $corrections,
            'filters' => ['date' => $workDate],
            'summary' => [
                'records' => count($attendances),
                'present' => count(array_filter($attendances, fn ($row) => $row['checked_in_at'] !== null)),
                'absent' => count(array_filter($attendances, fn ($row) => $row['status'] === 'absent')),
                'corrections' => count($corrections),
            ],
            'can' => [
                'manage' => $request->user()->hasPermission('attendance.manage', $establishment),
            ],
        ]);
    }

    public function checkIn(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $data = $request->validate($this->employeeRules($tenantId, $establishmentId));

        try {
            $this->attendance->checkIn(
                $tenantId,
                $establishmentId,
                (int) $data['employee_id'],
                $data['work_date'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception, 'work_date');
        }

        return back()->with('success', 'Entrée enregistrée et auditée.');
    }

    public function checkOut(Request $request, TenantContext $context, int $attendance): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->assertAttendance($tenantId, $establishmentId, $attendance);

        try {
            $this->attendance->checkOut(
                $tenantId,
                $establishmentId,
                $attendance,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception, 'attendance');
        }

        return back()->with('success', 'Sortie enregistrée et auditée.');
    }

    public function markAbsent(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $data = $request->validate($this->employeeRules($tenantId, $establishmentId) + [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        try {
            $this->attendance->markAbsent(
                $tenantId,
                $establishmentId,
                (int) $data['employee_id'],
                $data['work_date'],
                $data['reason'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception, 'reason');
        }

        return back()->with('success', 'Absence enregistrée et auditée.');
    }

    public function correct(Request $request, TenantContext $context, int $attendance): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->assertAttendance($tenantId, $establishmentId, $attendance);

        $data = $request->validate([
            'new_worked_minutes' => ['required', 'numeric', 'min:0', 'max:1440'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'idempotency_key' => ['required', 'string', 'max:40'],
        ]);

        try {
            $this->attendance->correct(
                $tenantId,
                $establishmentId,
                $attendance,
                (float) $data['new_worked_minutes'],
                $data['reason'],
                sprintf('attendance:%d:%s', $attendance, $data['idempotency_key']),
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception, 'new_worked_minutes');
        }

        return back()->with('success', 'Correction conservée comme pièce immuable.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function employeeRules(int $tenantId, int $establishmentId): array
    {
        return [
            'employee_id' => [
                'required',
                Rule::exists('employees', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('status', 'active')),
            ],
            'work_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    private function workDate(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $parts = explode('-', $value);
            if (checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
                return $value;
            }
        }

        return now()->toDateString();
    }

    private function assertAttendance(int $tenantId, int $establishmentId, int $attendanceId): void
    {
        $exists = DB::table('attendances')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $attendanceId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    private function throwValidationError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
