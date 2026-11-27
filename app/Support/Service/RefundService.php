<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Remboursements compensatoires : aucune vente validée n'est modifiée ou
 * supprimée. Les montants remboursés sont cumulés et plafonnés au total initial.
 */
final class RefundService
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly CashSessionService $cashSessions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{id: int, number: string, amount_minor: int, status: string, document_number: string}
     */
    public function refund(
        int $tenantId,
        int $establishmentId,
        int $saleId,
        int $amountMinor,
        string $reason,
        ?int $paymentId,
        int $userId,
    ): array {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Le montant remboursé doit être strictement positif.');
        }

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('Le motif du remboursement doit contenir au moins 5 caractères.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $saleId, $amountMinor, $reason, $paymentId, $userId): array {
            $sale = DB::table('sales')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('id', $saleId)
                ->lockForUpdate()
                ->first();

            if ($sale === null) {
                throw new RuntimeException('Vente introuvable dans cet établissement.');
            }

            if (! in_array((string) $sale->status, ['validated', 'refunded'], true)) {
                throw new RuntimeException('Seule une vente validée peut être remboursée.');
            }

            $alreadyRefunded = (int) DB::table('refunds')
                ->where('tenant_id', $tenantId)
                ->where('sale_id', $sale->id)
                ->where('status', 'processed')
                ->sum('amount_minor');

            if ($alreadyRefunded + $amountMinor > (int) $sale->total_minor) {
                throw new InvalidArgumentException('Le remboursement dépasse le total de la vente.');
            }

            $payment = null;

            if ($paymentId !== null) {
                $payment = DB::table('payments')
                    ->where('tenant_id', $tenantId)
                    ->where('sale_id', $sale->id)
                    ->where('id', $paymentId)
                    ->lockForUpdate()
                    ->first();

                if ($payment === null) {
                    throw new RuntimeException('Le paiement ne correspond pas à cette vente.');
                }

                if (! in_array((string) $payment->status, ['confirmed', 'refunded'], true)) {
                    throw new RuntimeException('Un paiement non confirmé ne peut pas être remboursé.');
                }

                if ($amountMinor > (int) $payment->amount_minor - $alreadyRefunded) {
                    throw new InvalidArgumentException('Le remboursement dépasse le paiement sélectionné.');
                }
            }

            $cashSession = null;

            if ($payment !== null && $payment->method === 'cash') {
                $cashSession = $this->cashSessions->requireOpen($tenantId, $establishmentId);
            }

            $now = now();
            $number = $this->documents->nextNumber($tenantId, $establishmentId, 'refund', 'RMB');
            $refundId = (int) DB::table('refunds')->insertGetId([
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'payment_id' => $payment === null ? null : $payment->id,
                'number' => $number,
                'amount_minor' => $amountMinor,
                'currency_code' => $sale->currency_code,
                'exchange_rate' => 1,
                'reason' => mb_substr($reason, 0, 120),
                'status' => 'processed',
                'created_by' => $userId,
                'processed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($cashSession !== null) {
                $this->cashSessions->recordMovement(
                    $tenantId,
                    $establishmentId,
                    (int) $cashSession->id,
                    'out',
                    $amountMinor,
                    'Remboursement '.$sale->number,
                    $userId,
                );
            }

            $document = $this->documents->create(
                $tenantId,
                $establishmentId,
                'refund',
                'refund',
                $refundId,
                [
                    'refund_id' => $refundId,
                    'refund_number' => $number,
                    'sale_id' => (int) $sale->id,
                    'sale_number' => (string) $sale->number,
                    'amount_minor' => $amountMinor,
                    'reason' => $reason,
                    'currency_code' => (string) $sale->currency_code,
                    'lines' => [
                        [
                            'label' => 'Remboursement',
                            'quantity' => 1,
                            'total_minor' => $amountMinor,
                        ],
                    ],
                    'total_minor' => $amountMinor,
                ],
                $userId,
                $number,
            );

            if ($alreadyRefunded + $amountMinor >= (int) $sale->total_minor) {
                DB::table('sales')->where('id', $sale->id)->update([
                    'status' => 'refunded',
                    'updated_at' => $now,
                ]);
            }

            $this->audit->log(
                'sale.refunded',
                null,
                [
                    'status' => (string) $sale->status,
                    'already_refunded_minor' => $alreadyRefunded,
                ],
                [
                    'refund_id' => $refundId,
                    'number' => $number,
                    'amount_minor' => $amountMinor,
                    'payment_id' => $payment === null ? null : (int) $payment->id,
                    'document_number' => $document['number'],
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'sale_id' => (int) $sale->id,
                    'sale_number' => (string) $sale->number,
                ],
                sprintf('Vente %s remboursée de %d.', $sale->number, $amountMinor),
            );

            return [
                'id' => $refundId,
                'number' => $number,
                'amount_minor' => $amountMinor,
                'status' => 'processed',
                'document_number' => $document['number'],
            ];
        });
    }
}
