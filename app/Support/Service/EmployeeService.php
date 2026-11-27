<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Dossiers employés : le matricule est unique par tenant et chaque mutation
 * sensible est tracée dans le journal d’audit append-only.
 */
final class EmployeeService
{
    private const STATUSES = ['active', 'inactive'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{id: int, employee_number: string, name: string}
     */
    public function create(
        int $tenantId,
        int $establishmentId,
        array $data,
        int $userId,
    ): array {
        $employeeNumber = trim((string) ($data['employee_number'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));
        $status = (string) ($data['status'] ?? 'active');
        $userIdLink = $this->nullableInt($data['user_id'] ?? null);

        if ($employeeNumber === '' || $name === '') {
            throw new InvalidArgumentException('Le matricule et le nom sont obligatoires.');
        }

        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut employé invalide.');
        }

        $this->assertEstablishment($tenantId, $establishmentId);

        if ($userIdLink !== null && ! $this->userBelongsToTenant($tenantId, $userIdLink)) {
            throw new InvalidArgumentException('L’utilisateur rattaché n’appartient pas à l’entreprise.');
        }

        $now = now();

        try {
            $id = (int) DB::table('employees')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'user_id' => $userIdLink,
                'employee_number' => $employeeNumber,
                'name' => $name,
                'position' => $this->nullableString($data['position'] ?? null),
                'email' => $this->nullableString($data['email'] ?? null),
                'phone' => $this->nullableString($data['phone'] ?? null),
                'hired_at' => $this->nullableString($data['hired_at'] ?? null),
                'left_at' => $this->nullableString($data['left_at'] ?? null),
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $exception) {
            throw new RuntimeException('Ce matricule est déjà utilisé dans l’entreprise.', 0, $exception);
        }

        $this->audit->log(
            'employee.created',
            null,
            [],
            [
                'employee_id' => $id,
                'employee_number' => $employeeNumber,
                'name' => $name,
                'status' => $status,
            ],
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'actor_id' => $userId,
            ],
            sprintf('Employé %s créé.', $employeeNumber),
        );

        return ['id' => $id, 'employee_number' => $employeeNumber, 'name' => $name];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(
        int $tenantId,
        int $establishmentId,
        int $employeeId,
        array $data,
        int $userId,
    ): void {
        $current = $this->find($tenantId, $establishmentId, $employeeId);
        $employeeNumber = trim((string) ($data['employee_number'] ?? $current->employee_number));
        $name = trim((string) ($data['name'] ?? $current->name));
        $status = (string) ($data['status'] ?? $current->status);
        $userIdLink = array_key_exists('user_id', $data)
            ? $this->nullableInt($data['user_id'])
            : ($current->user_id === null ? null : (int) $current->user_id);

        if ($employeeNumber === '' || $name === '') {
            throw new InvalidArgumentException('Le matricule et le nom sont obligatoires.');
        }

        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut employé invalide.');
        }

        if (DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('employee_number', $employeeNumber)
            ->where('id', '!=', $employeeId)
            ->exists()) {
            throw new RuntimeException('Ce matricule est déjà utilisé dans l’entreprise.');
        }

        if ($userIdLink !== null && ! $this->userBelongsToTenant($tenantId, $userIdLink)) {
            throw new InvalidArgumentException('L’utilisateur rattaché n’appartient pas à l’entreprise.');
        }

        $values = [
            'user_id' => $userIdLink,
            'employee_number' => $employeeNumber,
            'name' => $name,
            'position' => $this->nullableString($data['position'] ?? $current->position),
            'email' => $this->nullableString($data['email'] ?? $current->email),
            'phone' => $this->nullableString($data['phone'] ?? $current->phone),
            'hired_at' => $this->nullableString($data['hired_at'] ?? $current->hired_at),
            'left_at' => $this->nullableString($data['left_at'] ?? $current->left_at),
            'status' => $status,
            'updated_at' => now(),
        ];

        $oldValues = [];
        foreach (array_keys($values) as $field) {
            if ($field === 'updated_at') {
                continue;
            }

            $oldValues[$field] = $current->{$field};
        }

        DB::table('employees')->where('id', $employeeId)->update($values);

        $this->audit->log(
            'employee.updated',
            null,
            $oldValues,
            array_diff_key($values, ['updated_at' => null]),
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'actor_id' => $userId,
            ],
            sprintf('Employé %s mis à jour.', $employeeNumber),
        );
    }

    public function find(int $tenantId, int $establishmentId, int $employeeId): object
    {
        $employee = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $employeeId)
            ->first();

        if ($employee === null) {
            throw new RuntimeException('Employé introuvable dans cet établissement.');
        }

        return $employee;
    }

    private function assertEstablishment(int $tenantId, int $establishmentId): void
    {
        if (! DB::table('establishments')
            ->where('tenant_id', $tenantId)
            ->where('id', $establishmentId)
            ->exists()) {
            throw new RuntimeException('Établissement introuvable dans l’entreprise.');
        }
    }

    private function userBelongsToTenant(int $tenantId, int $userId): bool
    {
        return DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
