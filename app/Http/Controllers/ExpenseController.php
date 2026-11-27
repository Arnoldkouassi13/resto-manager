<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Service\ExpenseService;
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

final class ExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $expenses) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $rows = DB::table('expenses')
            ->leftJoin('expense_categories', function ($join): void {
                $join->on('expense_categories.id', '=', 'expenses.expense_category_id')
                    ->on('expense_categories.tenant_id', '=', 'expenses.tenant_id');
            })
            ->leftJoin('suppliers', function ($join): void {
                $join->on('suppliers.id', '=', 'expenses.supplier_id')
                    ->on('suppliers.tenant_id', '=', 'expenses.tenant_id');
            })
            ->where('expenses.tenant_id', $tenantId)
            ->where('expenses.establishment_id', $establishmentId)
            ->orderByDesc('expenses.id')
            ->limit(120)
            ->get([
                'expenses.id',
                'expenses.reference',
                'expenses.description',
                'expenses.amount_minor',
                'expenses.currency_code',
                'expenses.status',
                'expenses.expense_date',
                'expenses.created_at',
                'expense_categories.name as category_name',
                'suppliers.name as supplier_name',
            ]);

        $totals = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN amount_minor ELSE 0 END) as pending_minor")
            ->selectRaw("SUM(CASE WHEN status = 'paid' THEN amount_minor ELSE 0 END) as paid_minor")
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN amount_minor ELSE 0 END) as engaged_minor")
            ->first();

        $categories = DB::table('expense_categories')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'slug'])
            ->map(fn ($category) => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'slug' => (string) $category->slug,
            ])
            ->all();

        $suppliers = DB::table('suppliers')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($supplier) => [
                'id' => (int) $supplier->id,
                'name' => (string) $supplier->name,
            ])
            ->all();

        $accounts = DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('establishment_id')
                    ->orWhere('establishment_id', $establishmentId);
            })
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'name', 'code', 'currency_code', 'current_balance_minor'])
            ->map(fn ($account) => [
                'id' => (int) $account->id,
                'name' => (string) $account->name,
                'code' => (string) $account->code,
                'currencyCode' => (string) $account->currency_code,
                'currentBalanceMinor' => (int) $account->current_balance_minor,
            ])
            ->all();

        return Inertia::render('Expenses/Index', [
            'expenses' => $rows->map(fn ($expense) => [
                'id' => (int) $expense->id,
                'reference' => (string) $expense->reference,
                'description' => (string) $expense->description,
                'amountMinor' => (int) $expense->amount_minor,
                'currencyCode' => (string) $expense->currency_code,
                'status' => (string) $expense->status,
                'expenseDate' => (string) $expense->expense_date,
                'createdAt' => $expense->created_at,
                'categoryName' => $expense->category_name,
                'supplierName' => $expense->supplier_name,
            ])->all(),
            'categories' => $categories,
            'suppliers' => $suppliers,
            'accounts' => $accounts,
            'totals' => [
                'pendingMinor' => (int) ($totals->pending_minor ?? 0),
                'paidMinor' => (int) ($totals->paid_minor ?? 0),
                'engagedMinor' => (int) ($totals->engaged_minor ?? 0),
            ],
            'currencyCode' => (string) $establishment->currency,
            'can' => [
                'manage' => $request->user()->hasPermission('expenses.manage', $establishment),
                'viewTreasury' => $request->user()->hasPermission('treasury.view', $establishment),
                'viewReports' => $request->user()->hasPermission('reports.view', $establishment),
            ],
        ]);
    }

    public function storeCategory(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $category = $this->expenses->createCategory(
                $tenantId,
                (string) $data['name'],
                (string) $data['slug'],
                $data['description'] ?? null,
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'slug');
        }

        return back()->with('success', sprintf('Catégorie %s créée.', $category['name']));
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $establishmentId = (int) $establishment->getKey();

        $data = $request->validate([
            'expense_category_id' => [
                'required',
                'integer',
                Rule::exists('expense_categories', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)),
            ],
            'supplier_id' => [
                'nullable',
                'integer',
                Rule::exists('suppliers', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)),
            ],
            'description' => ['required', 'string', 'max:160'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            $expense = $this->expenses->create([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'created_by' => (int) $request->user()->getKey(),
                'expense_category_id' => (int) $data['expense_category_id'],
                'supplier_id' => ($data['supplier_id'] ?? null) === null ? null : (int) $data['supplier_id'],
                'description' => (string) $data['description'],
                'amount_minor' => (int) $data['amount_minor'],
                'currency_code' => $data['currency_code'] ?? (string) $establishment->currency,
                'expense_date' => (string) $data['expense_date'],
            ]);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'description');
        }

        return back()->with('success', sprintf('Dépense %s enregistrée.', $expense['reference']));
    }

    public function pay(Request $request, TenantContext $context, int $expense): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findExpenseOrFail($tenantId, $establishmentId, $expense);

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
        ]);

        try {
            $result = $this->expenses->pay(
                $tenantId,
                $establishmentId,
                $expense,
                (int) $data['treasury_account_id'],
                (int) $request->user()->getKey(),
            );
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'treasury_account_id');
        }

        return back()->with(
            'success',
            $result['idempotent'] ? 'Dépense déjà réglée : aucune écriture supplémentaire.' : 'Dépense réglée par la trésorerie.',
        );
    }

    public function cancel(Request $request, TenantContext $context, int $expense): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $this->findExpenseOrFail($tenantId, $establishmentId, $expense);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->expenses->cancel($tenantId, $establishmentId, $expense, (string) $data['reason']);
        } catch (Throwable $exception) {
            $this->throwServiceError($exception, 'reason');
        }

        return back()->with('success', 'Dépense annulée.');
    }

    private function findExpenseOrFail(int $tenantId, int $establishmentId, int $expenseId): void
    {
        $exists = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $expenseId)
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
