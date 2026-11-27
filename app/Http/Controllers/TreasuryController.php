<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\TreasuryService;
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

final class TreasuryController extends Controller
{
    public function __construct(private readonly TreasuryService $treasury) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $accounts = DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('establishment_id')
                    ->orWhere('establishment_id', $establishmentId);
            })
            ->orderBy('code')
            ->get(['id', 'name', 'code', 'currency_code', 'opening_balance_minor', 'current_balance_minor', 'is_active', 'establishment_id'])
            ->map(fn ($account) => [
                'id' => (int) $account->id,
                'name' => (string) $account->name,
                'code' => (string) $account->code,
                'currencyCode' => (string) $account->currency_code,
                'openingBalanceMinor' => (int) $account->opening_balance_minor,
                'currentBalanceMinor' => (int) $account->current_balance_minor,
                'isActive' => (bool) $account->is_active,
                'isGlobal' => $account->establishment_id === null,
            ])
            ->all();

        $rows = DB::table('treasury_transactions')
            ->join('treasury_accounts', function ($join): void {
                $join->on('treasury_accounts.id', '=', 'treasury_transactions.treasury_account_id')
                    ->on('treasury_accounts.tenant_id', '=', 'treasury_transactions.tenant_id');
            })
            ->where('treasury_transactions.tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('treasury_accounts.establishment_id')
                    ->orWhere('treasury_accounts.establishment_id', $establishmentId);
            })
            ->orderByDesc('treasury_transactions.transaction_date')
            ->orderByDesc('treasury_transactions.id')
            ->limit(120)
            ->get([
                'treasury_transactions.id',
                'treasury_transactions.direction',
                'treasury_transactions.amount_minor',
                'treasury_transactions.currency_code',
                'treasury_transactions.source_type',
                'treasury_transactions.source_id',
                'treasury_transactions.description',
                'treasury_transactions.transaction_date',
                'treasury_transactions.created_at',
                'treasury_accounts.code as account_code',
                'treasury_accounts.name as account_name',
            ]);

        $totals = DB::table('treasury_transactions')
            ->join('treasury_accounts', function ($join): void {
                $join->on('treasury_accounts.id', '=', 'treasury_transactions.treasury_account_id')
                    ->on('treasury_accounts.tenant_id', '=', 'treasury_transactions.tenant_id');
            })
            ->where('treasury_transactions.tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('treasury_accounts.establishment_id')
                    ->orWhere('treasury_accounts.establishment_id', $establishmentId);
            })
            ->selectRaw("SUM(CASE WHEN treasury_transactions.direction = 'in' THEN treasury_transactions.amount_minor ELSE 0 END) as in_minor")
            ->selectRaw("SUM(CASE WHEN treasury_transactions.direction = 'out' THEN treasury_transactions.amount_minor ELSE 0 END) as out_minor")
            ->first();

        $balanceMinor = (int) DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('establishment_id')
                    ->orWhere('establishment_id', $establishmentId);
            })
            ->sum('current_balance_minor');

        return Inertia::render('Treasury/Index', [
            'accounts' => $accounts,
            'transactions' => $rows->map(fn ($transaction) => [
                'id' => (int) $transaction->id,
                'number' => sprintf('TRS-%s-%05d', substr((string) $transaction->created_at, 0, 4), (int) $transaction->id),
                'direction' => (string) $transaction->direction,
                'amountMinor' => (int) $transaction->amount_minor,
                'currencyCode' => (string) $transaction->currency_code,
                'sourceType' => $transaction->source_type,
                'sourceId' => $transaction->source_id === null ? null : (int) $transaction->source_id,
                'description' => (string) $transaction->description,
                'transactionDate' => (string) $transaction->transaction_date,
                'accountCode' => (string) $transaction->account_code,
                'accountName' => (string) $transaction->account_name,
            ])->all(),
            'totals' => [
                'inMinor' => (int) ($totals->in_minor ?? 0),
                'outMinor' => (int) ($totals->out_minor ?? 0),
                'netMinor' => (int) ($totals->in_minor ?? 0) - (int) ($totals->out_minor ?? 0),
                'balanceMinor' => $balanceMinor,
            ],
            'currencyCode' => (string) $establishment->currency,
            'can' => [
                'view' => $request->user()->hasPermission('treasury.view', $establishment),
                'manage' => $request->user()->hasPermission('expenses.manage', $establishment),
                'viewReports' => $request->user()->hasPermission('reports.view', $establishment),
            ],
        ]);
    }

    public function storeAccount(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40'],
            'currency_code' => ['required', 'string', 'size:3'],
            'opening_balance_minor' => ['nullable', 'integer', 'min:0'],
            'is_global' => ['nullable', 'boolean'],
        ]);

        try {
            $account = $this->treasury->createAccount(
                $tenantId,
                $request->boolean('is_global') ? null : (int) $establishment->getKey(),
                (string) $data['name'],
                (string) $data['code'],
                (string) $data['currency_code'],
                (int) ($data['opening_balance_minor'] ?? 0),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'code');
        }

        return back()->with('success', sprintf('Compte %s créé.', $account['code']));
    }

    public function storeTransaction(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $data = $request->validate([
            'treasury_account_id' => [
                'required',
                'integer',
                Rule::exists('treasury_accounts', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where(function ($query) use ($establishmentId): void {
                        $query->whereNull('establishment_id')
                            ->orWhere('establishment_id', $establishmentId);
                    })),
            ],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:160'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $account = DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $data['treasury_account_id'])
            ->first(['currency_code']);

        if ($account === null) {
            throw ValidationException::withMessages(['treasury_account_id' => 'Compte de trésorerie introuvable.']);
        }

        try {
            $transaction = $this->treasury->recordTransaction(
                $tenantId,
                $establishmentId,
                (int) $data['treasury_account_id'],
                (string) $data['direction'],
                (int) $data['amount_minor'],
                (string) $account->currency_code,
                (string) $data['description'],
                (string) $data['transaction_date'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'amount_minor');
        }

        return back()->with('success', sprintf('Mouvement %s enregistré.', $transaction['number']));
    }

    private function throwServiceError(Throwable $exception, string $field): never
    {
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        throw $exception;
    }
}
