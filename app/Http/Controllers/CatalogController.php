<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit\AuditLogger;
use App\Support\Catalog\AvailabilityService;
use App\Support\Catalog\CatalogKeys;
use App\Support\Catalog\PriceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CatalogController extends Controller
{
    public function __construct(
        private readonly PriceService $prices,
        private readonly AvailabilityService $availability,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();
        $currencyCode = $establishment->effectiveCurrency();

        $categories = DB::table('categories')
            ->leftJoin('categories as parent', 'parent.id', '=', 'categories.parent_id')
            ->where('categories.tenant_id', $tenantId)
            ->orderBy('categories.sort_order')
            ->orderBy('categories.name')
            ->get([
                'categories.id',
                'categories.parent_id',
                'categories.name',
                'categories.slug',
                'categories.sort_order',
                'categories.is_active',
                'parent.name as parent_name',
            ])
            ->map(fn ($category) => [
                'id' => (int) $category->id,
                'parent_id' => $category->parent_id === null ? null : (int) $category->parent_id,
                'parent_name' => $category->parent_name,
                'name' => $category->name,
                'slug' => $category->slug,
                'sort_order' => (int) $category->sort_order,
                'is_active' => (bool) $category->is_active,
            ])
            ->all();

        $products = DB::table('products')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenantId)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->get([
                'products.id',
                'products.category_id',
                'products.base_unit_id',
                'products.name',
                'products.slug',
                'products.sku',
                'products.description',
                'products.image_path',
                'products.is_service',
                'products.track_stock',
                'products.is_active',
                'categories.name as category_name',
                'units.code as unit_code',
            ])
            ->map(function ($product) use ($tenantId, $establishment, $currencyCode): array {
                $price = $this->prices->resolve(
                    $tenantId,
                    (int) $product->id,
                    null,
                    $establishment->getKey(),
                    $currencyCode,
                );
                $availability = $this->availability->resolve(
                    $tenantId,
                    $establishment->getKey(),
                    (int) $product->id,
                );

                return [
                    'id' => (int) $product->id,
                    'category_id' => $product->category_id === null ? null : (int) $product->category_id,
                    'category_name' => $product->category_name ?? 'Sans catégorie',
                    'base_unit_id' => (int) $product->base_unit_id,
                    'unit_code' => $product->unit_code,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'sku' => $product->sku,
                    'description' => $product->description,
                    'image_url' => $this->imageUrl($product->image_path),
                    'is_service' => (bool) $product->is_service,
                    'track_stock' => (bool) $product->track_stock,
                    'is_active' => (bool) $product->is_active,
                    'price_minor' => $price['price_minor'] ?? null,
                    'price_scope' => $price['scope_label'] ?? null,
                    'price_history' => $this->prices->history($tenantId, (int) $product->id),
                    'availability' => $availability,
                ];
            })
            ->all();

        $variants = DB::table('product_variants')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'product_variants.product_id')
                    ->on('products.tenant_id', '=', 'product_variants.tenant_id');
            })
            ->where('product_variants.tenant_id', $tenantId)
            ->whereNull('products.deleted_at')
            ->orderBy('products.name')
            ->orderBy('product_variants.name')
            ->get([
                'product_variants.id',
                'product_variants.product_id',
                'product_variants.name',
                'product_variants.sku',
                'product_variants.barcode',
                'product_variants.attributes',
                'product_variants.is_active',
                'products.name as product_name',
            ])
            ->map(fn ($variant) => [
                'id' => (int) $variant->id,
                'product_id' => (int) $variant->product_id,
                'product_name' => $variant->product_name,
                'name' => $variant->name,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'attributes' => $variant->attributes,
                'is_active' => (bool) $variant->is_active,
            ])
            ->all();

        $stations = DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishment->getKey())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'kind'])
            ->map(fn ($station) => [
                'id' => (int) $station->id,
                'name' => $station->name,
                'kind' => $station->kind,
            ])
            ->all();

        $productStations = DB::table('product_stations')
            ->join('preparation_stations', 'preparation_stations.id', '=', 'product_stations.station_id')
            ->where('product_stations.tenant_id', $tenantId)
            ->get(['product_stations.product_id', 'product_stations.station_id', 'product_stations.is_primary', 'preparation_stations.name as station_name'])
            ->map(fn ($link) => [
                'product_id' => (int) $link->product_id,
                'station_id' => (int) $link->station_id,
                'station_name' => $link->station_name,
                'is_primary' => (bool) $link->is_primary,
            ])
            ->all();

        return Inertia::render('Catalog/Index', [
            'categories' => $categories,
            'products' => $products,
            'variants' => $variants,
            'overrides' => $this->availability->allOverrides($tenantId),
            'productStations' => $productStations,
            'options' => [
                'categories' => array_map(
                    fn ($category) => ['value' => (string) $category['id'], 'label' => $category['name']],
                    $categories,
                ),
                'products' => array_map(
                    fn ($product) => ['value' => (string) $product['id'], 'label' => $product['name']],
                    $products,
                ),
                'units' => DB::table('units')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code', 'name'])
                    ->map(fn ($unit) => ['value' => (string) $unit->id, 'label' => $unit->code.' — '.$unit->name])
                    ->all(),
                'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')
                    ->get(['code', 'name'])
                    ->map(fn ($currency) => ['value' => $currency->code, 'label' => $currency->code.' — '.$currency->name])
                    ->all(),
                'taxRates' => DB::table('tax_rates')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code', 'name', 'percentage'])
                    ->map(fn ($rate) => [
                        'value' => (string) $rate->id,
                        'label' => $rate->code.' — '.$rate->percentage.' %',
                    ])
                    ->all(),
                'stations' => array_map(
                    fn ($station) => ['value' => (string) $station['id'], 'label' => $station['name']],
                    $stations,
                ),
                'establishments' => DB::table('establishments')
                    ->where('tenant_id', $tenantId)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($establishmentOption) => [
                        'value' => (string) $establishmentOption->id,
                        'label' => $establishmentOption->name,
                    ])
                    ->all(),
            ],
            'can' => [
                'view' => $request->user()->hasPermission('catalog.view'),
                'manage' => $request->user()->hasPermission('catalog.manage'),
            ],
            'context' => [
                'tenant_name' => $context->requireTenant()->name,
                'establishment_name' => $establishment->name,
                'currency_code' => $currencyCode,
            ],
        ]);
    }

    public function storeCategory(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validateCategory($request, $tenantId);

        $id = DB::table('categories')->insertGetId([
            'tenant_id' => $tenantId,
            'parent_id' => $data['parent_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'categorie'),
            'description' => $data['description'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('catalog.category_created', null, [], $data, [
            'tenant_id' => $tenantId,
            'category_id' => $id,
        ], 'Catégorie créée.');

        return back()->with('success', 'Catégorie créée.');
    }

    public function updateCategory(Request $request, TenantContext $context, int $category): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('categories', $tenantId, $category);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validateCategory($request, $tenantId, $category);
        $newValues = [
            'parent_id' => $data['parent_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'categorie'),
            'description' => $data['description'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('categories')->where('id', $category)->where('tenant_id', $tenantId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log('catalog.category_updated', null, (array) $existing, $newValues, [
            'tenant_id' => $tenantId,
            'category_id' => $category,
        ], 'Catégorie mise à jour.');

        return back()->with('success', 'Catégorie mise à jour.');
    }

    public function destroyCategory(TenantContext $context, int $category): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('categories', $tenantId, $category);

        if ($existing === null) {
            abort(404);
        }

        $used = DB::table('products')->where('tenant_id', $tenantId)->where('category_id', $category)->exists()
            || DB::table('categories')->where('tenant_id', $tenantId)->where('parent_id', $category)->exists();

        if ($used) {
            throw ValidationException::withMessages([
                'category' => 'Cette catégorie est utilisée et ne peut pas être supprimée.',
            ]);
        }

        DB::table('categories')->where('id', $category)->where('tenant_id', $tenantId)->delete();

        $this->audit->log('catalog.category_deleted', null, (array) $existing, [], [
            'tenant_id' => $tenantId,
            'category_id' => $category,
        ], 'Catégorie supprimée.');

        return back()->with('success', 'Catégorie supprimée.');
    }

    public function storeProduct(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validateProduct($request, $tenantId);
        $imagePath = $this->storeProductImage($request);

        $id = DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'category_id' => $data['category_id'],
            'base_unit_id' => (int) $data['base_unit_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'produit'),
            'sku' => $data['sku'],
            'description' => $data['description'],
            'image_path' => $imagePath,
            'is_service' => (bool) ($data['is_service'] ?? false),
            'track_stock' => (bool) ($data['track_stock'] ?? true),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $auditData = $data;
        unset($auditData['image'], $auditData['remove_image']);
        $auditData['image_path'] = $imagePath;

        $this->audit->log('catalog.product_created', null, [], $auditData, [
            'tenant_id' => $tenantId,
            'product_id' => $id,
        ], 'Produit créé.');

        return back()->with('success', 'Produit créé.');
    }

    public function updateProduct(Request $request, TenantContext $context, int $product): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('products', $tenantId, $product);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validateProduct($request, $tenantId, $product);
        $imagePath = $existing->image_path;

        if ($request->hasFile('image')) {
            $imagePath = $this->storeProductImage($request);

            if ($existing->image_path !== null) {
                Storage::disk('public')->delete($existing->image_path);
            }
        } elseif ($request->boolean('remove_image') && $existing->image_path !== null) {
            Storage::disk('public')->delete($existing->image_path);
            $imagePath = null;
        }

        $newValues = [
            'category_id' => $data['category_id'],
            'base_unit_id' => (int) $data['base_unit_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'produit'),
            'sku' => $data['sku'],
            'description' => $data['description'],
            'image_path' => $imagePath,
            'is_service' => (bool) ($data['is_service'] ?? false),
            'track_stock' => (bool) ($data['track_stock'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('products')->where('id', $product)->where('tenant_id', $tenantId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log('catalog.product_updated', null, (array) $existing, $newValues, [
            'tenant_id' => $tenantId,
            'product_id' => $product,
        ], 'Produit mis à jour.');

        return back()->with('success', 'Produit mis à jour.');
    }

    public function destroyProduct(TenantContext $context, int $product): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('products', $tenantId, $product);

        if ($existing === null) {
            abort(404);
        }

        $usages = [];

        foreach (['sale_items', 'order_items', 'stock_movements', 'stock_levels', 'recipe_items'] as $table) {
            if (DB::table($table)->where('tenant_id', $tenantId)->where('product_id', $product)->exists()) {
                $usages[] = $table;
            }
        }

        if ($usages !== []) {
            throw ValidationException::withMessages([
                'product' => 'Produit utilisé par : '.implode(', ', $usages).'. Suppression refusée.',
            ]);
        }

        DB::table('products')->where('id', $product)->where('tenant_id', $tenantId)
            ->update(['deleted_at' => now(), 'updated_at' => now()]);

        $this->audit->log('catalog.product_deleted', null, (array) $existing, [], [
            'tenant_id' => $tenantId,
            'product_id' => $product,
        ], 'Produit archivé.');

        return back()->with('success', 'Produit archivé.');
    }

    public function attachStation(Request $request, TenantContext $context, int $product): RedirectResponse
    {
        $tenantId = $context->requireTenantId();

        if ($this->findTenantRow('products', $tenantId, $product) === null) {
            abort(404);
        }

        $data = $request->validate([
            'station_id' => [
                'required',
                Rule::exists('preparation_stations', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'is_primary' => ['boolean'],
        ]);

        DB::table('product_stations')->updateOrInsert([
            'tenant_id' => $tenantId,
            'product_id' => $product,
            'station_id' => (int) $data['station_id'],
        ], [
            'is_primary' => (bool) ($data['is_primary'] ?? false),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('catalog.product_station_linked', null, [], $data, [
            'tenant_id' => $tenantId,
            'product_id' => $product,
            'station_id' => (int) $data['station_id'],
        ], 'Poste associé au produit.');

        return back()->with('success', 'Poste associé au produit.');
    }

    public function storeVariant(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validateVariant($request, $tenantId);

        $id = DB::table('product_variants')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
            'name' => $data['name'],
            'sku' => $data['sku'],
            'barcode' => $data['barcode'],
            'attributes' => $data['attributes'] === null
                ? null
                : json_encode($data['attributes'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('catalog.variant_created', null, [], $data, [
            'tenant_id' => $tenantId,
            'variant_id' => $id,
        ], 'Variante créée.');

        return back()->with('success', 'Variante créée.');
    }

    public function updateVariant(Request $request, TenantContext $context, int $variant): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('product_variants', $tenantId, $variant);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validateVariant($request, $tenantId, $variant);
        $newValues = [
            'product_id' => (int) $data['product_id'],
            'name' => $data['name'],
            'sku' => $data['sku'],
            'barcode' => $data['barcode'],
            'attributes' => $data['attributes'] === null
                ? null
                : json_encode($data['attributes'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('product_variants')->where('id', $variant)->where('tenant_id', $tenantId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log('catalog.variant_updated', null, (array) $existing, $newValues, [
            'tenant_id' => $tenantId,
            'variant_id' => $variant,
        ], 'Variante mise à jour.');

        return back()->with('success', 'Variante mise à jour.');
    }

    public function storePrice(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validatePrice($request, $tenantId);

        $id = DB::table('product_prices')->insertGetId($this->pricePayload($tenantId, $data));

        $this->audit->log('catalog.price_created', null, [], $data, [
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
            'price_id' => $id,
        ], 'Prix créé sans modifier l’historique.');

        return back()->with('success', 'Prix ajouté à l’historique.');
    }

    public function updatePrice(Request $request, TenantContext $context, int $price): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('product_prices', $tenantId, $price);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validatePrice($request, $tenantId, $price);

        DB::table('product_prices')->where('id', $price)->where('tenant_id', $tenantId)
            ->update($this->pricePayload($tenantId, $data) + ['updated_at' => now()]);

        $this->audit->log('catalog.price_updated', null, (array) $existing, $data, [
            'tenant_id' => $tenantId,
            'price_id' => $price,
        ], 'Entrée de prix mise à jour.');

        return back()->with('success', 'Prix mis à jour.');
    }

    public function storeOverride(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $request->validate([
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $request->integer('product_id'))),
            ],
            'establishment_id' => [
                'nullable',
                Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'is_available' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after:valid_from'],
        ]);

        $scopeKey = CatalogKeys::availabilityScopeKey(
            ($data['variant_id'] ?? null) === null ? null : (int) $data['variant_id'],
            ($data['establishment_id'] ?? null) === null ? null : (int) $data['establishment_id'],
        );

        $attributes = [
            'is_available' => (bool) $data['is_available'],
            'reason' => $data['reason'],
            'valid_from' => ($data['valid_from'] ?? null) === null
                ? null
                : Carbon::parse($data['valid_from'])->toDateTimeString(),
            'valid_until' => ($data['valid_until'] ?? null) === null
                ? null
                : Carbon::parse($data['valid_until'])->toDateTimeString(),
            'created_by' => $request->user()->getKey(),
            'updated_at' => now(),
        ];

        DB::table('product_availability_overrides')->updateOrInsert([
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
            'scope_key' => $scopeKey,
        ], $attributes + ['created_at' => now()]);

        $this->audit->log('catalog.availability_override', null, [], $attributes + [
            'product_id' => (int) $data['product_id'],
            'scope_key' => $scopeKey,
        ], [
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
        ], 'Dérogation de disponibilité enregistrée.');

        return back()->with('success', 'Dérogation enregistrée et auditée.');
    }

    public function destroyOverride(TenantContext $context, int $override): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('product_availability_overrides', $tenantId, $override);

        if ($existing === null) {
            abort(404);
        }

        DB::table('product_availability_overrides')
            ->where('id', $override)
            ->where('tenant_id', $tenantId)
            ->delete();

        $this->audit->log('catalog.availability_override_removed', null, (array) $existing, [], [
            'tenant_id' => $tenantId,
            'override_id' => $override,
        ], 'Dérogation de disponibilité supprimée.');

        return back()->with('success', 'Dérogation supprimée.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCategory(Request $request, int $tenantId, ?int $ignore = null): array
    {
        $slugRule = Rule::unique('categories', 'slug')->where(fn ($query) => $query->where('tenant_id', $tenantId));
        $parentRule = Rule::exists('categories', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId));

        if ($ignore !== null) {
            $slugRule->ignore($ignore);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/', $slugRule],
            'parent_id' => ['nullable', $parentRule],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['boolean'],
        ]);

        if ($ignore !== null && isset($data['parent_id']) && (int) $data['parent_id'] === $ignore) {
            throw ValidationException::withMessages(['parent_id' => 'Une catégorie ne peut pas être son propre parent.']);
        }

        $data['parent_id'] = ($data['parent_id'] ?? null) === null ? null : (int) $data['parent_id'];
        $data['description'] = $data['description'] ?? null;
        $data['slug'] = $data['slug'] ?? null;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProduct(Request $request, int $tenantId, ?int $ignore = null): array
    {
        $slugRule = Rule::unique('products', 'slug')
            ->where(fn ($query) => $query->where('tenant_id', $tenantId)->whereNull('deleted_at'));
        $skuRule = Rule::unique('products', 'sku')
            ->where(fn ($query) => $query->where('tenant_id', $tenantId)->whereNull('deleted_at'));

        if ($ignore !== null) {
            $slugRule->ignore($ignore);
            $skuRule->ignore($ignore);
        }

        $data = $request->validate([
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'base_unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9-]+$/', $slugRule],
            'sku' => ['nullable', 'string', 'max:80', $skuRule],
            'description' => ['nullable', 'string', 'max:2000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_image' => ['boolean'],
            'is_service' => ['boolean'],
            'track_stock' => ['boolean'],
            'is_active' => ['boolean'],
        ]);

        $data['category_id'] = ($data['category_id'] ?? null) === null ? null : (int) $data['category_id'];
        $data['base_unit_id'] = (int) $data['base_unit_id'];
        $data['slug'] = $data['slug'] ?? null;
        $data['sku'] = $data['sku'] ?? null;
        $data['description'] = $data['description'] ?? null;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateVariant(Request $request, int $tenantId, ?int $ignore = null): array
    {
        $skuRule = Rule::unique('product_variants', 'sku')->where(fn ($query) => $query->where('tenant_id', $tenantId));
        $barcodeRule = Rule::unique('product_variants', 'barcode')->where(fn ($query) => $query->where('tenant_id', $tenantId));

        if ($ignore !== null) {
            $skuRule->ignore($ignore);
            $barcodeRule->ignore($ignore);
        }

        $data = $request->validate([
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'name' => ['required', 'string', 'max:120'],
            'sku' => ['nullable', 'string', 'max:80', $skuRule],
            'barcode' => ['nullable', 'string', 'max:64', $barcodeRule],
            'attributes' => ['nullable', 'array'],
            'is_active' => ['boolean'],
        ]);

        $data['product_id'] = (int) $data['product_id'];
        $data['sku'] = $data['sku'] ?? null;
        $data['barcode'] = $data['barcode'] ?? null;
        $data['attributes'] = $data['attributes'] ?? null;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePrice(Request $request, int $tenantId, ?int $ignore = null): array
    {
        $productId = $request->integer('product_id');
        $scopeRule = Rule::unique('product_prices', 'price_scope_key')
            ->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId));

        if ($ignore !== null) {
            $scopeRule->ignore($ignore);
        }

        $data = $request->validate([
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)),
            ],
            'establishment_id' => [
                'nullable',
                Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],
            'currency_code' => [Rule::exists('currencies', 'code')->where(fn ($query) => $query->where('is_active', true))],
            'price_minor' => ['required', 'integer', 'min:0'],
            'cost_minor' => ['nullable', 'integer', 'min:0'],
            'tax_rate_id' => ['nullable', Rule::exists('tax_rates', 'id')],
            'effective_at' => ['nullable', 'date'],
            'is_active' => ['boolean'],
        ]);

        $effectiveAt = ($data['effective_at'] ?? null) === null
            ? null
            : Carbon::parse($data['effective_at'])->toDateTimeString();

        $request->merge(['price_scope_key' => CatalogKeys::priceScopeKey(
            ($data['variant_id'] ?? null) === null ? null : (int) $data['variant_id'],
            ($data['establishment_id'] ?? null) === null ? null : (int) $data['establishment_id'],
            (string) $data['currency_code'],
            $effectiveAt,
        )]);

        $request->validate(['price_scope_key' => ['required', 'string', 'max:120', $scopeRule]]);
        $data['price_scope_key'] = $request->string('price_scope_key')->toString();

        $data['variant_id'] = ($data['variant_id'] ?? null) === null ? null : (int) $data['variant_id'];
        $data['establishment_id'] = ($data['establishment_id'] ?? null) === null ? null : (int) $data['establishment_id'];
        $data['cost_minor'] = ($data['cost_minor'] ?? null) === null ? null : (int) $data['cost_minor'];
        $data['tax_rate_id'] = ($data['tax_rate_id'] ?? null) === null ? null : (int) $data['tax_rate_id'];
        $data['effective_at'] = $effectiveAt;
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function pricePayload(int $tenantId, array $data): array
    {
        return [
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
            'variant_id' => $data['variant_id'],
            'establishment_id' => $data['establishment_id'],
            'currency_code' => strtoupper((string) $data['currency_code']),
            'price_minor' => (int) $data['price_minor'],
            'cost_minor' => $data['cost_minor'],
            'tax_rate_id' => $data['tax_rate_id'],
            'effective_at' => $data['effective_at'],
            'is_active' => (bool) $data['is_active'],
            'price_scope_key' => $data['price_scope_key'],
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function storeProductImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }

        $path = $request->file('image')->store('products', 'public');

        return is_string($path) ? $path : null;
    }

    private function imageUrl(?string $path): ?string
    {
        return $path === null || $path === '' ? null : Storage::disk('public')->url($path);
    }

    private function slug(?string $value, string $name, string $fallback): string
    {
        $slug = Str::slug($value ?? $name);

        return $slug !== '' ? $slug : $fallback.'-'.Str::lower(Str::random(6));
    }

    private function findTenantRow(string $table, int $tenantId, int $id): ?object
    {
        /** @var object|null $row */
        $row = DB::table($table)->where('tenant_id', $tenantId)->where('id', $id)->first();

        return $row;
    }
}
