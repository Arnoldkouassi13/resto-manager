<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\Service\EmployeeService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class EmployeeServiceTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_employee_creation_and_update_are_audited_and_tenant_scoped(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $employee = app(EmployeeService::class)->create($tenantId, $establishmentId, [
            'employee_number' => 'EMP-SERVICE-01',
            'name' => 'Koffi Brou',
            'position' => 'Serveur',
            'email' => 'koffi@resto.test',
            'phone' => '+225 01 02 03 04',
            'hired_at' => '2026-01-01',
            'status' => 'active',
            'user_id' => null,
        ], $userId);

        $this->assertSame('EMP-SERVICE-01', $employee['employee_number']);
        $this->assertDatabaseHas('employees', [
            'id' => $employee['id'],
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenantId,
            'action' => 'employee.created',
        ]);

        try {
            app(EmployeeService::class)->create($tenantId, $establishmentId, [
                'employee_number' => 'EMP-SERVICE-01',
                'name' => 'Doublon',
                'status' => 'active',
            ], $userId);
            $this->fail('Un matricule dupliqué devait être refusé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('matricule', $exception->getMessage());
        }

        app(EmployeeService::class)->update($tenantId, $establishmentId, $employee['id'], [
            'employee_number' => 'EMP-SERVICE-01',
            'name' => 'Koffi Brou',
            'position' => 'Chef de salle',
            'status' => 'inactive',
            'user_id' => null,
        ], $userId);

        $this->assertSame('inactive', DB::table('employees')->where('id', $employee['id'])->value('status'));
        $this->assertSame('Chef de salle', DB::table('employees')->where('id', $employee['id'])->value('position'));
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenantId,
            'action' => 'employee.updated',
        ]);

        $updatedLog = DB::table('audit_logs')
            ->where('action', 'employee.updated')
            ->orderByDesc('id')
            ->first();
        $newValues = json_decode((string) $updatedLog->new_values, true, 512, JSON_THROW_ON_ERROR);
        $oldValues = json_decode((string) $updatedLog->old_values, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('inactive', $newValues['status']);
        $this->assertSame('active', $oldValues['status']);
    }

    public function test_cross_establishment_and_cross_tenant_employees_are_invisible(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $userId = (int) $scenario['manager']->id;
        $service = app(EmployeeService::class);

        try {
            $service->create($tenantId, (int) $scenario['otherEstablishment']->id, [
                'employee_number' => 'EMP-FOREIGN-ESTABLISHMENT',
                'name' => 'Établissement étranger',
                'status' => 'active',
            ], $userId);
            $this->fail('Un établissement d’une autre entreprise ne devait pas être accepté.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Établissement introuvable', $exception->getMessage());
        }

        $employeeId = $service->create($tenantId, (int) $scenario['plateau']->id, [
            'employee_number' => 'EMP-PLATEAU',
            'name' => 'Présent au Plateau',
            'status' => 'active',
        ], $userId)['id'];

        try {
            $service->find($tenantId, (int) $scenario['cocody']->id, $employeeId);
            $this->fail('Un employé d’un autre établissement ne devait pas être visible.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('introuvable', $exception->getMessage());
        }

        $foreignEmployeeId = $this->tenantBypass(function () use ($scenario): int {
            $now = now();

            return (int) DB::table('employees')->insertGetId([
                'tenant_id' => $scenario['otherTenant']->id,
                'establishment_id' => $scenario['otherEstablishment']->id,
                'user_id' => null,
                'employee_number' => 'EMP-AWA',
                'name' => 'Autre entreprise',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        try {
            $service->find($tenantId, (int) $scenario['plateau']->id, $foreignEmployeeId);
            $this->fail('Un employé d’une autre entreprise ne devait pas être visible.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('introuvable', $exception->getMessage());
        }
    }

    public function test_invalid_status_and_foreign_linked_user_are_rejected(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->activateContext($scenario);

        $service = app(EmployeeService::class);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        try {
            $service->create($tenantId, $establishmentId, [
                'employee_number' => 'EMP-INVALID-STATUS',
                'name' => 'Statut invalide',
                'status' => 'suspended',
            ], $userId);
            $this->fail('Un statut inconnu devait être refusé.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Statut employé invalide', $exception->getMessage());
        }

        $foreignUserId = (int) $this->tenantBypass(fn () => User::factory()->create([
            'email' => 'outsider@resto.test',
        ]))->id;

        try {
            $service->create($tenantId, $establishmentId, [
                'employee_number' => 'EMP-FOREIGN-USER',
                'name' => 'Lien utilisateur étranger',
                'status' => 'active',
                'user_id' => $foreignUserId,
            ], $userId);
            $this->fail('Un utilisateur sans membership dans l’entreprise devait être refusé.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('n’appartient pas', $exception->getMessage());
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
}
