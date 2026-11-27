<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Service\ExpenseService;
use App\Support\Service\ReportService;
use App\Support\Service\TreasuryService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\BuildsServiceScenario;
use Tests\TestCase;

class ExpenseTreasuryFlowTest extends TestCase
{
    use BuildsServiceScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_expense_payment_posts_one_treasury_outflow_and_is_idempotent(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $treasury = app(TreasuryService::class);
        $expenses = app(ExpenseService::class);

        $account = $treasury->createAccount($tenantId, $establishmentId, 'Caisse centrale', 'CAISSE', 'XOF', 10000);
        $category = $expenses->createCategory($tenantId, 'Fournitures', 'fournitures', 'Achats de bureau');
        $expense = $expenses->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'expense_category_id' => $category['id'],
            'description' => 'Papier et stylos',
            'amount_minor' => 2500,
            'currency_code' => 'XOF',
            'expense_date' => now()->toDateString(),
        ]);

        $this->assertSame('pending', $expense['status']);
        $this->assertStringStartsWith('DEP-', $expense['reference']);

        $firstPayment = $expenses->pay($tenantId, $establishmentId, $expense['id'], $account['id'], $userId);
        $this->assertFalse($firstPayment['idempotent']);

        $secondPayment = $expenses->pay($tenantId, $establishmentId, $expense['id'], $account['id'], $userId);
        $this->assertTrue($secondPayment['idempotent']);
        $this->assertSame($firstPayment['treasury_transaction_id'], $secondPayment['treasury_transaction_id']);

        $this->assertSame('paid', DB::table('expenses')->where('id', $expense['id'])->value('status'));
        $this->assertSame(7500, (int) DB::table('treasury_accounts')->where('id', $account['id'])->value('current_balance_minor'));
        $this->assertSame(1, DB::table('treasury_transactions')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'expense')
            ->where('source_id', $expense['id'])
            ->count());

        $actions = DB::table('audit_logs')->where('tenant_id', $tenantId)->pluck('action')->all();
        foreach ([
            'treasury.account_created',
            'expense.category_created',
            'expense.created',
            'treasury.transaction_recorded',
            'expense.paid',
        ] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    public function test_treasury_never_allows_a_negative_balance(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $treasury = app(TreasuryService::class);
        $account = $treasury->createAccount($tenantId, $establishmentId, 'Caisse du bar', 'BAR', 'XOF', 1000);

        try {
            $treasury->recordTransaction(
                $tenantId,
                $establishmentId,
                $account['id'],
                'out',
                1500,
                'XOF',
                'Sortie excessive',
                now()->toDateString(),
                $userId,
            );
            $this->fail('Une sortie rendant le solde négatif devait être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('négatif', $exception->getMessage());
        }

        $this->assertSame(1000, (int) DB::table('treasury_accounts')->where('id', $account['id'])->value('current_balance_minor'));
        $this->assertSame(0, DB::table('treasury_transactions')->where('tenant_id', $tenantId)->count());

        $treasury->recordTransaction($tenantId, $establishmentId, $account['id'], 'in', 500, 'XOF', 'Apport', now()->toDateString(), $userId);
        $treasury->recordTransaction($tenantId, $establishmentId, $account['id'], 'out', 1500, 'XOF', 'Règlement total', now()->toDateString(), $userId);

        $this->assertSame(0, (int) DB::table('treasury_accounts')->where('id', $account['id'])->value('current_balance_minor'));
        $this->assertSame(2, DB::table('treasury_transactions')->where('tenant_id', $tenantId)->count());
    }

    public function test_pending_expense_can_be_cancelled_but_paid_expense_is_immutable(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $treasury = app(TreasuryService::class);
        $expenses = app(ExpenseService::class);

        $account = $treasury->createAccount($tenantId, $establishmentId, 'Banque', 'BANK', 'XOF', 10000);
        $category = $expenses->createCategory($tenantId, 'Loyer', 'loyer', null);
        $payload = [
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'expense_category_id' => $category['id'],
            'description' => 'Loyer du mois',
            'amount_minor' => 4000,
            'currency_code' => 'XOF',
            'expense_date' => now()->toDateString(),
        ];

        $cancelled = $expenses->create($payload);
        $expenses->cancel($tenantId, $establishmentId, $cancelled['id'], 'Dépense erronée');

        try {
            $expenses->pay($tenantId, $establishmentId, $cancelled['id'], $account['id'], $userId);
            $this->fail('Une dépense annulée ne devait pas être réglée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('en attente', $exception->getMessage());
        }

        $paid = $expenses->create($payload);
        $expenses->pay($tenantId, $establishmentId, $paid['id'], $account['id'], $userId);

        try {
            $expenses->cancel($tenantId, $establishmentId, $paid['id'], 'Trop tard');
            $this->fail('Une dépense réglée ne devait pas être annulée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('en attente', $exception->getMessage());
        }

        $this->assertSame('cancelled', DB::table('expenses')->where('id', $cancelled['id'])->value('status'));
        $this->assertSame('paid', DB::table('expenses')->where('id', $paid['id'])->value('status'));
        $this->assertSame(1, DB::table('treasury_transactions')->where('tenant_id', $tenantId)->count());
    }

    public function test_http_flow_creates_finance_data_and_exposes_both_screens(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $manager = $scenario['manager'];

        $this->actingAs($manager)->post('/expenses/categories', [
            'name' => 'Électricité',
            'slug' => 'electricite',
            'description' => 'Factures et dépannages',
        ])->assertSessionHasNoErrors();

        $this->actingAs($manager)->post('/treasury/accounts', [
            'name' => 'Caisse principale',
            'code' => 'PRINCIPAL',
            'currency_code' => 'XOF',
            'opening_balance_minor' => 20000,
        ])->assertSessionHasNoErrors();

        $categoryId = (int) DB::table('expense_categories')->where('tenant_id', $tenantId)->where('slug', 'electricite')->value('id');
        $accountId = (int) DB::table('treasury_accounts')->where('tenant_id', $tenantId)->where('code', 'PRINCIPAL')->value('id');

        $this->actingAs($manager)->post('/expenses', [
            'expense_category_id' => $categoryId,
            'description' => 'Facture électricité',
            'amount_minor' => 3000,
            'expense_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $expenseId = (int) DB::table('expenses')->where('tenant_id', $tenantId)->orderByDesc('id')->value('id');

        $this->actingAs($manager)->post('/expenses/'.$expenseId.'/pay', [
            'treasury_account_id' => $accountId,
        ])->assertSessionHasNoErrors();

        $this->assertSame('paid', DB::table('expenses')->where('id', $expenseId)->value('status'));
        $this->assertSame(17000, (int) DB::table('treasury_accounts')->where('id', $accountId)->value('current_balance_minor'));

        $this->actingAs($manager)->get('/expenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Expenses/Index')
                ->has('expenses', 1)
                ->where('totals.paidMinor', 3000)
                ->where('can.manage', true));

        $this->actingAs($manager)->get('/treasury')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Treasury/Index')
                ->has('accounts', 1)
                ->has('transactions', 1)
                ->where('totals.balanceMinor', 17000));
    }

    public function test_http_rejects_foreign_resources_and_unauthorized_roles(): void
    {
        $scenario = $this->buildServiceScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $now = now();

        $foreignEstablishmentExpenseId = (int) DB::table('expenses')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $scenario['cocody']->id,
            'expense_category_id' => $this->insertCategory($tenantId, 'loyer-cocody'),
            'description' => 'Dépense Cocody',
            'amount_minor' => 1000,
            'currency_code' => 'XOF',
            'status' => 'pending',
            'reference' => 'DEP-FOREIGN-EST',
            'expense_date' => $now->toDateString(),
            'created_by' => (int) $scenario['owner']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignTenantCategoryId = $this->insertCategory((int) $scenario['otherTenant']->id, 'loyer-awa');
        $foreignTenantExpenseId = (int) DB::table('expenses')->insertGetId([
            'tenant_id' => (int) $scenario['otherTenant']->id,
            'establishment_id' => (int) $scenario['otherEstablishment']->id,
            'expense_category_id' => $foreignTenantCategoryId,
            'description' => 'Dépense Awa',
            'amount_minor' => 1000,
            'currency_code' => 'XOF',
            'status' => 'pending',
            'reference' => 'DEP-FOREIGN-TENANT',
            'expense_date' => $now->toDateString(),
            'created_by' => (int) $scenario['manager']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $foreignAccountId = (int) DB::table('treasury_accounts')->insertGetId([
            'tenant_id' => (int) $scenario['otherTenant']->id,
            'establishment_id' => (int) $scenario['otherEstablishment']->id,
            'name' => 'Caisse Awa',
            'code' => 'AWA-CAISSE',
            'currency_code' => 'XOF',
            'opening_balance_minor' => 1000,
            'current_balance_minor' => 1000,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manager = $scenario['manager'];
        $this->actingAs($manager)->post('/expenses/'.$foreignEstablishmentExpenseId.'/pay', [
            'treasury_account_id' => 1,
        ])->assertNotFound();
        $this->actingAs($manager)->post('/expenses/'.$foreignTenantExpenseId.'/pay', [
            'treasury_account_id' => 1,
        ])->assertNotFound();
        $this->actingAs($manager)->post('/treasury/transactions', [
            'treasury_account_id' => $foreignAccountId,
            'direction' => 'in',
            'amount_minor' => 500,
            'description' => 'Intrusion',
            'transaction_date' => $now->toDateString(),
        ])->assertSessionHasErrors(['treasury_account_id']);

        $this->assertSame(0, DB::table('treasury_transactions')->where('tenant_id', $tenantId)->count());

        $cashier = $scenario['cashier'];
        $this->actingAs($cashier)->get('/expenses')->assertForbidden();
        $this->actingAs($cashier)->get('/treasury')->assertForbidden();
        $this->actingAs($cashier)->post('/expenses/categories', [
            'name' => 'Intrusion',
            'slug' => 'intrusion',
        ])->assertForbidden();
    }

    public function test_reports_reconstruct_expense_and_treasury_totals(): void
    {
        $scenario = $this->buildServiceScenario();
        $this->activateContext($scenario);
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $userId = (int) $scenario['manager']->id;

        $treasury = app(TreasuryService::class);
        $expenses = app(ExpenseService::class);
        $reports = app(ReportService::class);

        $account = $treasury->createAccount($tenantId, $establishmentId, 'Caisse rapport', 'RAPPORT', 'XOF', 9000);
        $category = $expenses->createCategory($tenantId, 'Transport', 'transport', null);
        $expense = $expenses->create([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'created_by' => $userId,
            'expense_category_id' => $category['id'],
            'description' => 'Carburant',
            'amount_minor' => 1500,
            'currency_code' => 'XOF',
            'expense_date' => now()->toDateString(),
        ]);
        $expenses->pay($tenantId, $establishmentId, $expense['id'], $account['id'], $userId);

        $from = now()->toDateString();
        $to = $from;

        $expenseReport = $reports->generate($tenantId, $establishmentId, 'expenses', $from, $to, 'XOF', $userId);
        $treasuryReport = $reports->generate($tenantId, $establishmentId, 'treasury', $from, $to, 'XOF', $userId);

        $storedExpense = DB::table('documents')->where('id', $expenseReport['id'])->value('metadata');
        $storedTreasury = DB::table('documents')->where('id', $treasuryReport['id'])->value('metadata');
        $expenseMetadata = json_decode((string) $storedExpense, true);
        $treasuryMetadata = json_decode((string) $storedTreasury, true);

        $this->assertSame('expenses', $expenseReport['report_type']);
        $this->assertSame(1500, (int) $expenseMetadata['totals']['paid_minor']);
        $this->assertSame(1500, (int) $expenseMetadata['totals']['total_minor']);

        $this->assertSame('treasury', $treasuryReport['report_type']);
        $this->assertSame(1500, (int) $treasuryMetadata['totals']['out_minor']);
        $this->assertSame(7500, (int) $treasuryMetadata['totals']['balance_minor']);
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

    private function insertCategory(int $tenantId, string $slug): int
    {
        $now = now();

        return (int) DB::table('expense_categories')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Catégorie '.$slug,
            'slug' => $slug,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
