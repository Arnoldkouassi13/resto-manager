<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingService;
use App\Support\Stocks\StockMovementService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Validation de vente : paiements mixtes, remises plafonnées et consommation
 * de stock idempotente à partir des réservations de la commande d'origine.
 *
 * Les paiements carte et Mobile Money restent « pending » tant qu'aucun
 * prestataire réel n'a confirmé l'opération ; seuls les espèces sont comptés
 * comme encaissés et alimentent la session de caisse.
 */
final class SaleCheckoutService
{
    private const METHODS = ['cash', 'card', 'mobile_money'];

    private const MOBILE_PROVIDERS = ['mtn', 'orange', 'moov', 'wave'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly CashSessionService $cashSessions,
        private readonly PrintingService $printing,
        private readonly SettingService $settings,
        private readonly StockMovementService $stocks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *     payments: array<int, array{method: string, amount_minor: int|string, provider_reference?: string|null, provider?: string|null}>,
     *     discount_minor?: int|string|null,
     *     discount_reason?: string|null
     * }  $payload
     * @return array<string, mixed>
     */
    public function validate(
        int $tenantId,
        int $establishmentId,
        int $saleId,
        int $userId,
        array $payload,
        bool $discountAuthorized,
    ): array {
        return DB::transaction(function () use ($tenantId, $establishmentId, $saleId, $userId, $payload, $discountAuthorized): array {
            $sale = $this->findForUpdate($tenantId, $establishmentId, $saleId);

            if (in_array((string) $sale->status, ['validated', 'refunded'], true)) {
                return $this->summary($tenantId, $establishmentId, (int) $sale->id);
            }

            if ($sale->status !== 'draft') {
                throw new RuntimeException('Seule une vente en brouillon peut être validée.');
            }

            $items = DB::table('sale_items')
                ->where('tenant_id', $tenantId)
                ->where('sale_id', $sale->id)
                ->orderBy('id')
                ->get();

            if ($items->isEmpty()) {
                throw new RuntimeException('Une vente sans ligne ne peut pas être validée.');
            }

            $subtotalMinor = (int) $items->sum(fn ($item) => (int) $item->total_minor);
            $taxMinor = (int) $items->sum(fn ($item) => (int) $item->tax_minor);
            $discountMinor = $this->resolveDiscount(
                $payload['discount_minor'] ?? null,
                $payload['discount_reason'] ?? null,
                $subtotalMinor + $taxMinor,
                $discountAuthorized,
            );
            $totalMinor = $subtotalMinor + $taxMinor - $discountMinor;
            $payments = $this->normalizePayments($payload['payments'] ?? [], $totalMinor, (string) $sale->number);

            $hasCash = collect($payments)->contains(fn (array $payment) => $payment['method'] === 'cash');
            $cashSession = $hasCash ? $this->cashSessions->requireOpen($tenantId, $establishmentId) : null;

            $now = now();
            DB::table('sales')->where('id', $sale->id)->update([
                'status' => 'validated',
                'subtotal_minor' => $subtotalMinor,
                'tax_minor' => $taxMinor,
                'discount_minor' => $discountMinor,
                'total_minor' => $totalMinor,
                'validated_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($payments as $payment) {
                $paymentId = (int) DB::table('payments')->insertGetId([
                    'tenant_id' => $tenantId,
                    'sale_id' => $sale->id,
                    'method' => $payment['method'],
                    'amount_minor' => $payment['amount_minor'],
                    'currency_code' => $sale->currency_code,
                    'exchange_rate' => 1,
                    'status' => $payment['status'],
                    'provider_reference' => $payment['provider_reference'],
                    'confirmed_at' => $payment['confirmed_at'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('payment_allocations')->insert([
                    'tenant_id' => $tenantId,
                    'sale_id' => $sale->id,
                    'payment_id' => $paymentId,
                    'amount_minor' => $payment['amount_minor'],
                    'allocation_type' => 'sale',
                    'metadata' => json_encode(['method' => $payment['method']], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($payment['method'] === 'mobile_money') {
                    DB::table('mobile_money_payments')->insert([
                        'tenant_id' => $tenantId,
                        'payment_id' => $paymentId,
                        'provider' => $payment['provider'],
                        'provider_reference' => $payment['provider_reference'],
                        'amount_minor' => $payment['amount_minor'],
                        'currency_code' => $sale->currency_code,
                        'status' => 'pending',
                        'callback_payload' => null,
                        'confirmed_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($payment['method'] === 'cash') {
                    $this->cashSessions->recordMovement(
                        $tenantId,
                        $establishmentId,
                        (int) $cashSession->id,
                        'in',
                        $payment['amount_minor'],
                        'Vente '.$sale->number,
                        $userId,
                    );
                }
            }

            $document = $this->documents->create(
                $tenantId,
                $establishmentId,
                'receipt',
                'sale',
                (int) $sale->id,
                [
                    'sale_id' => (int) $sale->id,
                    'sale_number' => (string) $sale->number,
                    'currency_code' => (string) $sale->currency_code,
                    'subtotal_minor' => $subtotalMinor,
                    'tax_minor' => $taxMinor,
                    'discount_minor' => $discountMinor,
                    'total_minor' => $totalMinor,
                    'lines' => $items->map(fn ($item) => [
                        'label' => (string) $item->product_name,
                        'quantity' => (float) $item->quantity,
                        'total_minor' => (int) $item->total_minor,
                    ])->all(),
                ],
                $userId,
            );

            if ($this->settings->get('auto_print_receipt')) {
                $this->printing->enqueue($tenantId, $establishmentId, $document['id'], null, $userId);
            }

            $this->consumeStock($tenantId, $establishmentId, $sale, $items, $userId);

            $this->audit->log(
                'sale.validated',
                null,
                ['status' => 'draft'],
                [
                    'status' => 'validated',
                    'sale_id' => (int) $sale->id,
                    'total_minor' => $totalMinor,
                    'payments' => count($payments),
                    'document_number' => $document['number'],
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'sale_id' => (int) $sale->id,
                    'sale_number' => (string) $sale->number,
                ],
                sprintf('Vente %s validée pour %d.', $sale->number, $totalMinor),
            );

            return $this->summary($tenantId, $establishmentId, (int) $sale->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(int $tenantId, int $establishmentId, int $saleId): array
    {
        $sale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $saleId)
            ->first();

        if ($sale === null) {
            throw new RuntimeException('Vente introuvable dans cet établissement.');
        }

        $payments = DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->where('sale_id', $sale->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($payment) => [
                'id' => (int) $payment->id,
                'method' => (string) $payment->method,
                'amount_minor' => (int) $payment->amount_minor,
                'status' => (string) $payment->status,
                'provider_reference' => $payment->provider_reference,
            ])
            ->all();

        $document = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('source_type', 'sale')
            ->where('source_id', $sale->id)
            ->where('type', 'receipt')
            ->orderByDesc('id')
            ->first();

        $confirmedMinor = collect($payments)
            ->filter(fn (array $payment) => in_array($payment['status'], ['confirmed', 'refunded'], true))
            ->sum(fn (array $payment) => $payment['amount_minor']);

        return [
            'id' => (int) $sale->id,
            'number' => (string) $sale->number,
            'status' => (string) $sale->status,
            'currency_code' => (string) $sale->currency_code,
            'subtotal_minor' => (int) $sale->subtotal_minor,
            'tax_minor' => (int) $sale->tax_minor,
            'discount_minor' => (int) $sale->discount_minor,
            'total_minor' => (int) $sale->total_minor,
            'confirmed_minor' => (int) $confirmedMinor,
            'validated_at' => $sale->validated_at,
            'payments' => $payments,
            'document_id' => $document === null ? null : (int) $document->id,
            'document_number' => $document === null ? null : (string) $document->number,
        ];
    }

    private function findForUpdate(int $tenantId, int $establishmentId, int $saleId): object
    {
        $sale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $saleId)
            ->lockForUpdate()
            ->first();

        if ($sale === null) {
            throw new RuntimeException('Vente introuvable dans cet établissement.');
        }

        return $sale;
    }

    private function resolveDiscount(
        mixed $discountMinor,
        mixed $reason,
        int $baseMinor,
        bool $authorized,
    ): int {
        $discount = (int) ($discountMinor ?? 0);

        if ($discount === 0) {
            return 0;
        }

        if (! $authorized) {
            throw new RuntimeException('Une remise exige une autorisation de gestion.');
        }

        if ($discount < 0) {
            throw new InvalidArgumentException('La remise ne peut pas être négative.');
        }

        if (trim((string) $reason) === '' || mb_strlen(trim((string) $reason)) < 5) {
            throw new InvalidArgumentException('Une remise exige un motif d’au moins 5 caractères.');
        }

        $maximum = intdiv($baseMinor, 10);

        if ($discount > $maximum) {
            throw new InvalidArgumentException(sprintf('La remise ne peut pas dépasser 10 %% du montant (max. %d).', $maximum));
        }

        return $discount;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawPayments
     * @return array<int, array<string, mixed>>
     */
    private function normalizePayments(array $rawPayments, int $totalMinor, string $saleNumber): array
    {
        if ($rawPayments === []) {
            throw new InvalidArgumentException('Au moins un paiement est requis.');
        }

        $payments = [];
        $sum = 0;

        foreach ($rawPayments as $index => $rawPayment) {
            if (! is_array($rawPayment)) {
                throw new InvalidArgumentException('Paiement invalide.');
            }

            $method = (string) ($rawPayment['method'] ?? '');
            $amountMinor = (int) ($rawPayment['amount_minor'] ?? 0);

            if (! in_array($method, self::METHODS, true)) {
                throw new InvalidArgumentException('Méthode de paiement inconnue.');
            }

            if ($amountMinor <= 0) {
                throw new InvalidArgumentException('Le montant de chaque paiement doit être strictement positif.');
            }

            $reference = trim((string) ($rawPayment['provider_reference'] ?? ''));

            if ($method === 'cash') {
                $reference = null;
            } elseif ($method === 'mobile_money') {
                $provider = strtolower(trim((string) ($rawPayment['provider'] ?? '')));

                if (! in_array($provider, self::MOBILE_PROVIDERS, true)) {
                    throw new InvalidArgumentException('Opérateur Mobile Money inconnu.');
                }

                if ($reference === '') {
                    throw new InvalidArgumentException('Une référence prestataire est requise pour Mobile Money.');
                }
            } else {
                $reference = $reference === '' ? sprintf('CARD-%s-%d', $saleNumber, $index + 1) : $reference;
            }

            if ($reference !== null && mb_strlen($reference) > 120) {
                throw new InvalidArgumentException('Référence prestataire trop longue.');
            }

            $sum += $amountMinor;
            $payments[] = [
                'method' => $method,
                'amount_minor' => $amountMinor,
                'provider' => $method === 'mobile_money' ? strtolower(trim((string) ($rawPayment['provider'] ?? ''))) : null,
                'provider_reference' => $reference,
                'status' => $method === 'cash' ? 'confirmed' : 'pending',
                'confirmed_at' => $method === 'cash' ? now() : null,
            ];
        }

        if ($sum !== $totalMinor) {
            throw new InvalidArgumentException(sprintf(
                'La somme des paiements (%d) doit être égale au total de la vente (%d).',
                $sum,
                $totalMinor,
            ));
        }

        return $payments;
    }

    /**
     * @param  Collection<int, object>  $items
     */
    private function consumeStock(
        int $tenantId,
        int $establishmentId,
        object $sale,
        Collection $items,
        int $userId,
    ): void {
        if ($sale->order_id === null) {
            return;
        }

        $order = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $sale->order_id)
            ->lockForUpdate()
            ->first();

        if ($order === null || $order->stock_reservation_details === null) {
            return;
        }

        $decoded = json_decode((string) $order->stock_reservation_details, true);
        $details = is_array($decoded) ? collect($decoded)->filter(fn ($detail) => is_array($detail)) : collect();

        if ($details->isEmpty()) {
            return;
        }

        $detailsByItem = $details->groupBy(fn (array $detail) => (int) ($detail['order_item_id'] ?? 0));
        $orderItems = DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order->id)
            ->get()
            ->keyBy(fn ($item) => (int) $item->id);

        foreach ($items as $item) {
            $orderItemId = $item->order_item_id === null ? 0 : (int) $item->order_item_id;
            $reservationLines = $detailsByItem->get($orderItemId);

            if ($reservationLines === null || ! $orderItems->has($orderItemId)) {
                continue;
            }

            $orderedQuantity = (float) $orderItems->get($orderItemId)->quantity;

            if ($orderedQuantity <= 0) {
                continue;
            }

            $ratio = min(1.0, (float) $item->quantity / $orderedQuantity);

            foreach ($reservationLines->values() as $index => $detail) {
                $quantity = round((float) ($detail['quantity'] ?? 0) * $ratio, 6);
                $productId = (int) ($detail['product_id'] ?? 0);
                $unitId = (int) ($detail['unit_id'] ?? 0);

                if ($quantity <= 0 || $productId <= 0 || $unitId <= 0) {
                    continue;
                }

                $reference = sprintf('%s-CONSO', $sale->number);

                $this->stocks->release(
                    $tenantId,
                    $establishmentId,
                    $productId,
                    null,
                    $unitId,
                    $quantity,
                    $reference,
                    $userId,
                );

                $this->stocks->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'product_id' => $productId,
                    'variant_id' => null,
                    'unit_id' => $unitId,
                    'direction' => 'out',
                    'type' => 'sale',
                    'quantity' => $quantity,
                    'source_type' => 'sale',
                    'source_id' => (int) $sale->id,
                    'reference' => $reference,
                    'idempotency_key' => sprintf('sale-validation:%d:%d:%d', $sale->id, (int) $item->id, $index),
                    'user_id' => $userId,
                ]);
            }
        }
    }
}
