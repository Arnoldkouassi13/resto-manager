<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseNineSchemaTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_checkout_schema_adds_scope_indexes_and_the_generated_open_session_key(): void
    {
        foreach (['sales', 'payments', 'refunds', 'cash_sessions', 'cash_movements', 'documents', 'print_jobs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table [{$table}] est absente.");
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'));
        }

        $this->assertTrue(Schema::hasColumn('cash_sessions', 'open_establishment_id'));

        $expectations = [
            'cash_sessions' => ['cash_sessions_one_open_scope_unique', 'cash_sessions_scope_status_idx'],
            'cash_movements' => ['cash_movements_session_type_idx'],
            'payments' => ['payments_tenant_sale_status_idx'],
            'refunds' => ['refunds_tenant_payment_idx'],
            'documents' => ['documents_tenant_source_idx'],
            'print_jobs' => ['print_jobs_tenant_document_idx'],
        ];

        foreach ($expectations as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->pluck('name')->all();

            foreach ($indexes as $index) {
                $this->assertContains($index, $actual, "L'index [{$index}] est absent de [{$table}].");
            }
        }
    }

    public function test_validation_state_check_rejects_a_validated_sale_without_a_timestamp(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->expectException(QueryException::class);

        DB::table('sales')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'number' => 'VTE-SCHEMA-INVALID',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'idempotency_key' => 'test:schema:invalid-sale',
            'created_by' => $scenario['manager']->id,
            'validated_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_confirmation_state_check_rejects_a_confirmed_payment_without_a_timestamp(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $saleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'number' => 'VTE-SCHEMA-PAYMENT',
            'status' => 'draft',
            'currency_code' => 'XOF',
            'idempotency_key' => 'test:schema:payment-sale',
            'created_by' => $scenario['manager']->id,
            'validated_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('payments')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'sale_id' => $saleId,
            'method' => 'cash',
            'amount_minor' => 500,
            'currency_code' => 'XOF',
            'status' => 'confirmed',
            'confirmed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_only_one_open_cash_session_can_exist_per_establishment(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $now = now();

        DB::table('cash_sessions')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'opened_by' => $scenario['cashier']->id,
            'reference' => 'CS-SCHEMA-0001',
            'opening_balance_minor' => 1000,
            'theoretical_balance_minor' => 1000,
            'currency_code' => 'XOF',
            'status' => 'open',
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->expectException(QueryException::class);

        DB::table('cash_sessions')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'opened_by' => $scenario['cashier']->id,
            'reference' => 'CS-SCHEMA-0002',
            'opening_balance_minor' => 2000,
            'theoretical_balance_minor' => 2000,
            'currency_code' => 'XOF',
            'status' => 'open',
            'opened_at' => $now->copy()->addMinute(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_document_issue_state_check_rejects_an_issued_document_without_timestamp(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->expectException(QueryException::class);

        DB::table('documents')->insert([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'type' => 'receipt',
            'number' => 'RCP-SCHEMA-INVALID',
            'status' => 'issued',
            'issued_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_permission_and_role_catalogs_remain_frozen_during_phase_nine(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->assertSame(46, DB::table('permissions')->count());
        $this->assertSame(9, DB::table('roles')->where('tenant_id', $scenario['tenant']->id)->count());

        foreach (['cash.open', 'cash.close', 'sales.create', 'sales.refund', 'documents.print'] as $slug) {
            $this->assertDatabaseHas('permissions', ['slug' => $slug]);
        }
    }
}
