<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\RefundService;
use App\Support\Service\SaleCheckoutService;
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

final class SaleController extends Controller
{
    private const METHODS = ['cash', 'card', 'mobile_money'];

    public function __construct(
        private readonly SaleCheckoutService $checkout,
        private readonly RefundService $refunds,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $rows = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        $items = DB::table('sale_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get()
            ->groupBy('sale_id');

        $payments = DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get()
            ->groupBy('sale_id');

        $refunds = DB::table('refunds')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $rows->pluck('id')->all())
            ->orderByDesc('id')
            ->get()
            ->groupBy('sale_id');

        $sales = $rows->map(function ($row) use ($items, $payments, $refunds): array {
            $salePayments = $payments->get((int) $row->id, collect());

            return [
                'id' => (int) $row->id,
                'number' => (string) $row->number,
                'status' => (string) $row->status,
                'currency_code' => (string) $row->currency_code,
                'subtotal_minor' => (int) $row->subtotal_minor,
                'tax_minor' => (int) $row->tax_minor,
                'discount_minor' => (int) $row->discount_minor,
                'total_minor' => (int) $row->total_minor,
                'confirmed_minor' => (int) $salePayments
                    ->filter(fn ($payment) => in_array((string) $payment->status, ['confirmed', 'refunded'], true))
                    ->sum(fn ($payment) => (int) $payment->amount_minor),
                'validated_at' => $row->validated_at,
                'created_at' => $row->created_at,
                'items' => $items->get((int) $row->id, collect())->map(fn ($item) => [
                    'id' => (int) $item->id,
                    'product_name' => (string) $item->product_name,
                    'quantity' => (float) $item->quantity,
                    'total_minor' => (int) $item->total_minor,
                ])->all(),
                'payments' => $salePayments->map(fn ($payment) => [
                    'id' => (int) $payment->id,
                    'method' => (string) $payment->method,
                    'amount_minor' => (int) $payment->amount_minor,
                    'status' => (string) $payment->status,
                    'provider_reference' => $payment->provider_reference,
                ])->all(),
                'refunded_minor' => (int) $refunds->get((int) $row->id, collect())->sum(fn ($refund) => (int) $refund->amount_minor),
            ];
        })->all();

        return Inertia::render('Sales/Index', [
            'sales' => $sales,
            'currencyCode' => (string) $establishment->effectiveCurrency(),
            'methods' => self::METHODS,
            'can' => [
                'create' => $request->user()->hasPermission('sales.create', $establishment),
                'refund' => $request->user()->hasPermission('sales.refund', $establishment),
            ],
        ]);
    }

    public function validate(Request $request, TenantContext $context, int $sale): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();
        $this->assertSaleExists($tenantId, $establishmentId, $sale);

        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', Rule::in(self::METHODS)],
            'payments.*.amount_minor' => ['required', 'integer', 'min:1'],
            'payments.*.provider' => ['nullable', 'string', 'max:40'],
            'payments.*.provider_reference' => ['nullable', 'string', 'max:120'],
            'discount_minor' => ['nullable', 'integer', 'min:0'],
            'discount_reason' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->checkout->validate(
                $tenantId,
                $establishmentId,
                $sale,
                (int) $request->user()->getKey(),
                [
                    'payments' => array_values(array_map(fn (array $payment): array => [
                        'method' => (string) $payment['method'],
                        'amount_minor' => (int) $payment['amount_minor'],
                        'provider' => $payment['provider'] ?? null,
                        'provider_reference' => $payment['provider_reference'] ?? null,
                    ], $data['payments'])),
                    'discount_minor' => $data['discount_minor'] ?? null,
                    'discount_reason' => $data['discount_reason'] ?? null,
                ],
                $request->user()->hasPermission('sales.refund', $establishment),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'payments');
        }

        return back()->with('success', 'Vente validée ; les paiements non confirmés restent en attente.');
    }

    public function refund(Request $request, TenantContext $context, int $sale): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();
        $this->assertSaleExists($tenantId, $establishmentId, $sale);

        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:120'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $paymentId = ($data['payment_id'] ?? null) === null ? null : (int) $data['payment_id'];

        if ($paymentId !== null) {
            $exists = DB::table('payments')
                ->where('tenant_id', $tenantId)
                ->where('sale_id', $sale)
                ->where('id', $paymentId)
                ->exists();

            if (! $exists) {
                abort(404);
            }
        }

        try {
            $this->refunds->refund(
                $tenantId,
                $establishmentId,
                $sale,
                (int) $data['amount_minor'],
                (string) $data['reason'],
                $paymentId,
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'amount_minor');
        }

        return back()->with('success', 'Remboursement compensatoire enregistré.');
    }

    private function assertSaleExists(int $tenantId, int $establishmentId, int $saleId): void
    {
        $exists = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $saleId)
            ->exists();

        if (! $exists) {
            abort(404);
        }
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
