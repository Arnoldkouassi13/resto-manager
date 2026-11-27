<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Dépenses et catégories de dépenses.
 *
 * Une dépense est créée en attente puis réglée par une sortie de trésorerie
 * atomique. Le règlement est idempotent : une dépense déjà payée ne produit
 * jamais une seconde écriture.
 */
final class ExpenseService
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly TreasuryService $treasury,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{id: int, name: string, slug: string}
     */
    public function createCategory(
        int $tenantId,
        string $name,
        string $slug,
        ?string $description,
    ): array {
        $name = trim($name);
        $normalizedSlug = Str::slug($slug);

        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Le nom de la catégorie doit contenir entre 1 et 120 caractères.');
        }

        if ($normalizedSlug === '' || mb_strlen($normalizedSlug) > 120) {
            throw new InvalidArgumentException('Le libellé de la catégorie est invalide.');
        }

        return DB::transaction(function () use ($tenantId, $name, $normalizedSlug, $description): array {
            $exists = DB::table('expense_categories')
                ->where('tenant_id', $tenantId)
                ->where('slug', $normalizedSlug)
                ->exists();

            if ($exists) {
                throw new RuntimeException('Une catégorie utilise déjà ce libellé.');
            }

            $now = now();
            $id = (int) DB::table('expense_categories')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => mb_substr($name, 0, 120),
                'slug' => mb_substr($normalizedSlug, 0, 120),
                'description' => $description === null || trim($description) === '' ? null : mb_substr(trim($description), 0, 500),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'expense.category_created',
                null,
                [],
                [
                    'expense_category_id' => $id,
                    'name' => $name,
                    'slug' => $normalizedSlug,
                ],
                [
                    'tenant_id' => $tenantId,
                    'expense_category_id' => $id,
                ],
                sprintf('Catégorie de dépense %s créée.', $name),
            );

            return [
                'id' => $id,
                'name' => $name,
                'slug' => $normalizedSlug,
            ];
        });
    }

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     created_by: int,
     *     expense_category_id: int,
     *     supplier_id?: int|null,
     *     description: string,
     *     amount_minor: int,
     *     currency_code: string,
     *     expense_date: string
     * }  $payload
     * @return array{id: int, reference: string, status: string}
     */
    public function create(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $createdBy = (int) $payload['created_by'];
        $categoryId = (int) $payload['expense_category_id'];
        $supplierId = ($payload['supplier_id'] ?? null) === null ? null : (int) $payload['supplier_id'];
        $description = trim((string) $payload['description']);
        $amountMinor = (int) $payload['amount_minor'];
        $currencyCode = strtoupper((string) $payload['currency_code']);
        $expenseDate = (string) $payload['expense_date'];

        if ($description === '' || mb_strlen($description) > 160) {
            throw new InvalidArgumentException('La description de la dépense doit contenir entre 1 et 160 caractères.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Le montant de la dépense doit être strictement positif.');
        }

        if (strlen($currencyCode) !== 3) {
            throw new InvalidArgumentException('Le code devise de la dépense est invalide.');
        }

        $this->assertDate($expenseDate);
        $this->assertCategory($tenantId, $categoryId);

        if ($supplierId !== null) {
            $this->assertSupplier($tenantId, $supplierId);
        }

        return DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $createdBy,
            $categoryId,
            $supplierId,
            $description,
            $amountMinor,
            $currencyCode,
            $expenseDate,
        ): array {
            $reference = $this->documents->nextNumber($tenantId, $establishmentId, 'expense', 'DEP');
            $now = now();

            $id = (int) DB::table('expenses')->insertGetId([
                'tenant_id' => $tenantId,
                'expense_category_id' => $categoryId,
                'establishment_id' => $establishmentId,
                'supplier_id' => $supplierId,
                'reference' => $reference,
                'description' => mb_substr($description, 0, 160),
                'amount_minor' => $amountMinor,
                'currency_code' => $currencyCode,
                'status' => 'pending',
                'expense_date' => $expenseDate,
                'created_by' => $createdBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'expense.created',
                null,
                [],
                [
                    'expense_id' => $id,
                    'reference' => $reference,
                    'amount_minor' => $amountMinor,
                    'status' => 'pending',
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'expense_id' => $id,
                ],
                sprintf('Dépense %s créée pour %d.', $reference, $amountMinor),
            );

            return [
                'id' => $id,
                'reference' => $reference,
                'status' => 'pending',
            ];
        });
    }

    /**
     * @return array{expense_id: int, status: string, treasury_transaction_id: int, idempotent: bool}
     */
    public function pay(
        int $tenantId,
        int $establishmentId,
        int $expenseId,
        int $accountId,
        int $userId,
    ): array {
        return DB::transaction(function () use ($tenantId, $establishmentId, $expenseId, $accountId, $userId): array {
            $expense = $this->expenseForUpdate($tenantId, $establishmentId, $expenseId);

            if ((string) $expense->status === 'paid') {
                $existing = DB::table('treasury_transactions')
                    ->where('tenant_id', $tenantId)
                    ->where('source_type', 'expense')
                    ->where('source_id', $expenseId)
                    ->orderByDesc('id')
                    ->first();

                return [
                    'expense_id' => $expenseId,
                    'status' => 'paid',
                    'treasury_transaction_id' => (int) ($existing?->id ?? 0),
                    'idempotent' => true,
                ];
            }

            if ((string) $expense->status !== 'pending') {
                throw new RuntimeException('Seules les dépenses en attente peuvent être réglées.');
            }

            $amountMinor = (int) $expense->amount_minor;
            $currencyCode = (string) $expense->currency_code;
            $reference = (string) $expense->reference;
            $description = mb_substr(sprintf('Règlement %s · %s', $reference, (string) $expense->description), 0, 160);

            $transaction = $this->treasury->payExpense(
                $tenantId,
                $establishmentId,
                $expenseId,
                $accountId,
                $currencyCode,
                $amountMinor,
                $description,
                (string) $expense->expense_date,
                $userId,
            );

            $now = now();
            DB::table('expenses')->where('id', $expenseId)->update([
                'status' => 'paid',
                'updated_at' => $now,
            ]);

            $this->audit->log(
                'expense.paid',
                null,
                ['status' => 'pending'],
                [
                    'status' => 'paid',
                    'treasury_transaction_id' => $transaction['id'],
                    'treasury_account_id' => $accountId,
                    'amount_minor' => $amountMinor,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'expense_id' => $expenseId,
                    'treasury_transaction_id' => $transaction['id'],
                ],
                sprintf('Dépense %s réglée depuis le compte %d.', $reference, $accountId),
            );

            return [
                'expense_id' => $expenseId,
                'status' => 'paid',
                'treasury_transaction_id' => $transaction['id'],
                'idempotent' => false,
            ];
        });
    }

    /**
     * @return array{expense_id: int, status: string}
     */
    public function cancel(
        int $tenantId,
        int $establishmentId,
        int $expenseId,
        string $reason,
    ): array {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new InvalidArgumentException('Le motif d’annulation doit contenir entre 1 et 255 caractères.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $expenseId, $reason): array {
            $expense = $this->expenseForUpdate($tenantId, $establishmentId, $expenseId);

            if ((string) $expense->status !== 'pending') {
                throw new RuntimeException('Seules les dépenses en attente peuvent être annulées.');
            }

            DB::table('expenses')->where('id', $expenseId)->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'expense.cancelled',
                null,
                ['status' => 'pending'],
                [
                    'status' => 'cancelled',
                    'reason' => mb_substr($reason, 0, 255),
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'expense_id' => $expenseId,
                ],
                sprintf('Dépense %s annulée : %s', (string) $expense->reference, $reason),
            );

            return [
                'expense_id' => $expenseId,
                'status' => 'cancelled',
            ];
        });
    }

    private function expenseForUpdate(int $tenantId, int $establishmentId, int $expenseId): object
    {
        $expense = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $expenseId)
            ->lockForUpdate()
            ->first();

        if ($expense === null) {
            throw new RuntimeException('Dépense introuvable dans cet établissement.');
        }

        return $expense;
    }

    private function assertCategory(int $tenantId, int $categoryId): void
    {
        $exists = DB::table('expense_categories')
            ->where('tenant_id', $tenantId)
            ->where('id', $categoryId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Catégorie de dépense introuvable.');
        }
    }

    private function assertSupplier(int $tenantId, int $supplierId): void
    {
        $exists = DB::table('suppliers')
            ->where('tenant_id', $tenantId)
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Fournisseur introuvable.');
        }
    }

    private function assertDate(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('La date de la dépense est invalide.');
        }
    }
}
