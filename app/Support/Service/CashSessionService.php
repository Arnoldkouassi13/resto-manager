<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Sessions de caisse : une seule session ouverte par établissement.
 *
 * La contrainte est imposée dans le service (verrou) et doublée par une colonne
 * générée unique en base. Les paiements carte et Mobile Money n'alimentent
 * jamais le tiroir : seules les écritures espèces confirmées y sont ajoutées.
 */
final class CashSessionService
{
    private const TYPES = ['in', 'out'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{id: int, reference: string, status: string, opening_balance_minor: int, theoretical_balance_minor: int, opened_at: string}
     */
    public function open(
        int $tenantId,
        int $establishmentId,
        int $userId,
        int $openingBalanceMinor,
        string $currencyCode,
    ): array {
        if ($openingBalanceMinor < 0) {
            throw new InvalidArgumentException('Le solde d’ouverture ne peut pas être négatif.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $userId, $openingBalanceMinor, $currencyCode): array {
            if ($this->findOpen($tenantId, $establishmentId) !== null) {
                throw new RuntimeException('Une session de caisse est déjà ouverte dans cet établissement.');
            }

            $now = now();
            // Les références CS sont uniques par tenant : la séquence est partagée entre établissements.
            $sequenceEstablishmentId = (int) (
                DB::table('establishments')
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->value('id') ?? $establishmentId
            );
            $reference = $this->documents->nextNumber($tenantId, $sequenceEstablishmentId, 'cash_session', 'CS');
            $id = (int) DB::table('cash_sessions')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'opened_by' => $userId,
                'closed_by' => null,
                'reference' => $reference,
                'opening_balance_minor' => $openingBalanceMinor,
                'theoretical_balance_minor' => $openingBalanceMinor,
                'counted_balance_minor' => null,
                'difference_minor' => 0,
                'currency_code' => strtoupper($currencyCode),
                'status' => 'open',
                'opened_at' => $now,
                'closed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'cash.session_opened',
                null,
                [],
                [
                    'cash_session_id' => $id,
                    'reference' => $reference,
                    'opening_balance_minor' => $openingBalanceMinor,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'cash_session_id' => $id,
                ],
                sprintf('Session de caisse %s ouverte.', $reference),
            );

            return [
                'id' => $id,
                'reference' => $reference,
                'status' => 'open',
                'opening_balance_minor' => $openingBalanceMinor,
                'theoretical_balance_minor' => $openingBalanceMinor,
                'opened_at' => (string) $now,
            ];
        });
    }

    /**
     * @return array{id: int, reference: string, status: string, difference_minor: int, counted_balance_minor: int}
     */
    public function close(
        int $tenantId,
        int $establishmentId,
        int $cashSessionId,
        int $countedBalanceMinor,
        int $userId,
    ): array {
        if ($countedBalanceMinor < 0) {
            throw new InvalidArgumentException('Le solde compté ne peut pas être négatif.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $cashSessionId, $countedBalanceMinor, $userId): array {
            $session = $this->findForUpdate($tenantId, $establishmentId, $cashSessionId);

            if ($session->status !== 'open') {
                throw new RuntimeException('Cette session de caisse est déjà clôturée.');
            }

            $theoretical = (int) $session->theoretical_balance_minor;
            $difference = $countedBalanceMinor - $theoretical;
            $now = now();

            DB::table('cash_sessions')->where('id', $session->id)->update([
                'status' => 'closed',
                'closed_by' => $userId,
                'counted_balance_minor' => $countedBalanceMinor,
                'difference_minor' => $difference,
                'closed_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'cash.session_closed',
                null,
                [
                    'status' => 'open',
                    'theoretical_balance_minor' => $theoretical,
                ],
                [
                    'status' => 'closed',
                    'counted_balance_minor' => $countedBalanceMinor,
                    'difference_minor' => $difference,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'cash_session_id' => $session->id,
                ],
                sprintf('Session de caisse %s clôturée (écart %d).', $session->reference, $difference),
            );

            return [
                'id' => (int) $session->id,
                'reference' => (string) $session->reference,
                'status' => 'closed',
                'difference_minor' => $difference,
                'counted_balance_minor' => $countedBalanceMinor,
            ];
        });
    }

    public function requireOpen(int $tenantId, int $establishmentId): object
    {
        $session = $this->findOpen($tenantId, $establishmentId);

        if ($session === null) {
            throw new RuntimeException('Aucune session de caisse ouverte dans cet établissement.');
        }

        return $session;
    }

    public function findOpen(int $tenantId, int $establishmentId): ?object
    {
        return DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'open')
            ->orderByDesc('id')
            ->first();
    }

    public function recordMovement(
        int $tenantId,
        int $establishmentId,
        int $cashSessionId,
        string $type,
        int $amountMinor,
        string $reason,
        int $userId,
    ): int {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Type de mouvement de caisse invalide.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Le montant du mouvement doit être strictement positif.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $cashSessionId, $type, $amountMinor, $reason, $userId): int {
            $session = $this->findForUpdate($tenantId, $establishmentId, $cashSessionId);

            if ($session->status !== 'open') {
                throw new RuntimeException('Impossible d’alimenter une session de caisse clôturée.');
            }

            $delta = $type === 'in' ? $amountMinor : -$amountMinor;
            $theoretical = (int) $session->theoretical_balance_minor + $delta;

            if ($theoretical < 0) {
                throw new RuntimeException('Le solde théorique de la caisse ne peut pas être négatif.');
            }

            $now = now();
            $movementId = (int) DB::table('cash_movements')->insertGetId([
                'tenant_id' => $tenantId,
                'cash_session_id' => $session->id,
                'type' => $type,
                'amount_minor' => $amountMinor,
                'currency_code' => $session->currency_code,
                'reason' => mb_substr($reason, 0, 120),
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('cash_sessions')->where('id', $session->id)->update([
                'theoretical_balance_minor' => $theoretical,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'cash.movement_recorded',
                null,
                [],
                [
                    'cash_movement_id' => $movementId,
                    'type' => $type,
                    'amount_minor' => $amountMinor,
                    'reason' => $reason,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'cash_session_id' => $session->id,
                ],
                sprintf('Mouvement de caisse %s de %d.', $type, $amountMinor),
            );

            return $movementId;
        });
    }

    private function findForUpdate(int $tenantId, int $establishmentId, int $cashSessionId): object
    {
        $session = DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $cashSessionId)
            ->lockForUpdate()
            ->first();

        if ($session === null) {
            throw new RuntimeException('Session de caisse introuvable dans cet établissement.');
        }

        return $session;
    }
}
