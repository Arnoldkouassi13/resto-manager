<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Stocks\StockReceiptService;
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

final class StockReceiptController extends Controller
{
    public function __construct(private readonly StockReceiptService $receipts) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();

        $receipts = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('type', 'reception')
            ->where('source_type', 'goods_receipt')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'number', 'issued_at', 'metadata'])
            ->map(function ($document): array {
                $metadata = json_decode((string) $document->metadata, true);
                $metadata = is_array($metadata) ? $metadata : [];
                $lines = is_array($metadata['lines'] ?? null) ? $metadata['lines'] : [];
                $quantity = array_sum(array_map(
                    static fn ($line): float => is_array($line) ? (float) ($line['quantity'] ?? 0) : 0.0,
                    $lines,
                ));

                return [
                    'id' => (int) $document->id,
                    'number' => (string) $document->number,
                    'issued_at' => $document->issued_at,
                    'lines' => count($lines),
                    'quantity' => $quantity,
                ];
            })
            ->all();

        $products = DB::table('products')
            ->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenantId)
            ->where('products.is_active', true)
            ->where('products.is_service', false)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->get(['products.id', 'products.base_unit_id', 'products.name', 'units.code as unit_code'])
            ->map(fn ($product) => [
                'value' => (string) $product->id,
                'label' => (string) $product->name.' · '.(string) $product->unit_code,
                'unit_id' => (string) $product->base_unit_id,
            ])
            ->all();

        $variants = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'product_id', 'name'])
            ->map(fn ($variant) => [
                'value' => (string) $variant->id,
                'label' => (string) $variant->name,
                'product_id' => (int) $variant->product_id,
            ])
            ->all();

        $units = DB::table('units')
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn ($unit) => [
                'value' => (string) $unit->id,
                'label' => (string) $unit->code.' — '.(string) $unit->name,
            ])
            ->all();

        return Inertia::render('StockReceipts/Index', [
            'receipts' => $receipts,
            'options' => [
                'products' => $products,
                'variants' => $variants,
                'units' => $units,
            ],
            'can' => [
                'view' => $request->user()->hasPermission('stocks.view'),
                'manage' => $request->user()->hasPermission('stocks.adjust'),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $activeEstablishmentId = (int) $context->requireEstablishment()->getKey();
        $user = $request->user();

        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'establishment_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')),
            ],
            'lines.*.variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'lines.*.unit_id' => [
                'required',
                'integer',
                Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'lines.*.unit_cost_minor' => ['nullable', 'integer', 'min:0'],
            'lines.*.lot_number' => ['nullable', 'string', 'max:80'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (isset($data['establishment_id']) && (int) $data['establishment_id'] !== $activeEstablishmentId) {
            abort(404);
        }

        try {
            $result = $this->receipts->store([
                'tenant_id' => $tenantId,
                'establishment_id' => $activeEstablishmentId,
                'request_id' => (string) $data['request_id'],
                'lines' => $data['lines'],
                'user_id' => $user->getKey(),
            ]);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'lines' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', sprintf('Marchandise stockée et auditée (%s).', $result['number']));
    }
}
