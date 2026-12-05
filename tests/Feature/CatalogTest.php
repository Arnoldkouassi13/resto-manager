<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Catalog\CatalogKeys;
use App\Support\Catalog\PriceService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_open_catalog_with_resolved_price_and_availability(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $categoryId = $this->createCategory($tenantId, 'Plats', 'plats');
        $productId = $this->createProduct($tenantId, [
            'category_id' => $categoryId,
            'name' => 'Attiéké poisson',
            'slug' => 'attieke-poisson',
            'sku' => 'PLAT-001',
            'base_unit_id' => $this->unitId('PC'),
        ]);

        $this->addPrice($tenantId, $productId, [
            'price_minor' => 2500,
            'cost_minor' => 1200,
        ]);
        $this->addStock($tenantId, $establishmentId, $productId, $this->unitId('PC'), 8);

        $this->actingAs($scenario['manager'])
            ->get('/catalog')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Index')
                ->where('categories.0.name', 'Plats')
                ->where('products.0.name', 'Attiéké poisson')
                ->where('products.0.price_minor', 2500)
                ->where('products.0.price_scope', 'produit / entreprise')
                ->where('products.0.availability.is_available', true)
                ->where('products.0.availability.source', 'stock')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->where('context.currency_code', 'XOF')
                ->has('options.units')
                ->has('options.establishments'));
    }

    public function test_manager_can_upload_replace_and_remove_product_image(): void
    {
        Storage::fake('public');

        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $unitId = $this->unitId('PC');

        $this->actingAs($scenario['manager'])
            ->post('/catalog/products', [
                'name' => 'Jus de bissap',
                'base_unit_id' => $unitId,
                'image' => UploadedFile::fake()->image('bissap.jpg', 900, 600),
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('name', 'Jus de bissap')
            ->first();

        $this->assertNotNull($product);

        $firstPath = (string) $product->image_path;

        $this->assertNotSame('', $firstPath);
        Storage::disk('public')->assertExists($firstPath);

        $this->actingAs($scenario['manager'])
            ->get('/catalog')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.0.image_url', Storage::disk('public')->url($firstPath))
                ->etc());

        $this->actingAs($scenario['manager'])
            ->put('/catalog/products/'.$product->id, [
                'name' => 'Jus de bissap',
                'base_unit_id' => $unitId,
                'image' => UploadedFile::fake()->image('bissap-2.jpg', 600, 600),
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $secondPath = (string) DB::table('products')->where('id', $product->id)->value('image_path');

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        $this->actingAs($scenario['manager'])
            ->put('/catalog/products/'.$product->id, [
                'name' => 'Jus de bissap',
                'base_unit_id' => $unitId,
                'remove_image' => true,
                'is_active' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull(DB::table('products')->where('id', $product->id)->value('image_path'));
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_product_image_must_be_a_supported_image(): void
    {
        Storage::fake('public');

        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['manager'])
            ->post('/catalog/products', [
                'name' => 'Faux plat',
                'base_unit_id' => $this->unitId('PC'),
                'image' => UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasErrors('image');

        $this->assertDatabaseMissing('products', ['name' => 'Faux plat']);
    }

    public function test_category_slug_is_unique_within_tenant_and_cross_tenant_update_is_rejected(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $otherTenantId = (int) $scenario['otherTenant']->id;

        $this->actingAs($scenario['manager'])
            ->post('/catalog/categories', [
                'name' => 'Boissons',
                'slug' => 'boissons',
                'sort_order' => 2,
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertSame(1, DB::table('categories')
            ->where('tenant_id', $tenantId)
            ->where('slug', 'boissons')
            ->count());

        $this->actingAs($scenario['manager'])
            ->post('/catalog/categories', [
                'name' => 'Boissons dupliquées',
                'slug' => 'boissons',
            ])
            ->assertSessionHasErrors('slug');

        $this->assertSame(1, DB::table('categories')
            ->where('tenant_id', $tenantId)
            ->where('slug', 'boissons')
            ->count());

        $foreignId = $this->createCategory($otherTenantId, 'Boissons externes', 'boissons');

        $this->actingAs($scenario['manager'])
            ->put('/catalog/categories/'.$foreignId, [
                'name' => 'Modifiée depuis un autre tenant',
                'slug' => 'boissons',
            ])
            ->assertNotFound();

        $this->assertSame('Boissons externes', DB::table('categories')->where('id', $foreignId)->value('name'));
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'catalog.category_created')
            ->count());
    }

    public function test_price_priority_is_variant_then_establishment_then_effective_date(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, [
            'name' => 'Café',
            'slug' => 'cafe',
            'sku' => 'BOI-001',
            'base_unit_id' => $this->unitId('PC'),
        ]);
        $variantId = $this->createVariant($tenantId, $productId, 'Grand', 'BOI-001-G');

        $past = Carbon::parse('2026-01-01 00:00:00');

        $this->addPrice($tenantId, $productId, [
            'price_minor' => 1000,
            'effective_at' => $past,
        ]);
        $this->addPrice($tenantId, $productId, [
            'establishment_id' => $establishmentId,
            'price_minor' => 1200,
            'effective_at' => $past,
        ]);
        $this->addPrice($tenantId, $productId, [
            'variant_id' => $variantId,
            'price_minor' => 1400,
            'effective_at' => $past,
        ]);
        $this->addPrice($tenantId, $productId, [
            'variant_id' => $variantId,
            'establishment_id' => $establishmentId,
            'price_minor' => 1600,
            'effective_at' => $past,
        ]);
        $this->addPrice($tenantId, $productId, [
            'price_minor' => 2000,
            'effective_at' => now()->addDay(),
        ]);

        /** @var PriceService $prices */
        $prices = app(PriceService::class);
        $price = fn (?int $resolvedVariant, ?int $resolvedEstablishment, ?Carbon $at = null): array => $prices->resolve(
            $tenantId,
            $productId,
            $resolvedVariant,
            $resolvedEstablishment,
            'XOF',
            $at,
        ) ?? [];

        $this->assertSame(1600, $price($variantId, $establishmentId)['price_minor']);
        $this->assertSame('variante / établissement', $price($variantId, $establishmentId)['scope_label']);
        $this->assertSame(1400, $price($variantId, null)['price_minor']);
        $this->assertSame(1200, $price(null, $establishmentId)['price_minor']);
        $this->assertSame(1000, $price(null, null)['price_minor']);
        $this->assertSame(1600, $price($variantId, $establishmentId, now())['price_minor']);
        $this->assertCount(5, $prices->history($tenantId, $productId));
    }

    public function test_prices_are_appended_and_audited_without_rewriting_history(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;

        $productId = $this->createProduct($tenantId, [
            'name' => 'Jus de banane',
            'slug' => 'jus-de-banane',
            'sku' => 'BOI-002',
            'base_unit_id' => $this->unitId('PC'),
        ]);
        $firstPriceId = $this->addPrice($tenantId, $productId, [
            'price_minor' => 800,
            'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);

        $this->actingAs($scenario['manager'])
            ->post('/catalog/prices', [
                'product_id' => $productId,
                'currency_code' => 'XOF',
                'price_minor' => 950,
                'effective_at' => '2026-02-01 00:00:00',
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertSame(800, DB::table('product_prices')->where('id', $firstPriceId)->value('price_minor'));
        $this->assertSame(950, DB::table('product_prices')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('price_minor', 950)
            ->value('price_minor'));

        $this->actingAs($scenario['manager'])
            ->post('/catalog/prices', [
                'product_id' => $productId,
                'currency_code' => 'XOF',
                'price_minor' => 990,
                'effective_at' => '2026-02-01 00:00:00',
            ])
            ->assertSessionHasErrors('price_scope_key');

        $this->assertSame(2, DB::table('product_prices')->where('product_id', $productId)->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'catalog.price_created')
            ->count());
    }

    public function test_product_variant_station_and_price_are_created_in_the_active_tenant_and_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $this->actingAs($scenario['manager'])
            ->post('/settings/stations', [
                'name' => 'Cuisine chaude',
                'code' => 'CUISINE',
                'kind' => 'kitchen',
                'is_active' => true,
            ])
            ->assertRedirect();

        $stationId = (int) DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('code', 'CUISINE')
            ->value('id');

        $this->actingAs($scenario['manager'])
            ->post('/catalog/products', [
                'category_id' => null,
                'base_unit_id' => $this->unitId('PC'),
                'name' => 'Poulet braisé',
                'slug' => 'poulet-braise',
                'sku' => 'PLAT-010',
                'is_service' => false,
                'track_stock' => true,
                'is_active' => true,
            ])
            ->assertRedirect();

        $productId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('sku', 'PLAT-010')->value('id');

        $this->actingAs($scenario['manager'])
            ->post('/catalog/variants', [
                'product_id' => $productId,
                'name' => 'Portion forte',
                'sku' => 'PLAT-010-F',
                'barcode' => 'PLAT010F',
            ])
            ->assertRedirect();

        $variantId = (int) DB::table('product_variants')->where('tenant_id', $tenantId)->where('sku', 'PLAT-010-F')->value('id');

        $this->actingAs($scenario['manager'])
            ->post("/catalog/products/{$productId}/stations", [
                'station_id' => $stationId,
                'is_primary' => true,
            ])
            ->assertRedirect();

        $this->actingAs($scenario['manager'])
            ->post('/catalog/prices', [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'currency_code' => 'XOF',
                'price_minor' => 3500,
                'cost_minor' => 1800,
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertSame(1, DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('id', $variantId)
            ->count());
        $this->assertSame(1, DB::table('product_stations')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('station_id', $stationId)
            ->count());
        $this->assertSame(3500, (app(PriceService::class)->resolve(
            $tenantId,
            $productId,
            $variantId,
            $establishmentId,
            'XOF',
        ) ?? [])['price_minor']);

        foreach (['catalog.product_created', 'catalog.variant_created', 'catalog.product_station_linked', 'catalog.price_created'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')
                ->where('tenant_id', $tenantId)
                ->where('action', $action)
                ->count());
        }
    }

    public function test_cashier_can_view_catalog_but_cannot_manage_it(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->get('/catalog')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Index')
                ->where('can.view', true)
                ->where('can.manage', false));

        $this->actingAs($scenario['cashier'])
            ->post('/catalog/categories', ['name' => 'Refusé', 'slug' => 'refuse'])
            ->assertStatus(403);

        $this->assertSame(0, DB::table('categories')->where('slug', 'refuse')->count());
    }

    public function test_an_old_sale_keeps_its_price_even_when_a_new_price_becomes_effective(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, [
            'name' => 'Attiéké',
            'slug' => 'attieke',
            'sku' => 'PLAT-020',
            'base_unit_id' => $this->unitId('PC'),
        ]);
        $oldPriceId = $this->addPrice($tenantId, $productId, [
            'price_minor' => 1000,
            'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        $this->addPrice($tenantId, $productId, [
            'price_minor' => 1300,
            'effective_at' => Carbon::parse('2026-03-01 00:00:00'),
        ]);

        $saleId = DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'VTE-2026-0001',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'subtotal_minor' => 1000,
            'total_minor' => 1000,
            'idempotency_key' => 'sale-test-0001',
            'created_by' => $scenario['manager']->id,
            'validated_at' => Carbon::parse('2026-02-01 12:00:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sale_items')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'product_id' => $productId,
            'product_name' => 'Attiéké',
            'quantity' => 1,
            'unit_price_minor' => 1000,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => 1000,
            'currency_code' => 'XOF',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1000, DB::table('product_prices')->where('id', $oldPriceId)->value('price_minor'));
        $this->assertSame(1000, DB::table('sale_items')->where('sale_id', $saleId)->value('unit_price_minor'));

        /** @var PriceService $prices */
        $prices = app(PriceService::class);

        $this->assertSame(1000, ($prices->resolve(
            $tenantId,
            $productId,
            null,
            null,
            'XOF',
            Carbon::parse('2026-02-01 12:00:00'),
        ) ?? [])['price_minor']);
        $this->assertSame(1300, ($prices->resolve($tenantId, $productId, null, null, 'XOF') ?? [])['price_minor']);
    }

    public function test_a_product_used_by_a_sale_cannot_be_archived(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, [
            'name' => 'Fufu',
            'slug' => 'fufu',
            'sku' => 'PLAT-030',
            'base_unit_id' => $this->unitId('PC'),
        ]);
        $saleId = DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'VTE-2026-0002',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'subtotal_minor' => 500,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => 500,
            'idempotency_key' => 'sale-test-0002',
            'created_by' => $scenario['manager']->id,
            'validated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'product_id' => $productId,
            'product_name' => 'Fufu',
            'quantity' => 1,
            'unit_price_minor' => 500,
            'total_minor' => 500,
            'currency_code' => 'XOF',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($scenario['manager'])
            ->delete("/catalog/products/{$productId}")
            ->assertSessionHasErrors('product');

        $this->assertNull(DB::table('products')->where('id', $productId)->value('deleted_at'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createCategory(int $tenantId, string $name, string $slug): int
    {
        return (int) DB::table('categories')->insertGetId([
            'tenant_id' => $tenantId,
            'parent_id' => null,
            'name' => $name,
            'slug' => $slug,
            'description' => null,
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createProduct(int $tenantId, array $attributes): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'category_id' => $attributes['category_id'] ?? null,
            'base_unit_id' => (int) $attributes['base_unit_id'],
            'name' => $attributes['name'],
            'slug' => $attributes['slug'],
            'sku' => $attributes['sku'] ?? null,
            'description' => null,
            'is_service' => (bool) ($attributes['is_service'] ?? false),
            'track_stock' => (bool) ($attributes['track_stock'] ?? true),
            'is_active' => (bool) ($attributes['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVariant(int $tenantId, int $productId, string $name, string $sku): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'name' => $name,
            'sku' => $sku,
            'barcode' => null,
            'attributes' => json_encode(['taille' => 'M'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function addPrice(int $tenantId, int $productId, array $attributes): int
    {
        $variantId = $attributes['variant_id'] ?? null;
        $establishmentId = $attributes['establishment_id'] ?? null;
        $effectiveAt = $attributes['effective_at'] ?? null;
        $currency = 'XOF';

        return (int) DB::table('product_prices')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'establishment_id' => $establishmentId,
            'currency_code' => $currency,
            'price_minor' => (int) $attributes['price_minor'],
            'cost_minor' => $attributes['cost_minor'] ?? null,
            'tax_rate_id' => null,
            'effective_at' => $effectiveAt,
            'is_active' => (bool) ($attributes['is_active'] ?? true),
            'price_scope_key' => CatalogKeys::priceScopeKey(
                $variantId === null ? null : (int) $variantId,
                $establishmentId === null ? null : (int) $establishmentId,
                $currency,
                $effectiveAt === null ? null : (string) $effectiveAt,
            ),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addStock(int $tenantId, int $establishmentId, int $productId, int $unitId, float $quantity, float $reserved = 0): void
    {
        DB::table('stock_levels')->insert([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $productId,
            'variant_id' => null,
            'unit_id' => $unitId,
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
