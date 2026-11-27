<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Purchases\PurchaseService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class PurchaseController extends Controller
{
    public function __construct(private readonly PurchaseService $purchases) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();

        $orders = DB::table('purchase_orders as orders')
            ->join('suppliers', 'suppliers.id', '=', 'orders.supplier_id')
            ->join('establishments', 'establishments.id', '=', 'orders.establishment_id')
            ->where('orders.tenant_id', $tenantId)
            ->orderByDesc('orders.id')
            ->get([
                'orders.id',
                'orders.supplier_id',
                'orders.establishment_id',
                'orders.reference',
                'orders.status',
                'orders.currency_code',
                'orders.ordered_at',
                'suppliers.name as supplier_name',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($order) => [
                'id' => (int) $order->id,
                'supplier_id' => (int) $order->supplier_id,
                'supplier_name' => (string) $order->supplier_name,
                'establishment_id' => (int) $order->establishment_id,
                'establishment_name' => (string) $order->establishment_name,
                'reference' => (string) $order->reference,
                'status' => (string) $order->status,
                'currency_code' => (string) $order->currency_code,
                'ordered_at' => $order->ordered_at,
                'items' => [],
            ])
            ->all();

        $orderIds = collect($orders)->pluck('id')->all();
        $orderItemsByOrder = DB::table('purchase_order_items as items')
            ->join('products', 'products.id', '=', 'items.product_id')
            ->join('units', 'units.id', '=', 'items.unit_id')
            ->where('items.tenant_id', $tenantId)
            ->whereIn('items.purchase_order_id', $orderIds)
            ->orderBy('items.id')
            ->get([
                'items.id',
                'items.purchase_order_id',
                'items.product_id',
                'items.quantity',
                'items.received_quantity',
                'items.unit_price_minor',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->groupBy(fn ($item) => (int) $item->purchase_order_id);

        $orders = collect($orders)
            ->map(fn (array $order) => $order + [
                'items' => $orderItemsByOrder->get($order['id'], collect())
                    ->map(fn ($item) => [
                        'id' => (int) $item->id,
                        'product_id' => (int) $item->product_id,
                        'product_name' => (string) $item->product_name,
                        'unit_code' => (string) $item->unit_code,
                        'quantity' => (float) $item->quantity,
                        'received_quantity' => (float) $item->received_quantity,
                        'unit_price_minor' => (int) $item->unit_price_minor,
                    ])
                    ->all(),
            ])
            ->all();

        $receipts = DB::table('purchase_receipts as receipts')
            ->join('purchase_orders as orders', 'orders.id', '=', 'receipts.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'orders.supplier_id')
            ->where('receipts.tenant_id', $tenantId)
            ->orderByDesc('receipts.id')
            ->limit(60)
            ->get([
                'receipts.id',
                'receipts.purchase_order_id',
                'receipts.reference',
                'receipts.received_at',
                'receipts.notes',
                'orders.reference as order_reference',
                'suppliers.name as supplier_name',
            ])
            ->map(fn ($receipt) => [
                'id' => (int) $receipt->id,
                'order_id' => (int) $receipt->purchase_order_id,
                'order_reference' => (string) $receipt->order_reference,
                'supplier_name' => (string) $receipt->supplier_name,
                'reference' => (string) $receipt->reference,
                'received_at' => $receipt->received_at,
                'notes' => $receipt->notes,
                'items' => [],
            ])
            ->all();

        $receiptIds = collect($receipts)->pluck('id')->all();
        $receiptItemsByReceipt = DB::table('purchase_receipt_items as items')
            ->join('products', 'products.id', '=', 'items.product_id')
            ->join('units', 'units.id', '=', 'items.unit_id')
            ->where('items.tenant_id', $tenantId)
            ->whereIn('items.purchase_receipt_id', $receiptIds)
            ->orderBy('items.id')
            ->get([
                'items.id',
                'items.purchase_receipt_id',
                'items.quantity',
                'items.unit_price_minor',
                'items.lot_number',
                'items.expiry_date',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->groupBy(fn ($item) => (int) $item->purchase_receipt_id);

        $receipts = collect($receipts)
            ->map(fn (array $receipt) => $receipt + [
                'items' => $receiptItemsByReceipt->get($receipt['id'], collect())
                    ->map(fn ($item) => [
                        'id' => (int) $item->id,
                        'product_name' => (string) $item->product_name,
                        'unit_code' => (string) $item->unit_code,
                        'quantity' => (float) $item->quantity,
                        'unit_price_minor' => (int) $item->unit_price_minor,
                        'lot_number' => (string) $item->lot_number,
                        'expiry_date' => $item->expiry_date,
                    ])
                    ->all(),
            ])
            ->all();

        return Inertia::render('Purchases/Index', [
            'orders' => $orders,
            'receipts' => $receipts,
            'options' => [
                'suppliers' => $this->options('suppliers', $tenantId),
                'establishments' => $this->options('establishments', $tenantId),
                'products' => DB::table('products')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) $row->name])
                    ->all(),
                'units' => DB::table('units')
                    ->where('is_active', true)
                    ->orderBy('code')
                    ->get(['id', 'code'])
                    ->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) $row->code])
                    ->all(),
            ],
            'can' => [
                'view' => $request->user()->hasPermission('purchases.view'),
                'manage' => $request->user()->hasPermission('purchases.manage'),
            ],
        ]);
    }

    public function storeOrder(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();

        $reference = $request->string('reference')->toString();

        if ($reference === '') {
            $reference = 'BC-'.date('Y').'-'.Str::upper(Str::random(6));
        }

        $request->merge(['reference' => $reference]);

        $data = $request->validate([
            'supplier_id' => [Rule::exists('suppliers', 'id')->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('is_active', true))],
            'establishment_id' => [Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'reference' => [
                'required',
                'string',
                'max:80',
                Rule::unique('purchase_orders', 'reference')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at'))],
            'items.*.unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price_minor' => ['required', 'integer', 'min:0'],
        ]);

        $currencyCode = strtoupper((string) ($data['currency_code'] ?? 'XOF'));

        try {
            $this->purchases->createOrder(
                $tenantId,
                (int) $data['supplier_id'],
                (int) $data['establishment_id'],
                $reference,
                $currencyCode,
                (int) $request->user()->getKey(),
                collect($data['items'])->map(fn ($item) => [
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'quantity' => (float) $item['quantity'],
                    'unit_price_minor' => (int) $item['unit_price_minor'],
                ])->all(),
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['order' => $exception->getMessage()]);
        }

        return back()->with('success', 'Bon de commande créé en brouillon.');
    }

    public function placeOrder(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $tenantId = $context->requireTenantId();

        if ($this->findTenantRow('purchase_orders', $tenantId, $order) === null) {
            abort(404);
        }

        try {
            $this->purchases->placeOrder($tenantId, $order, (int) $request->user()->getKey());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['order' => $exception->getMessage()]);
        }

        return back()->with('success', 'Commande transmise au fournisseur.');
    }

    public function receiveOrder(Request $request, TenantContext $context, int $order): RedirectResponse
    {
        $tenantId = $context->requireTenantId();

        if ($this->findTenantRow('purchase_orders', $tenantId, $order) === null) {
            abort(404);
        }

        $reference = $request->string('reference')->toString();

        if ($reference === '') {
            $reference = 'BR-'.date('Y').'-'.Str::upper(Str::random(6));
        }

        $request->merge(['reference' => $reference]);

        $data = $request->validate([
            'reference' => [
                'required',
                'string',
                'max:80',
                Rule::unique('purchase_receipts', 'reference')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => [
                'required',
                'integer',
                Rule::exists('purchase_order_items', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('purchase_order_id', $order)),
            ],
            'items.*.product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at'))],
            'items.*.unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price_minor' => ['required', 'integer', 'min:0'],
            'items.*.lot_number' => ['nullable', 'string', 'max:80'],
            'items.*.expiry_date' => ['nullable', 'date'],
        ]);

        try {
            $this->purchases->receive(
                $tenantId,
                $order,
                $reference,
                (int) $request->user()->getKey(),
                collect($data['items'])->map(fn ($item) => [
                    'order_item_id' => (int) $item['order_item_id'],
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'quantity' => (float) $item['quantity'],
                    'unit_price_minor' => (int) $item['unit_price_minor'],
                    'lot_number' => $item['lot_number'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                ])->all(),
                $data['notes'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['items' => $exception->getMessage()]);
        }

        return back()->with('success', 'Réception enregistrée et valorisée.');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function options(string $table, int $tenantId): array
    {
        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) $row->name])
            ->all();
    }

    private function findTenantRow(string $table, int $tenantId, int $id): ?object
    {
        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();
    }
}
