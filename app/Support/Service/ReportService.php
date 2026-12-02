<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Rapports traçables : chaque total est reconstruit depuis des pièces
 * horodatées (ventes validées, remboursements, mouvements signés, sessions
 * clôturées et réceptions) puis matérialisé dans un document immuable.
 */
final class ReportService
{
    public const TYPES = ['sales', 'margins', 'stocks', 'cash', 'purchases', 'expenses', 'treasury'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{id: int, number: string, report_type: string, from: string, to: string, lines: array<int, array<string, mixed>>, totals: array<string, mixed>, sources: array<int, string>}
     */
    public function generate(
        int $tenantId,
        int $establishmentId,
        string $type,
        string $from,
        string $to,
        string $currencyCode,
        int $userId,
    ): array {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Type de rapport inconnu.');
        }

        $this->assertDateRange($from, $to);
        $range = [$from.' 00:00:00', $to.' 23:59:59'];

        return DB::transaction(function () use ($tenantId, $establishmentId, $type, $from, $to, $currencyCode, $userId, $range): array {
            [$lines, $totals, $sources] = match ($type) {
                'sales' => $this->sales($tenantId, $establishmentId, $range),
                'margins' => $this->margins($tenantId, $establishmentId, $range),
                'stocks' => $this->stocks($tenantId, $establishmentId, $range),
                'cash' => $this->cash($tenantId, $establishmentId, $range),
                'purchases' => $this->purchases($tenantId, $establishmentId, $range),
                'expenses' => $this->expenses($tenantId, $establishmentId, [$from, $to]),
                'treasury' => $this->treasury($tenantId, $establishmentId, [$from, $to]),
            };

            $metadata = [
                'report_type' => $type,
                'from' => $from,
                'to' => $to,
                'currency_code' => $currencyCode,
                'lines' => $lines,
                'totals' => $totals,
                'sources' => $sources,
                'total_minor' => (int) ($totals['total_minor'] ?? 0),
            ];

            $document = $this->documents->create(
                $tenantId,
                $establishmentId,
                'report',
                'report',
                null,
                $metadata,
                $userId,
            );

            $this->audit->log(
                'report.generated',
                null,
                [],
                [
                    'document_id' => $document['id'],
                    'number' => $document['number'],
                    'report_type' => $type,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'from' => $from,
                    'to' => $to,
                    'total_minor' => $metadata['total_minor'],
                ],
                sprintf('Rapport %s généré sur %s–%s.', $type, $from, $to),
            );

            return [
                'id' => $document['id'],
                'number' => $document['number'],
                'report_type' => $type,
                'from' => $from,
                'to' => $to,
                'lines' => $lines,
                'totals' => $totals,
                'sources' => $sources,
            ];
        });
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function sales(int $tenantId, int $establishmentId, array $range): array
    {
        $sales = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->whereIn('status', ['validated', 'refunded'])
            ->whereBetween('validated_at', $range)
            ->orderBy('validated_at')
            ->get();

        $saleIds = $sales->pluck('id')->all();
        $payments = $saleIds === [] ? collect() : DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $saleIds)
            ->get();
        $refunds = $saleIds === [] ? collect() : DB::table('refunds')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $saleIds)
            ->whereNotNull('processed_at')
            ->whereBetween('processed_at', $range)
            ->orderBy('processed_at')
            ->get();

        $grossMinor = (int) $sales->sum(fn ($sale) => (int) $sale->total_minor);
        $declaredMinor = (int) $payments->sum(fn ($payment) => (int) $payment->amount_minor);
        $confirmedMinor = (int) $payments
            ->filter(fn ($payment) => in_array((string) $payment->status, ['confirmed', 'refunded'], true))
            ->sum(fn ($payment) => (int) $payment->amount_minor);
        $pendingMinor = (int) $payments
            ->filter(fn ($payment) => (string) $payment->status === 'pending')
            ->sum(fn ($payment) => (int) $payment->amount_minor);
        $refundedMinor = (int) $refunds->sum(fn ($refund) => (int) $refund->amount_minor);

        $lines = [];
        foreach ($sales as $sale) {
            $lines[] = ['label' => 'Vente '.$sale->number, 'total_minor' => (int) $sale->total_minor];
        }
        foreach ($refunds as $refund) {
            $lines[] = ['label' => 'Remboursement '.$refund->number, 'total_minor' => -1 * (int) $refund->amount_minor];
        }

        $sources = $sales->take(20)->map(fn ($sale) => 'sale:'.$sale->number)->all();
        $sources = array_merge($sources, $payments->take(20)->map(fn ($payment) => 'payment:'.$payment->id)->all());
        $sources = array_merge($sources, $refunds->take(20)->map(fn ($refund) => 'refund:'.$refund->number)->all());

