<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Comptes et flux de trésorerie.
 *
 * Le solde d'un compte est toujours recalculé sous verrou dans la même
 * transaction que l'écriture qui l'affecte : aucune sortie ne peut rendre un
 * compte négatif, y compris lors d'un règlement de dépense concurrent.
 */
final class TreasuryService
{
    private const DIRECTIONS = ['in', 'out'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{id: int, code: string, name: string, current_balance_minor: int}
     */
    public function createAccount(
        int $tenantId,
        ?int $establishmentId,
        string $name,
        string $code,
        string $currencyCode,
        int $openingBalanceMinor,
    ): array {
        $name = trim($name);
        $code = strtoupper(trim($code));

        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Le nom du compte doit contenir entre 1 et 120 caractères.');
        }

        if ($code === '' || mb_strlen($code) > 40) {
            throw new InvalidArgumentException('Le code du compte doit contenir entre 1 et 40 caractères.');
        }

        if (strlen($currencyCode) !== 3) {
            throw new InvalidArgumentException('Le code devise du compte est invalide.');
        }

        if ($openingBalanceMinor < 0) {
            throw new InvalidArgumentException('Le solde d’ouverture ne peut pas être négatif.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $name, $code, $currencyCode, $openingBalanceMinor): array {
            $exists = DB::table('treasury_accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                throw new RuntimeException('Un compte de trésorerie utilise déjà ce code.');
            }

            $now = now();
            $id = (int) DB::table('treasury_accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'name' => mb_substr($name, 0, 120),
                'code' => mb_substr($code, 0, 40),
                'currency_code' => strtoupper($currencyCode),
                'opening_balance_minor' => $openingBalanceMinor,
                'current_balance_minor' => $openingBalanceMinor,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'treasury.account_created',
                null,
                [],
                [
                    'treasury_account_id' => $id,
                    'code' => $code,
                    'opening_balance_minor' => $openingBalanceMinor,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'treasury_account_id' => $id,
                ],
                sprintf('Compte de trésorerie %s créé.', $code),
            );

            return [
                'id' => $id,
                'code' => $code,
                'name' => $name,
                'current_balance_minor' => $openingBalanceMinor,
            ];
        });
    }

    /**
     * @return array{id: int, number: string, status: string}
     */
    public function payExpense(
        int $tenantId,
        int $establishmentId,
        int $expenseId,
        int $accountId,
        string $currencyCode,
        int $amountMinor,
        string $description,
        string $transactionDate,
        int $userId,
    ): array {
        return $this->recordTransaction(
            $tenantId,
            $establishmentId,
            $accountId,
            'out',
            $amountMinor,
            $currencyCode,
            $description,
            $transactionDate,
            $userId,
            'expense',
            $expenseId,
        );
    }

    /**
     * @return array{id: int, number: string, status: string}
     */
    public function recordTransaction(
        int $tenantId,
        int $establishmentId,
        int $accountId,
        string $direction,
        int $amountMinor,
        string $currencyCode,
        string $description,
        string $transactionDate,
        int $userId,
        ?string $sourceType = 'manual',
        ?int $sourceId = null,
    ): array {
        if (! in_array($direction, self::DIRECTIONS, true)) {
            throw new InvalidArgumentException('Sens de mouvement de trésorerie invalide.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Le montant du mouvement doit être strictement positif.');
        }

        $description = trim($description);

        if ($description === '' || mb_strlen($description) > 160) {
            throw new InvalidArgumentException('La description du mouvement doit contenir entre 1 et 160 caractères.');
        }

        $this->assertDate($transactionDate);

        return DB::transaction(function () use ($tenantId, $establishmentId, $accountId, $direction, $amountMinor, $currencyCode, $description, $transactionDate, $sourceType, $sourceId, $userId): array {
            $account = $this->findAccountForUpdate($tenantId, $establishmentId, $accountId);

            if (! $account->is_active) {
                throw new RuntimeException('Ce compte de trésorerie est désactivé.');
            }

            if (strtoupper((string) $account->currency_code) !== strtoupper($currencyCode)) {
                throw new InvalidArgumentException('La devise du mouvement ne correspond pas à celle du compte.');
            }

            $balance = (int) $account->current_balance_minor + ($direction === 'in' ? $amountMinor : -$amountMinor);

            if ($balance < 0) {
                throw new RuntimeException('Le solde du compte de trésorerie ne peut pas être négatif.');
            }

            $now = now();
            $transactionId = (int) DB::table('treasury_transactions')->insertGetId([
                'tenant_id' => $tenantId,
                'treasury_account_id' => $account->id,
                'direction' => $direction,
                'amount_minor' => $amountMinor,
                'currency_code' => strtoupper($currencyCode),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'description' => mb_substr($description, 0, 160),
                'transaction_date' => $transactionDate,
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('treasury_accounts')->where('id', $account->id)->update([
                'current_balance_minor' => $balance,
                'updated_at' => $now,
            ]);

            $number = sprintf('TRS-%s-%05d', $now->format('Y'), $transactionId);

            $this->audit->log(
                'treasury.transaction_recorded',
                null,
                ['current_balance_minor' => (int) $account->current_balance_minor],
                [
                    'treasury_transaction_id' => $transactionId,
                    'treasury_account_id' => (int) $account->id,
                    'direction' => $direction,
                    'amount_minor' => $amountMinor,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'current_balance_minor' => $balance,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'treasury_account_id' => (int) $account->id,
                    'treasury_transaction_id' => $transactionId,
                ],
                sprintf('Mouvement de trésorerie %s de %d (%s).', $direction, $amountMinor, $number),
            );

            return [
                'id' => $transactionId,
                'number' => $number,
                'status' => 'recorded',
            ];
        });
    }

    private function findAccountForUpdate(int $tenantId, int $establishmentId, int $accountId): object
    {
        $account = DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where('id', $accountId)
            ->where(function (Builder $query) use ($establishmentId): void {
                $query->whereNull('establishment_id')
                    ->orWhere('establishment_id', $establishmentId);
            })
            ->lockForUpdate()
            ->first();

        if ($account === null) {
            throw new RuntimeException('Compte de trésorerie introuvable dans cet établissement.');
        }

        return $account;
    }

    private function assertDate(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('La date du mouvement est invalide.');
        }
    }
}
