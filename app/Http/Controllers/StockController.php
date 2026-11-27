<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Stocks\StockMovementService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class StockController extends Controller
{
    public function __construct(private readonly StockMovementService $movements) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();

        $levels = DB::table('stock_levels')
            ->join('products', 'products.id', '=', 'stock_levels.product_id')
            ->join('units', 'units.id', '=', 'stock_levels.unit_id')
            ->join('establishments', 'establishments.id', '=', 'stock_levels.establishment_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'stock_levels.variant_id')
            ->where('stock_levels.tenant_id', $tenantId)
            ->orderBy('products.name')
            ->get([
                'stock_levels.id',
                'stock_levels.establishment_id',
                'stock_levels.product_id',
                'stock_levels.variant_id',
                'stock_levels.unit_id',
                'stock_levels.quantity',
                'stock_levels.reserved_quantity',
                'products.name as product_name',
                'product_variants.name as variant_name',
                'units.code as unit_code',
                'establishments.name as establishment_name',
            ])
            ->map(fn ($level) => [
                'id' => (int) $level->id,
                'establishment_id' => (int) $level->establishment_id,
                'product_id' => (int) $level->product_id,
                'variant_id' => $level->variant_id === null ? null : (int) $level->variant_id,
                'product_name' => $level->product_name,
                'variant_name' => $level->variant_name,
                'establishment_name' => $level->establishment_name,
                'unit_code' => $level->unit_code,
                'quantity' => (float) $level->quantity,
                'reserved_quantity' => (float) $level->reserved_quantity,
                'available_quantity' => max(0.0, (float) $level->quantity - (float) $level->reserved_quantity),
            ])
            ->all();

        $movements = DB::table('stock_movements')
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->join('units', 'units.id', '=', 'stock_movements.unit_id')
            ->where('stock_movements.tenant_id', $tenantId)
            ->orderByDesc('stock_movements.id')
            ->limit(60)
            ->get([
                'stock_movements.id',
                'stock_movements.type',
                'stock_movements.quantity',
                'stock_movements.source_type',
                'stock_movements.reference',
                'stock_movements.unit_cost_minor',
                'stock_movements.created_at',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->map(fn ($movement) => [
                'id' => (int) $movement->id,
                'type' => $movement->type,
                'quantity' => (float) $movement->quantity,
                'source_type' => $movement->source_type,
                'reference' => $movement->reference,
                'unit_cost_minor' => $movement->unit_cost_minor === null ? null : (int) $movement->unit_cost_minor,
                'created_at' => $movement->created_at,
                'product_name' => $movement->product_name,
                'unit_code' => $movement->unit_code,
            ])
            ->all();

        $lots = DB::table('stock_lots')
            ->join('stock_levels', 'stock_levels.id', '=', 'stock_lots.stock_level_id')
            ->join('products', 'products.id', '=', 'stock_levels.product_id')
            ->where('stock_lots.tenant_id', $tenantId)
            ->orderBy('stock_lots.expiry_date')
            ->limit(60)
            ->get([
                'stock_lots.id',
                'stock_lots.lot_number',
                'stock_lots.quantity',
                'stock_lots.expiry_date',
                'stock_lots.received_at',
                'stock_lots.unit_cost_minor',
                'products.name as product_name',
            ])
            ->map(fn ($lot) => [
                'id' => (int) $lot->id,
                'lot_number' => $lot->lot_number,
                'quantity' => (float) $lot->quantity,
                'expiry_date' => $lot->expiry_date,
                'received_at' => $lot->received_at,
                'unit_cost_minor' => $lot->unit_cost_minor === null ? null : (int) $lot->unit_cost_minor,
                'product_name' => $lot->product_name,
            ])
            ->all();

        return Inertia::render('Stocks/Index', [
            'levels' => $levels,
            'movements' => $movements,
            'lots' => $lots,
            'options' => [
                'products' => $this->options('products', $tenantId),
                'variants' => DB::table('product_variants')
                    ->where('tenant_id', $tenantId)
                    ->orderBy('name')
                    ->get(['id', 'product_id', 'name'])
                    ->map(fn ($variant) => ['value' => (string) $variant->id, 'label' => (string) $variant->name, 'product_id' => (int) $variant->product_id])
                    ->all(),
                'units' => DB::table('units')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code', 'name'])
                    ->map(fn ($unit) => ['value' => (string) $unit->id, 'label' => $unit->code.' — '.$unit->name])
                    ->all(),
                'establishments' => $this->options('establishments', $tenantId),
            ],
            'can' => [
                'view' => $request->user()->hasPermission('stocks.view'),
                'manage' => $request->user()->hasPermission('stocks.adjust'),
            ],
        ]);
    }

    public function adjust(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $user = $request->user();

        $data = $request->validate([
            'establishment_id' => [Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $request->integer('product_id'))),
            ],
            'unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'source_type' => ['required', 'string', 'max:80'],
            'source_id' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:120'],
            'lot_number' => ['nullable', 'string', 'max:80'],
            'expiry_date' => ['nullable', 'date'],
            'unit_cost_minor' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => (int) $data['establishment_id'],
            'product_id' => (int) $data['product_id'],
            'variant_id' => ($data['variant_id'] ?? null) === null ? null : (int) $data['variant_id'],
            'unit_id' => (int) $data['unit_id'],
            'direction' => $data['direction'],
            'quantity' => (float) $data['quantity'],
            'source_type' => $data['source_type'],
            'source_id' => (int) $data['source_id'],
            'reference' => $data['reference'],
            'lot_number' => $data['lot_number'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'unit_cost_minor' => ($data['unit_cost_minor'] ?? null) === null ? null : (int) $data['unit_cost_minor'],
            'user_id' => $user->getKey(),
        ]);

        return back()->with('success', 'Mouvement de stock enregistré et audité.');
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
}