        return [
            $lines,
            [
                'gross_minor' => $grossMinor,
                'declared_minor' => $declaredMinor,
                'confirmed_minor' => $confirmedMinor,
                'pending_minor' => $pendingMinor,
                'refunded_minor' => $refundedMinor,
                'net_minor' => $grossMinor - $refundedMinor,
                'total_minor' => $grossMinor - $refundedMinor,
                'sales' => $sales->count(),
                'refunds' => $refunds->count(),
            ],
            $sources,
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function margins(int $tenantId, int $establishmentId, array $range): array
    {
        $items = DB::table('sale_items')
            ->join('sales', function ($join) use ($establishmentId): void {
                $join->on('sales.id', '=', 'sale_items.sale_id')
                    ->on('sales.tenant_id', '=', 'sale_items.tenant_id')
                    ->where('sales.establishment_id', $establishmentId)
                    ->whereIn('sales.status', ['validated', 'refunded']);
            })
            ->join('recipe_snapshots', function ($join): void {
                $join->on('recipe_snapshots.id', '=', 'sale_items.recipe_snapshot_id')
                    ->on('recipe_snapshots.tenant_id', '=', 'sale_items.tenant_id');
            })
            ->where('sale_items.tenant_id', $tenantId)
            ->whereBetween('sales.validated_at', $range)
            ->orderBy('sales.validated_at')
            ->get([
                'sales.number as sale_number',
                'sale_items.product_name',
                'sale_items.quantity',
                'sale_items.total_minor',
                'recipe_snapshots.cost_minor',
                'recipe_snapshots.yield_quantity',
                'recipe_snapshots.ingredients_hash',
            ]);

        $unpricedItems = (int) DB::table('sale_items')
            ->join('sales', function ($join) use ($establishmentId): void {
                $join->on('sales.id', '=', 'sale_items.sale_id')
                    ->on('sales.tenant_id', '=', 'sale_items.tenant_id')
                    ->where('sales.establishment_id', $establishmentId)
                    ->whereIn('sales.status', ['validated', 'refunded']);
            })
            ->where('sale_items.tenant_id', $tenantId)
            ->whereNull('sale_items.recipe_snapshot_id')
            ->whereBetween('sales.validated_at', $range)
            ->count();

        $revenueMinor = 0;
        $costMinor = 0;
        $lines = [];
        $sources = [];

        foreach ($items as $item) {
            $yield = (float) $item->yield_quantity;
            $itemCost = $yield > 0
                ? (int) round(((float) $item->cost_minor / $yield) * (float) $item->quantity)
                : 0;
            $revenue = (int) $item->total_minor;
            $revenueMinor += $revenue;
            $costMinor += $itemCost;

            $lines[] = [
                'label' => $item->sale_number.' · '.$item->product_name,
                'quantity' => (string) $item->quantity,
                'total_minor' => $revenue - $itemCost,
            ];
            $sources[] = 'snapshot:'.$item->ingredients_hash;
        }

        if ($unpricedItems > 0) {
            $lines[] = [
                'label' => 'Marge non calculable / pièce manquante',
                'quantity' => (string) $unpricedItems,
                'total_minor' => null,
            ];
        }

        return [
            $lines,
            [
                'revenue_minor' => $revenueMinor,
                'cost_minor' => $costMinor,
                'margin_minor' => $revenueMinor - $costMinor,
                'unpriced_items' => $unpricedItems,
                'total_minor' => $revenueMinor - $costMinor,
                'priced_items' => $items->count(),
            ],
            array_values(array_unique($sources)),
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function stocks(int $tenantId, int $establishmentId, array $range): array
    {
        $movements = DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->whereBetween('created_at', $range)
            ->orderBy('created_at')
            ->get(['id', 'type', 'quantity', 'reference', 'source_type', 'source_id']);

        $byType = $movements->groupBy('type');
        $lines = [];
        $sources = [];

        foreach ($byType as $type => $rows) {
            $quantity = (float) $rows->sum(fn ($row) => (float) $row->quantity);
            $lines[] = ['label' => 'Mouvement '.$type, 'quantity' => (string) $quantity];
        }

        foreach ($movements->take(20) as $movement) {
            $sources[] = sprintf('movement:%d (%s)', (int) $movement->id, (string) ($movement->reference ?? $movement->source_type ?? '—'));
        }

        $inQuantity = (float) $movements->sum(fn ($row) => max(0, (float) $row->quantity));
        $outQuantity = (float) $movements->sum(fn ($row) => max(0, -1 * (float) $row->quantity));
        $netQuantity = (float) $movements->sum(fn ($row) => (float) $row->quantity);

        return [
            $lines,
            [
                'in_quantity' => $inQuantity,
                'out_quantity' => $outQuantity,
                'net_quantity' => $netQuantity,
                'movements' => $movements->count(),
                'total_minor' => 0,
            ],
            $sources,
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function cash(int $tenantId, int $establishmentId, array $range): array
    {
        $movements = DB::table('cash_movements')
            ->join('cash_sessions', function ($join) use ($establishmentId): void {
                $join->on('cash_sessions.id', '=', 'cash_movements.cash_session_id')
                    ->on('cash_sessions.tenant_id', '=', 'cash_movements.tenant_id')
                    ->where('cash_sessions.establishment_id', $establishmentId);
            })
            ->where('cash_movements.tenant_id', $tenantId)
            ->whereBetween('cash_movements.created_at', $range)
            ->orderBy('cash_movements.created_at')
            ->get(['cash_movements.id', 'cash_movements.type', 'cash_movements.amount_minor', 'cash_movements.reason']);

        $inMinor = (int) $movements
            ->filter(fn ($movement) => (string) $movement->type === 'in')
            ->sum(fn ($movement) => (int) $movement->amount_minor);
        $outMinor = (int) $movements
            ->filter(fn ($movement) => (string) $movement->type === 'out')
            ->sum(fn ($movement) => (int) $movement->amount_minor);

        $sessions = DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('status', 'closed')
            ->whereNotNull('closed_at')
            ->whereBetween('closed_at', $range)
            ->orderBy('closed_at')
            ->get(['reference', 'difference_minor']);

        $lines = [
            ['label' => 'Entrées', 'total_minor' => $inMinor],
            ['label' => 'Sorties', 'total_minor' => -1 * $outMinor],
        ];

        foreach ($sessions as $session) {
            $lines[] = ['label' => 'Écart '.$session->reference, 'total_minor' => (int) $session->difference_minor];
        }

        $sources = $movements->take(20)->map(fn ($movement) => 'cash_movement:'.$movement->id)->all();
        $sources = array_merge($sources, $sessions->take(20)->map(fn ($session) => 'cash_session:'.$session->reference)->all());

        return [
            $lines,
            [
                'in_minor' => $inMinor,
                'out_minor' => $outMinor,
                'net_minor' => $inMinor - $outMinor,
                'difference_minor' => (int) $sessions->sum(fn ($session) => (int) $session->difference_minor),
                'closed_sessions' => $sessions->count(),
                'total_minor' => $inMinor - $outMinor,
            ],
            $sources,
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function purchases(int $tenantId, int $establishmentId, array $range): array
    {
        $receipts = DB::table('purchase_receipts')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->whereBetween('received_at', $range)
            ->orderBy('received_at')
            ->get(['id', 'reference']);

        $receiptIds = $receipts->pluck('id')->all();
        $items = $receiptIds === [] ? collect() : DB::table('purchase_receipt_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('purchase_receipt_id', $receiptIds)
            ->get(['purchase_receipt_id', 'product_id', 'quantity', 'unit_price_minor']);

        $itemsByReceipt = $items->groupBy('purchase_receipt_id');
        $totalMinor = 0;
        $lines = [];

        foreach ($receipts as $receipt) {
            $receiptTotal = (int) $itemsByReceipt
                ->get((int) $receipt->id, collect())
                ->sum(fn ($item) => (int) round((float) $item->quantity * (int) $item->unit_price_minor));
            $totalMinor += $receiptTotal;
            $lines[] = ['label' => 'Réception '.$receipt->reference, 'quantity' => (string) $itemsByReceipt->get((int) $receipt->id, collect())->count(), 'total_minor' => $receiptTotal];
        }

        return [
            $lines,
            [
                'purchases_minor' => $totalMinor,
                'receipts' => $receipts->count(),
                'total_minor' => $totalMinor,
            ],
            $receipts->take(20)->map(fn ($receipt) => 'reception:'.$receipt->reference)->all(),
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function expenses(int $tenantId, int $establishmentId, array $range): array
    {
        $expenses = DB::table('expenses')
            ->leftJoin('expense_categories', function ($join): void {
                $join->on('expense_categories.id', '=', 'expenses.expense_category_id')
                    ->on('expense_categories.tenant_id', '=', 'expenses.tenant_id');
            })
            ->where('expenses.tenant_id', $tenantId)
            ->where('expenses.establishment_id', $establishmentId)
            ->where('expenses.status', '!=', 'cancelled')
            ->whereBetween('expenses.expense_date', $range)
            ->orderBy('expenses.expense_date')
            ->get([
                'expenses.reference',
                'expenses.description',
                'expenses.amount_minor',
                'expenses.status',
                'expense_categories.name as category_name',
            ]);

        $paidMinor = (int) $expenses
            ->filter(fn ($expense) => (string) $expense->status === 'paid')
            ->sum(fn ($expense) => (int) $expense->amount_minor);
        $pendingMinor = (int) $expenses
            ->filter(fn ($expense) => (string) $expense->status === 'pending')
            ->sum(fn ($expense) => (int) $expense->amount_minor);

        $lines = $expenses->map(fn ($expense) => [
            'label' => $expense->reference.' · '.($expense->category_name ?? 'Dépense'),
            'quantity' => (string) ($expense->description ?? ''),
            'total_minor' => (int) $expense->amount_minor,
        ])->all();

        return [
            $lines,
            [
                'paid_minor' => $paidMinor,
                'pending_minor' => $pendingMinor,
                'expenses_minor' => $paidMinor + $pendingMinor,
                'expenses' => $expenses->count(),
                'total_minor' => $paidMinor + $pendingMinor,
            ],
            $expenses->take(20)->map(fn ($expense) => 'expense:'.$expense->reference)->all(),
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function treasury(int $tenantId, int $establishmentId, array $range): array
    {
        $transactions = DB::table('treasury_transactions')
            ->join('treasury_accounts', function ($join): void {
                $join->on('treasury_accounts.id', '=', 'treasury_transactions.treasury_account_id')
                    ->on('treasury_accounts.tenant_id', '=', 'treasury_transactions.tenant_id');
            })
            ->where('treasury_transactions.tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('treasury_accounts.establishment_id')
                    ->orWhere('treasury_accounts.establishment_id', $establishmentId);
            })
            ->whereBetween('treasury_transactions.transaction_date', $range)
            ->orderBy('treasury_transactions.transaction_date')
            ->get([
                'treasury_transactions.id',
                'treasury_transactions.direction',
                'treasury_transactions.amount_minor',
                'treasury_transactions.source_type',
                'treasury_transactions.description',
                'treasury_accounts.code as account_code',
            ]);

        $inMinor = (int) $transactions
            ->filter(fn ($transaction) => (string) $transaction->direction === 'in')
            ->sum(fn ($transaction) => (int) $transaction->amount_minor);
        $outMinor = (int) $transactions
            ->filter(fn ($transaction) => (string) $transaction->direction === 'out')
            ->sum(fn ($transaction) => (int) $transaction->amount_minor);

        $accounts = DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($establishmentId): void {
                $query->whereNull('establishment_id')
                    ->orWhere('establishment_id', $establishmentId);
            })
            ->get(['id', 'code', 'opening_balance_minor']);

        $openingMinor = (int) $accounts->sum(fn ($account) => (int) $account->opening_balance_minor);
        $allMovements = DB::table('treasury_transactions')
            ->where('tenant_id', $tenantId)
            ->whereIn('treasury_account_id', $accounts->pluck('id')->all())
            ->where('transaction_date', '<=', $range[1])
            ->get(['direction', 'amount_minor']);
        $movementBalance = (int) $allMovements->sum(
            fn ($movement) => (string) $movement->direction === 'in'
                ? (int) $movement->amount_minor
                : -1 * (int) $movement->amount_minor,
        );

        $lines = $transactions->map(fn ($transaction) => [
            'label' => $transaction->account_code.' · '.$transaction->description,
            'quantity' => (string) ($transaction->source_type ?? 'manual'),
            'total_minor' => (string) $transaction->direction === 'in'
                ? (int) $transaction->amount_minor
                : -1 * (int) $transaction->amount_minor,
        ])->all();

        return [
            $lines,
            [
                'in_minor' => $inMinor,
                'out_minor' => $outMinor,
                'net_minor' => $inMinor - $outMinor,
                'balance_minor' => $openingMinor + $movementBalance,
                'transactions' => $transactions->count(),
                'total_minor' => $inMinor - $outMinor,
            ],
            $transactions->take(20)->map(fn ($transaction) => 'treasury_transaction:'.$transaction->id)->all(),
        ];
    }

    private function assertDateRange(string $from, string $to): void
    {
        foreach ([$from, $to] as $date) {
            $parts = explode('-', $date);

            if (count($parts) !== 3 || ! checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
                throw new InvalidArgumentException('Dates de rapport invalides.');
            }
        }

        if ($from > $to) {
            throw new InvalidArgumentException('La date de début doit précéder la date de fin.');
        }
    }
}
