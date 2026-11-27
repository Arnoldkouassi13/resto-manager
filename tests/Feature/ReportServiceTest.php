<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\ReportService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class ReportServiceTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_sales_report_reconstructs_totals_from_validated_sale_payment_and_refund_pieces(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $today = now()->toDateString();
        $saleId = $this->insertSale($tenantId, $establishmentId, $userId, 'VTE-RPT-0001', 2700);

        DB::table('payments')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'method' => 'cash',
            'amount_minor' => 1000,
            'currency_code' => 'XOF',
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'method' => 'mobile_money',
            'amount_minor' => 1700,
            'currency_code' => 'XOF',
            'status' => 'pending',
            'provider_reference' => 'MM-RPT-0001',
            'confirmed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('refunds')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'number' => 'RMB-RPT-0001',
            'amount_minor' => 700,
            'currency_code' => 'XOF',
            'reason' => 'Retour partiel',
            'status' => 'processed',
            'created_by' => $userId,
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $report = app(ReportService::class)->generate(
            $tenantId,
            $establishmentId,
            'sales',
            $today,
            $today,
            'XOF',
            $userId,
        );

        $this->assertSame('RPT-'.now()->year.'-00001', $report['number']);
        $this->assertSame(2700, $report['totals']['gross_minor']);
        $this->assertSame(2700, $report['totals']['declared_minor']);
        $this->assertSame(1000, $report['totals']['confirmed_minor']);
        $this->assertSame(1700, $report['totals']['pending_minor']);
        $this->assertSame(700, $report['totals']['refunded_minor']);
        $this->assertSame(2000, $report['totals']['net_minor']);
        $this->assertSame(2000, $report['totals']['total_minor']);
        $this->assertContains('sale:VTE-RPT-0001', $report['sources']);
        $this->assertContains('refund:RMB-RPT-0001', $report['sources']);

        $document = DB::table('documents')->where('id', $report['id'])->first();
        $this->assertSame('report', $document->type);
        $this->assertSame('issued', $document->status);
        $metadata = json_decode((string) $document->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('sales', $metadata['report_type']);
        $this->assertSame(2000, $metadata['total_minor']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.generated']);
    }

    public function test_margin_report_flags_missing_snapshot_without_using_a_mutable_cost(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $today = now()->toDateString();
        $saleId = $this->insertSale($tenantId, $establishmentId, $userId, 'VTE-RPT-0002', 1500);

        DB::table('sale_items')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'product_id' => $scenario['product_id'],
            'recipe_snapshot_id' => null,
            'product_name' => 'service plat',
            'quantity' => 1,
            'unit_price_minor' => 1500,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => 1500,
            'currency_code' => 'XOF',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_prices')->where('product_id', $scenario['product_id'])->update(['cost_minor' => 9999]);

        $report = app(ReportService::class)->generate(
            $tenantId,
            $establishmentId,
            'margins',
            $today,
            $today,
            'XOF',
            $userId,
        );

        $this->assertSame(1, $report['totals']['unpriced_items']);
        $this->assertSame(0, $report['totals']['priced_items']);
        $this->assertSame(0, $report['totals']['margin_minor']);
        $this->assertSame([], $report['sources']);
        $this->assertSame([
            'label' => 'Marge non calculable / pièce manquante',
            'quantity' => '1',
            'total_minor' => null,
        ], $report['lines'][0]);
    }

    public function test_stock_report_uses_signed_movements_instead_of_mutable_levels(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;
        $today = now()->toDateString();

        foreach ([
            ['reception', 5, 'purchase_receipt', 1, 'RECEPTION-RPT-0001'],
            ['sale', -2, 'sale', 1, 'sale-validation:1:0'],
        ] as [$type, $quantity, $sourceType, $sourceId, $reference]) {
            DB::table('stock_movements')->insert([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $scenario['product_id'],
                'variant_id' => null,
                'unit_id' => $scenario['unit_id'],
                'stock_level_id' => DB::table('stock_levels')
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $scenario['product_id'])
                    ->value('id'),
                'type' => $type,
                'quantity' => $quantity,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $reference,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $report = app(ReportService::class)->generate(
            $tenantId,
            $establishmentId,
            'stocks',
            $today,
            $today,
            'XOF',
            $userId,
        );

        $this->assertEquals(5, $report['totals']['in_quantity']);
        $this->assertEquals(2, $report['totals']['out_quantity']);
        $this->assertEquals(3, $report['totals']['net_quantity']);
        $this->assertSame(2, $report['totals']['movements']);
        $this->assertTrue(collect($report['sources'])->contains(
            fn (string $source): bool => str_contains($source, 'sale-validation:1:0'),
        ));

        DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $scenario['product_id'])
            ->update(['quantity' => 999, 'reserved_quantity' => 888]);

        $secondReport = app(ReportService::class)->generate(
            $tenantId,
            $establishmentId,
            'stocks',
            $today,
            $today,
            'XOF',
            $userId,
        );

        $this->assertSame($report['totals'], $secondReport['totals']);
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

    private function insertSale(
        int $tenantId,
        int $establishmentId,
        int $userId,
        string $number,
        int $totalMinor,
    ): int {
        $now = now();

        return (int) DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => $number,
            'status' => 'validated',
            'currency_code' => 'XOF',
            'exchange_rate' => 1,
            'subtotal_minor' => $totalMinor,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => $totalMinor,
            'idempotency_key' => 'test:rpt:'.$number,
            'created_by' => $userId,
            'validated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
