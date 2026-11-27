<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Catalog\PriceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OfflineController extends Controller
{
    public function __construct(private readonly PriceService $prices) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishmentId = (int) $context->requireEstablishment()->getKey();
        $currency = strtoupper((string) (
            DB::table('establishments')->where('id', $establishmentId)->value('currency')
            ?: DB::table('tenants')->where('id', $tenantId)->value('currency')
            ?: 'XOF'
        ));
        $now = now();

        $catalog = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'sku'])
            ->map(function ($product) use ($tenantId, $establishmentId, $currency, $now): array {
                $price = $this->prices->resolve(
                    $tenantId,
                    (int) $product->id,
                    null,
                    $establishmentId,
                    $currency,
                    $now,
                );

                return [
                    'product_id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'sku' => (string) $product->sku,
                    'unit_price_minor' => $price === null ? null : (int) $price['price_minor'],
                ];
            })
            ->all();

        return Inertia::render('Offline/Index', [
            'context' => [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'currency_code' => $currency,
            ],
            'catalog' => $catalog,
            'offline' => [
                'sale_ttl_hours' => (int) config('resto.offline.sale_ttl_hours', 72),
                'max_clock_drift_seconds' => (int) config('resto.offline.max_clock_drift_seconds', 300),
            ],
            'can' => [
                'sync' => (bool) $request->user()->hasPermission('sales.create', $context->establishment()),
            ],
        ]);
    }
}
