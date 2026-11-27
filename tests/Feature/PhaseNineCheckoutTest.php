<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\CashSessionService;
use App\Support\Service\OrderService;
use App\Support\Service\RefundService;
use App\Support\Service\SaleCheckoutService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class PhaseNineCheckoutTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_validation_requires_an_exact_payment_sum_and_keeps_pending_money_uncounted(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $this->openSession($scenario, 1000);

        $saleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
                'total_minor' => 1500,
            ],
            [
                'product_id' => $scenario['second_product_id'],
                'quantity' => 2,
                'unit_price_minor' => 600,
                'total_minor' => 1200,
            ],
        ]);

        $invalidPayload = [
            'payments' => [
                ['method' => 'cash', 'amount_minor' => 1000],
                [
                    'method' => 'mobile_money',
                    'amount_minor' => 1600,
                    'provider' => 'mtn',
                    'provider_reference' => 'MM-P9-INVALID',
                ],
            ],
        ];

        try {
            app(SaleCheckoutService::class)->validate(
                (int) $scenario['tenant']->id,
                (int) $scenario['plateau']->id,
                $saleId,
                (int) $scenario['manager']->id,
                $invalidPayload,
                false,
            );
            $this->fail('Une somme de paiements inférieure au total devait être refusée.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('somme des paiements', $exception->getMessage());
        }

        $this->assertSame('draft', DB::table('sales')->where('id', $saleId)->value('status'));
        $this->assertSame(0, DB::table('payments')->count());

        $payload = $invalidPayload;
        $payload['payments'][1]['amount_minor'] = 1700;
        $payload['payments'][1]['provider_reference'] = 'MM-P9-001';

        $summary = app(SaleCheckoutService::class)->validate(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $saleId,
            (int) $scenario['manager']->id,
            $payload,
            false,
        );

        $this->assertSame('validated', $summary['status']);
        $this->assertSame(2700, $summary['total_minor']);
        $this->assertSame(1000, $summary['confirmed_minor']);
        $this->assertSame('confirmed', DB::table('payments')->where('sale_id', $saleId)->where('method', 'cash')->value('status'));
        $this->assertSame('pending', DB::table('payments')->where('sale_id', $saleId)->where('method', 'mobile_money')->value('status'));
        $this->assertSame('pending', DB::table('mobile_money_payments')->where('provider_reference', 'MM-P9-001')->value('status'));
        $this->assertSame(2000, (int) DB::table('cash_sessions')->where('tenant_id', $scenario['tenant']->id)->value('theoretical_balance_minor'));
        $this->assertSame(1000, (int) DB::table('cash_movements')->sum('amount_minor'));
        $this->assertSame('RCP-2026-00001', DB::table('documents')->where('source_type', 'sale')->where('source_id', $saleId)->value('number'));
    }

    public function test_non_cash_payments_do_not_require_a_cash_session_but_cash_payments_do(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $mobileSaleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['second_product_id'],
                'quantity' => 1,
                'unit_price_minor' => 600,
                'total_minor' => 600,
            ],
        ], null, 'VTE-P9-MOBILE');

        $summary = app(SaleCheckoutService::class)->validate(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $mobileSaleId,
            (int) $scenario['manager']->id,
            [
                'payments' => [[
                    'method' => 'mobile_money',
                    'amount_minor' => 600,
                    'provider' => 'wave',
                    'provider_reference' => 'MM-P9-ONLY',
                ]],
            ],
            false,
        );

        $this->assertSame('validated', $summary['status']);
        $this->assertSame(0, $summary['confirmed_minor']);
        $this->assertSame(0, DB::table('cash_sessions')->count());
        $this->assertSame(0, DB::table('cash_movements')->count());

        $cashSaleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['second_product_id'],
                'quantity' => 1,
                'unit_price_minor' => 600,
                'total_minor' => 600,
            ],
        ], null, 'VTE-P9-CASH');

        try {
            app(SaleCheckoutService::class)->validate(
                (int) $scenario['tenant']->id,
                (int) $scenario['plateau']->id,
                $cashSaleId,
                (int) $scenario['manager']->id,
                ['payments' => [['method' => 'cash', 'amount_minor' => 600]]],
                false,
            );
            $this->fail('Un paiement espèces devait exiger une session ouverte.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Aucune session de caisse ouverte', $exception->getMessage());
        }

        $this->assertSame('draft', DB::table('sales')->where('id', $cashSaleId)->value('status'));
    }

    public function test_one_open_cash_session_per_establishment_and_closure_reconciles_difference(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $service = app(CashSessionService::class);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $session = $service->open($tenantId, $establishmentId, $userId, 1000, 'XOF');
        $this->assertSame('open', $session['status']);
        $this->assertSame('CS-2026-00001', $session['reference']);

        try {
            $service->open($tenantId, $establishmentId, $userId, 500, 'XOF');
            $this->fail('Une seconde session ouverte devait être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('déjà ouverte', $exception->getMessage());
        }

        $closed = $service->close($tenantId, $establishmentId, $session['id'], 1200, $userId);
        $this->assertSame('closed', $closed['status']);
        $this->assertSame(200, $closed['difference_minor']);
        $this->assertNotNull(DB::table('cash_sessions')->where('id', $session['id'])->value('closed_at'));

        try {
            $service->close($tenantId, $establishmentId, $session['id'], 1200, $userId);
            $this->fail('Une session clôturée ne devait pas être reclose.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('déjà clôturée', $exception->getMessage());
        }

        $otherSession = $service->open(
            $tenantId,
            (int) $scenario['cocody']->id,
            $userId,
            0,
            'XOF',
        );

        $this->assertSame('open', $otherSession['status']);
        $this->assertSame(2, DB::table('cash_sessions')->count());
    }

    public function test_discount_requires_authorization_a_reason_and_the_ten_percent_cap(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $this->openSession($scenario);

        $saleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
                'total_minor' => 1500,
            ],
        ], null, 'VTE-P9-DISCOUNT');

        $checkout = app(SaleCheckoutService::class);
        $basePayload = ['payments' => [['method' => 'cash', 'amount_minor' => 1350]]];

        try {
            $checkout->validate(
                (int) $scenario['tenant']->id,
                (int) $scenario['plateau']->id,
                $saleId,
                (int) $scenario['manager']->id,
                $basePayload + ['discount_minor' => 150, 'discount_reason' => 'Remise fidélité'],
                false,
            );
            $this->fail('Une remise sans autorisation devait être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('autorisation de gestion', $exception->getMessage());
        }

        foreach ([
            [150, 'abc', 'motif d’au moins 5 caractères'],
            [200, 'Remise fidélité', 'ne peut pas dépasser 10'],
        ] as [$discountMinor, $reason, $expectedMessage]) {
            try {
                $checkout->validate(
                    (int) $scenario['tenant']->id,
                    (int) $scenario['plateau']->id,
                    $saleId,
                    (int) $scenario['manager']->id,
                    $basePayload + ['discount_minor' => $discountMinor, 'discount_reason' => $reason],
                    true,
                );
                $this->fail('Une remise invalide devait être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            }
        }

        $summary = $checkout->validate(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            $saleId,
            (int) $scenario['manager']->id,
            $basePayload + ['discount_minor' => 150, 'discount_reason' => 'Remise fidélité'],
            true,
        );

        $this->assertSame(150, $summary['discount_minor']);
        $this->assertSame(1350, $summary['total_minor']);
        $this->assertSame(1350, (int) DB::table('cash_movements')->sum('amount_minor'));
    }

    public function test_stock_is_consumed_once_from_the_reservation_and_validated_sale_is_immutable(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $this->openSession($scenario);

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $orders = app(OrderService::class);
        $order = $orders->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'currency_code' => 'XOF',
            'table_id' => $scenario['table_ids'][0],
            'assigned_server_id' => $userId,
            'items' => [
                ['product_id' => $scenario['product_id'], 'quantity' => 1],
                ['product_id' => $scenario['second_product_id'], 'quantity' => 2],
            ],
        ]);
        $orders->send($tenantId, $establishmentId, $order['order_id'], $userId);

        $orderItems = DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order['order_id'])
            ->get()
            ->keyBy(fn ($item) => (int) $item->product_id);

        $saleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
                'total_minor' => 1500,
                'order_item_id' => (int) $orderItems->get($scenario['product_id'])->id,
            ],
            [
                'product_id' => $scenario['second_product_id'],
                'quantity' => 2,
                'unit_price_minor' => 600,
                'total_minor' => 1200,
                'order_item_id' => (int) $orderItems->get($scenario['second_product_id'])->id,
            ],
        ], $order['order_id'], 'VTE-P9-STOCK');

        $checkout = app(SaleCheckoutService::class);
        $summary = $checkout->validate(
            $tenantId,
            $establishmentId,
            $saleId,
            $userId,
            ['payments' => [['method' => 'cash', 'amount_minor' => 2700]]],
            false,
        );

        $this->assertSame('validated', $summary['status']);

        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->whereIn('product_id', [$scenario['product_id'], $scenario['second_product_id']])
            ->get()
            ->keyBy(fn ($level) => (int) $level->product_id);

        $this->assertSame(9.0, (float) $levels->get($scenario['product_id'])->quantity);
        $this->assertSame(8.0, (float) $levels->get($scenario['second_product_id'])->quantity);
        $this->assertSame(0.0, (float) $levels->get($scenario['product_id'])->reserved_quantity);
        $this->assertSame(0.0, (float) $levels->get($scenario['second_product_id'])->reserved_quantity);

        $outMovements = DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('quantity', '<', 0)
            ->where('source_type', 'sale')
            ->where('source_id', $saleId)
            ->count();

        $this->assertSame(2, $outMovements);

        $replayed = $checkout->validate(
            $tenantId,
            $establishmentId,
            $saleId,
            $userId,
            ['payments' => [['method' => 'cash', 'amount_minor' => 1]]],
            false,
        );

        $this->assertSame($summary['total_minor'], $replayed['total_minor']);
        $this->assertSame('validated', DB::table('sales')->where('id', $saleId)->value('status'));
        $this->assertSame(1, DB::table('payments')->where('sale_id', $saleId)->count());
        $this->assertSame($outMovements, DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('quantity', '<', 0)
            ->where('source_type', 'sale')
            ->where('source_id', $saleId)
            ->count());
    }

    public function test_refund_is_compensatory_and_never_deletes_the_sale(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $this->openSession($scenario, 1000);

        $saleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['product_id'],
                'quantity' => 1,
                'unit_price_minor' => 1500,
                'total_minor' => 1500,
            ],
        ], null, 'VTE-P9-REFUND');

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        app(SaleCheckoutService::class)->validate(
            $tenantId,
            $establishmentId,
            $saleId,
            $userId,
            ['payments' => [['method' => 'cash', 'amount_minor' => 1500]]],
            false,
        );

        $validatedAt = DB::table('sales')->where('id', $saleId)->value('validated_at');
        $paymentId = (int) DB::table('payments')->where('sale_id', $saleId)->value('id');
        $refunds = app(RefundService::class);

        $partial = $refunds->refund($tenantId, $establishmentId, $saleId, 500, 'Retour client', $paymentId, $userId);

        $this->assertSame('processed', $partial['status']);
        $this->assertSame('RMB-2026-00001', $partial['number']);
        $this->assertSame('validated', DB::table('sales')->where('id', $saleId)->value('status'));
        $this->assertSame($validatedAt, DB::table('sales')->where('id', $saleId)->value('validated_at'));
        $this->assertSame(2000, (int) DB::table('cash_sessions')->where('tenant_id', $tenantId)->value('theoretical_balance_minor'));
        $this->assertSame(500, (int) DB::table('cash_movements')->where('type', 'out')->sum('amount_minor'));

        $full = $refunds->refund($tenantId, $establishmentId, $saleId, 1000, 'Solde remboursé', $paymentId, $userId);

        $this->assertSame('refunded', DB::table('sales')->where('id', $saleId)->value('status'));
        $this->assertSame('RMB-2026-00002', $full['number']);
        $this->assertSame($validatedAt, DB::table('sales')->where('id', $saleId)->value('validated_at'));
        $this->assertSame(1500, (int) DB::table('payments')->where('sale_id', $saleId)->sum('amount_minor'));
        $this->assertSame(1500, DB::table('sales')->where('id', $saleId)->value('total_minor'));
        $this->assertSame(2, DB::table('documents')->where('type', 'refund')->count());

        try {
            $refunds->refund($tenantId, $establishmentId, $saleId, 1, 'Montant superflue', null, $userId);
            $this->fail('Un remboursement au-delà du total devait être refusé.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('dépasse le total', $exception->getMessage());
        }
    }

    public function test_a_pending_payment_cannot_be_refunded(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);

        $saleId = $this->createSale($scenario, [
            [
                'product_id' => $scenario['second_product_id'],
                'quantity' => 1,
                'unit_price_minor' => 600,
                'total_minor' => 600,
            ],
        ], null, 'VTE-P9-PENDING-REFUND');

        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        app(SaleCheckoutService::class)->validate(
            $tenantId,
            $establishmentId,
            $saleId,
            $userId,
            [
                'payments' => [[
                    'method' => 'mobile_money',
                    'amount_minor' => 600,
                    'provider' => 'orange',
                    'provider_reference' => 'MM-P9-PENDING-REFUND',
                ]],
            ],
            false,
        );

        $paymentId = (int) DB::table('payments')->where('sale_id', $saleId)->value('id');

        try {
            app(RefundService::class)->refund(
                $tenantId,
                $establishmentId,
                $saleId,
                600,
                'Annulation client',
                $paymentId,
                $userId,
            );
            $this->fail('Un paiement en attente ne devait pas être remboursé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('non confirmé', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('refunds')->count());
        $this->assertSame('validated', DB::table('sales')->where('id', $saleId)->value('status'));
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<int, array{product_id: int, quantity: int, unit_price_minor: int, total_minor: int, order_item_id?: int|null}>  $lines
     */
    private function createSale(
        array $scenario,
        array $lines,
        ?int $orderId = null,
        string $number = 'VTE-P9-DEFAULT',
    ): int {
        $tenantId = (int) $scenario['tenant']->id;
        $now = now();
        $subtotalMinor = array_sum(array_column($lines, 'total_minor'));

        $saleId = (int) DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $scenario['plateau']->id,
            'order_id' => $orderId,
            'number' => $number,
            'status' => 'draft',
            'currency_code' => 'XOF',
            'exchange_rate' => 1,
            'subtotal_minor' => $subtotalMinor,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => $subtotalMinor,
            'idempotency_key' => 'test:sale:'.$number,
            'created_by' => $scenario['manager']->id,
            'validated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($lines as $line) {
            DB::table('sale_items')->insert([
                'tenant_id' => $tenantId,
                'sale_id' => $saleId,
                'product_id' => $line['product_id'],
                'order_item_id' => $line['order_item_id'] ?? null,
                'recipe_version_id' => null,
                'recipe_snapshot_id' => null,
                'product_name' => (string) DB::table('products')->where('id', $line['product_id'])->value('name'),
                'quantity' => $line['quantity'],
                'unit_price_minor' => $line['unit_price_minor'],
                'tax_rate' => null,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => $line['total_minor'],
                'currency_code' => 'XOF',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $saleId;
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function openSession(array $scenario, int $openingBalanceMinor = 1000): object
    {
        app(CashSessionService::class)->open(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
            (int) $scenario['manager']->id,
            $openingBalanceMinor,
            'XOF',
        );

        return app(CashSessionService::class)->requireOpen(
            (int) $scenario['tenant']->id,
            (int) $scenario['plateau']->id,
        );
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
