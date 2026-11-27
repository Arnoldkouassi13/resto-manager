<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseNineHttpTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_cashier_can_open_cash_validate_a_sale_and_print_its_receipt(): void
    {
        $scenario = $this->buildServiceScenario();
        $cashier = $scenario['cashier'];

        $this->actingAs($cashier)->get('/cash')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cash/Index')
                ->where('session', null)
                ->where('can.open', true)
                ->where('can.close', true));

        $this->actingAs($cashier)->post('/cash/open', ['opening_balance_minor' => 10000])
            ->assertSessionHasNoErrors();

        $this->actingAs($cashier)->get('/cash')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cash/Index')
                ->where('session.reference', 'CS-2026-00001')
                ->where('session.theoretical_balance_minor', 10000)
                ->has('movements', 0));

        $saleId = $this->insertSale(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $cashier->id,
            (int) $scenario['second_product_id'],
            600,
            'VTE-HTTP-0001',
        );

        $this->actingAs($cashier)->get('/sales')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Index')
                ->has('sales', 1)
                ->where('sales.0.status', 'draft')
                ->where('can.create', true)
                ->where('can.refund', false));

        $this->actingAs($cashier)->post('/sales/'.$saleId.'/validate', [
            'payments' => [
                ['method' => 'cash', 'amount_minor' => 600],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('validated', DB::table('sales')->where('id', $saleId)->value('status'));
        $this->assertSame('confirmed', DB::table('payments')->where('sale_id', $saleId)->value('status'));
        $this->assertSame(10600, (int) DB::table('cash_sessions')->value('theoretical_balance_minor'));

        $this->actingAs($cashier)->post('/sales/'.$saleId.'/refund', [
            'amount_minor' => 200,
            'reason' => 'Retour client',
        ])->assertForbidden();

        $documentId = (int) DB::table('documents')->where('source_type', 'sale')->where('source_id', $saleId)->value('id');

        $this->actingAs($cashier)->get('/documents')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Documents/Index')
                ->has('documents', 1)
                ->where('documents.0.type', 'receipt')
                ->where('can.print', true)
                ->where('can.managePrinters', false));

        $this->actingAs($cashier)->get('/documents/'.$documentId.'/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $pdf = $this->actingAs($cashier)->get('/documents/'.$documentId.'/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);

        $printerId = (int) DB::table('printers')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['plateau']->id,
            'name' => 'Caisse HTTP',
            'driver' => 'escpos',
            'connection' => null,
            'paper_size' => '80mm',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($cashier)->post('/documents/'.$documentId.'/print', ['printer_id' => $printerId])
            ->assertSessionHasNoErrors();

        $this->assertSame('queued', DB::table('print_jobs')->where('document_id', $documentId)->value('status'));
        $this->assertSame(0, (int) DB::table('print_jobs')->where('document_id', $documentId)->value('attempts'));
    }

    public function test_manager_can_refund_and_foreign_checkout_resources_return_not_found(): void
    {
        $scenario = $this->buildServiceScenario();
        $manager = $scenario['manager'];

        $this->actingAs($manager)->post('/cash/open', ['opening_balance_minor' => 5000])
            ->assertSessionHasNoErrors();

        $saleId = $this->insertSale(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $manager->id,
            (int) $scenario['second_product_id'],
            600,
            'VTE-HTTP-0002',
        );

        $this->actingAs($manager)->post('/sales/'.$saleId.'/validate', [
            'payments' => [
                ['method' => 'cash', 'amount_minor' => 600],
            ],
        ])->assertSessionHasNoErrors();

        $this->actingAs($manager)->post('/sales/'.$saleId.'/refund', [
            'amount_minor' => 600,
            'reason' => 'Annulation complète',
        ])->assertSessionHasNoErrors();

        $this->assertSame('refunded', DB::table('sales')->where('id', $saleId)->value('status'));

        $now = now();
        $otherEstablishmentSaleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['cocody']->id,
            'number' => 'VTE-HTTP-COCODY',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'idempotency_key' => 'test:http:cocody-sale',
            'created_by' => $manager->id,
            'validated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherEstablishmentDocumentId = (int) DB::table('documents')->insertGetId([
            'tenant_id' => $scenario['tenant']->id,
            'establishment_id' => $scenario['cocody']->id,
            'type' => 'receipt',
            'number' => 'RCP-HTTP-COCODY',
            'status' => 'issued',
            'issued_at' => $now,
            'created_by' => $manager->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignSaleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'number' => 'VTE-HTTP-AWA',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'idempotency_key' => 'test:http:foreign-sale',
            'created_by' => $manager->id,
            'validated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $foreignDocumentId = (int) DB::table('documents')->insertGetId([
            'tenant_id' => $scenario['otherTenant']->id,
            'establishment_id' => $scenario['otherEstablishment']->id,
            'type' => 'receipt',
            'number' => 'RCP-HTTP-AWA',
            'status' => 'issued',
            'issued_at' => $now,
            'created_by' => $manager->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($manager)->get('/documents/'.$otherEstablishmentDocumentId.'/pdf')->assertNotFound();
        $this->actingAs($manager)->get('/documents/'.$foreignDocumentId.'/pdf')->assertNotFound();
        $this->actingAs($manager)->post('/sales/'.$otherEstablishmentSaleId.'/refund', [
            'amount_minor' => 100,
            'reason' => 'Remboursement interétablissement',
        ])->assertNotFound();
        $this->actingAs($manager)->post('/sales/'.$foreignSaleId.'/refund', [
            'amount_minor' => 100,
            'reason' => 'Remboursement interentreprise',
        ])->assertNotFound();
        $this->actingAs($manager)->post('/documents/'.$foreignDocumentId.'/print')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function insertSale(
        int $tenantId,
        int $establishmentId,
        int $createdBy,
        int $productId,
        int $priceMinor,
        string $number,
    ): int {
        $now = now();
        $saleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => $number,
            'status' => 'draft',
            'currency_code' => 'XOF',
            'exchange_rate' => 1,
            'subtotal_minor' => $priceMinor,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => $priceMinor,
            'idempotency_key' => 'test:http:'.$number,
            'created_by' => $createdBy,
            'validated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('sale_items')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'product_id' => $productId,
            'product_name' => (string) DB::table('products')->where('id', $productId)->value('name'),
            'quantity' => 1,
            'unit_price_minor' => $priceMinor,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => $priceMinor,
            'currency_code' => 'XOF',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $saleId;
    }
}
