<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\EmployeeService;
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

final class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employees) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();
        $search = trim((string) $request->string('q'));

        $employees = DB::table('employees')
            ->where('employees.tenant_id', $tenantId)
            ->where('employees.establishment_id', $establishmentId)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('employees.name', 'like', "%{$search}%")
                        ->orWhere('employees.employee_number', 'like', "%{$search}%")
                        ->orWhere('employees.position', 'like', "%{$search}%");
                });
            })
            ->orderBy('employees.name')
            ->limit(200)
            ->get([
                'employees.id',
                'employees.employee_number',
                'employees.name',
                'employees.position',
                'employees.email',
                'employees.phone',
                'employees.hired_at',
                'employees.left_at',
                'employees.status',
                'employees.user_id',
            ])
            ->map(fn ($employee) => [
                'id' => (int) $employee->id,
                'employee_number' => (string) $employee->employee_number,
                'name' => (string) $employee->name,
                'position' => $employee->position,
                'email' => $employee->email,
                'phone' => $employee->phone,
                'hired_at' => $employee->hired_at,
                'left_at' => $employee->left_at,
                'status' => (string) $employee->status,
                'user_id' => $employee->user_id === null ? null : (int) $employee->user_id,
            ])
            ->all();

        $activeCount = (int) DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'active')
            ->count();

        $users = DB::table('tenant_users')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.status', 'active')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email'])
            ->map(fn ($user) => [
                'value' => (int) $user->id,
                'label' => (string) $user->name.' — '.(string) $user->email,
            ])
            ->all();

        return Inertia::render('Employees/Index', [
            'employees' => $employees,
            'users' => $users,
            'filters' => ['q' => $search],
            'summary' => [
                'total' => count($employees),
                'active' => $activeCount,
                'inactive' => count($employees) - $activeCount,
            ],
            'can' => [
                'manage' => $request->user()->hasPermission('employees.manage', $establishment),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $data = $request->validate($this->rules($tenantId));

        try {
            $this->employees->create(
                $tenantId,
                $establishmentId,
                $data,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception);
        }

        return back()->with('success', 'Employé créé et audité.');
    }

    public function update(Request $request, TenantContext $context, int $employee): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->assertEmployee($tenantId, $establishmentId, $employee);

        $data = $request->validate($this->rules($tenantId, $employee));

        try {
            $this->employees->update(
                $tenantId,
                $establishmentId,
                $employee,
                $data,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwValidationError($exception);
        }

        return back()->with('success', 'Dossier employé mis à jour et audité.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(int $tenantId, int $employeeId = 0): array
    {
        return [
            'employee_number' => [
                'required',
                'string',
                'max:40',
                Rule::unique('employees', 'employee_number')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId))
                    ->ignore($employeeId),
            ],
            'name' => ['required', 'string', 'max:120'],
            'position' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'hired_at' => ['nullable', 'date_format:Y-m-d'],
            'left_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:hired_at'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'user_id' => [
                'nullable',
                Rule::exists('tenant_users', 'user_id')
                    ->where(fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('status', 'active')),
            ],
        ];
    }

    private function assertEmployee(int $tenantId, int $establishmentId, int $employeeId): void
    {
        $exists = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $employeeId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    private function throwValidationError(Throwable $exception): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages(['employee_number' => $exception->getMessage()]);
        }

        throw $exception;
    }
}
