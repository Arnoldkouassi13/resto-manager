<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Stocks\TransferService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TransferController extends Controller
{
    public function __construct(private readonly TransferService $transfers) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();

        $transfers = DB::table('transfers')
            ->join('establishments as source', 'source.id', '=', 'transfers.from_establishment_id')
            ->join('establishments as target', 'target.id', '=', 'transfers.to_establishment_id')
            ->where('transfers.tenant_id', $tenantId)
            ->orderByDesc('transfers.id')
            ->get([
                'transfers.id',
                'transfers.reference',
                'transfers.status',
                'transfers.shipped_at',
                'transfers.received_at',
                'source.name as from_name',
                'target.name as to_name',
            ])
            ->map(fn ($transfer) => [
                'id' => (int) $transfer->id,
                'reference' => (string) $transfer->reference,
                'status' => (string) $transfer->status,
                'shipped_at' => $transfer->shipped_at,
                'received_at' => $transfer->received_at,
                'from_name' => (string) $transfer->from_name,
                'to_name' => (string) $transfer->to_name,
                'items' => [],
            ])
            ->all();

        $transferIds = collect($transfers)->pluck('id')->all();
        $itemsByTransfer = DB::table('transfer_items')
            ->join('products', 'products.id', '=', 'transfer_items.product_id')
            ->join('units', 'units.id', '=', 'transfer_items.unit_id')
            ->where('transfer_items.tenant_id', $tenantId)
            ->whereIn('transfer_items.transfer_id', $transferIds)
            ->orderBy('transfer_items.id')
            ->get([
                'transfer_items.id',
                'transfer_items.transfer_id',
                'transfer_items.quantity',
                'transfer_items.received_quantity',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->groupBy(fn ($item) => (int) $item->transfer_id);

        $transfers = collect($transfers)
            ->map(fn (array $transfer) => $transfer + [
                'items' => $itemsByTransfer->get($transfer['id'], collect())
                    ->map(fn ($item) => [
                        'id' => (int) $item->id,
                        'quantity' => (float) $item->quantity,
                        'received_quantity' => (float) $item->received_quantity,
                        'product_name' => (string) $item->product_name,
                        'unit_code' => (string) $item->unit_code,
                    ])
                    ->all(),
            ])
            ->all();

        return Inertia::render('Transfers/Index', [
            'transfers' => $transfers,
            'options' => [
                'establishments' => DB::table('establishments')->where('tenant_id', $tenantId)
                    ->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($row) => ['value' => (string) $row->id, 'label' => $row->name])->all(),
                'products' => DB::table('products')->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($row) => ['value' => (string) $row->id, 'label' => $row->name])->all(),
                'units' => DB::table('units')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code'])
                    ->map(fn ($row) => ['value' => (string) $row->id, 'label' => $row->code])->all(),
            ],
            'can' => ['manage' => $request->user()->hasPermission('transfers.manage')],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $reference = $request->string('reference')->toString();

        if ($reference === '') {
            $reference = 'TRF-'.date('Y').'-'.Str::upper(Str::random(6));
        }

        $data = $request->validate([
            'from_establishment_id' => [Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'to_establishment_id' => [Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'reference' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('transfers', 'reference')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'items.*.unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
        ]);

        $this->transfers->create(
            $tenantId,
            (int) $data['from_establishment_id'],
            (int) $data['to_establishment_id'],
            $reference,
            $request->user()->getKey(),
            collect($data['items'])->map(fn ($item) => [
                'product_id' => (int) $item['product_id'],
                'unit_id' => (int) $item['unit_id'],
                'quantity' => (float) $item['quantity'],
            ])->all(),
        );

        return back()->with('success', 'Transfert créé en brouillon.');
    }

    public function ship(Request $request, TenantContext $context, int $transfer): RedirectResponse
    {
        $this->transfers->ship($context->requireTenantId(), $transfer, $request->user()->getKey());

        return back()->with('success', 'Transfert expédié : stock source débité.');
    }

    public function receive(Request $request, TenantContext $context, int $transfer): RedirectResponse
    {
        $data = $request->validate([
            'quantities' => ['required', 'array'],
            'quantities.*' => ['numeric', 'min:0'],
        ]);

        $this->transfers->receive(
            $context->requireTenantId(),
            $transfer,
            $request->user()->getKey(),
            collect($data['quantities'])->map(fn ($quantity) => (float) $quantity)->all(),
        );

        return back()->with('success', 'Réception enregistrée et auditées.');
    }
}
