<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ProductUnavailableException;
use App\Support\Catalog\AvailabilityService;
use App\Support\Catalog\CatalogKeys;
use App\Support\Recipes\RecipeService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class AvailabilityTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_direct_stock_accounts_for_reserved_quantity(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, 'Attiéké', 'attieke-dispo', $this->unitId('PC'));
        $this->addStock($tenantId, $establishmentId, $productId, $this->unitId('PC'), 5, 2);

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $enough = $availability->resolve($tenantId, $establishmentId, $productId, null, 3);
        $this->assertTrue($enough['is_available']);
        $this->assertTrue($enough['is_orderable']);
        $this->assertSame('stock', $enough['source']);
        $this->assertSame(3.0, $enough['details']['available']);
        $this->assertSame(3.0, $enough['details']['required']);

        $tooMuch = $availability->resolve($tenantId, $establishmentId, $productId, null, 4);
        $this->assertFalse($tooMuch['is_available']);
        $this->assertFalse($tooMuch['is_orderable']);
        $this->assertSame('stock', $tooMuch['source']);
        $this->assertStringContainsString('Stock insuffisant', (string) $tooMuch['reason']);
        $this->assertSame(4.0, $tooMuch['checked_quantity']);
    }

    public function test_assert_orderable_throws_with_business_context(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, 'Fufu', 'fufu-dispo', $this->unitId('PC'));
        $this->addStock($tenantId, $establishmentId, $productId, $this->unitId('PC'), 2, 1);

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $availability->assertOrderable($tenantId, $establishmentId, $productId, null, 1);

        try {
            $availability->assertOrderable($tenantId, $establishmentId, $productId, null, 2, ['order_line' => 7]);
            $this->fail('Une ligne indisponible doit lever ProductUnavailableException.');
        } catch (ProductUnavailableException $exception) {
            $this->assertStringContainsString('Stock insuffisant', $exception->getMessage());
            $this->assertSame(7, $exception->context['order_line']);
            $this->assertSame($tenantId, $exception->context['tenant_id']);
            $this->assertSame($establishmentId, $exception->context['establishment_id']);
            $this->assertSame($productId, $exception->context['product_id']);
        }
    }

    public function test_active_recipe_checks_ingredients_with_unit_conversion_and_skips_optional_items(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $cakeId = $this->createProduct($tenantId, 'Gâteau', 'gateau-dispo', $this->unitId('PC'));
        $flourId = $this->createProduct($tenantId, 'Farine', 'farine-dispo', $this->unitId('KG'));
        $vanillaId = $this->createProduct($tenantId, 'Vanille', 'vanille-dispo', $this->unitId('PC'));

        $recipeId = $this->createRecipe($tenantId, $cakeId, 'Gâteau recette', 'gateau-dispo-recette');
        $versionId = $this->createVersion($tenantId, $recipeId, 1, $this->unitId('PC'), (int) $scenario['manager']->id);
        $this->addIngredient($tenantId, $versionId, $flourId, $this->unitId('G'), 500);
        $this->addIngredient($tenantId, $versionId, $vanillaId, $this->unitId('PC'), 1, true);

        $this->addStock($tenantId, $establishmentId, $flourId, $this->unitId('KG'), 1);

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $oneCake = $availability->resolve($tenantId, $establishmentId, $cakeId, null, 1);
        $this->assertTrue($oneCake['is_available']);
        $this->assertSame('recipe', $oneCake['source']);
        $this->assertSame($versionId, $oneCake['recipe_version_id']);
        $this->assertCount(1, $oneCake['details']['ingredients']);
        $this->assertSame(1000.0, $oneCake['details']['ingredients'][0]['available']);
        $this->assertSame(500.0, $oneCake['details']['ingredients'][0]['required']);
        $this->assertTrue($oneCake['details']['ingredients'][0]['is_sufficient']);

        $threeCakes = $availability->resolve($tenantId, $establishmentId, $cakeId, null, 3);
        $this->assertFalse($threeCakes['is_available']);
        $this->assertSame('recipe', $threeCakes['source']);
        $this->assertStringContainsString('Farine', (string) $threeCakes['reason']);
        $this->assertSame(1500.0, $threeCakes['details']['ingredients'][0]['required']);
    }

    public function test_manager_override_precedes_recipe_and_stock_with_variant_priority(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $otherEstablishmentId = (int) $scenario['cocody']->id;

        $productId = $this->createProduct($tenantId, 'Pizza', 'pizza-dispo', $this->unitId('PC'));
        $variantId = $this->createVariant($tenantId, $productId, 'Famille', 'PIZZA-F');

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $globalOverride = $this->addOverride($tenantId, $productId, true, 'Fournisseur exceptionnel');
        $forced = $availability->resolve($tenantId, $establishmentId, $productId);
        $this->assertTrue($forced['is_available']);
        $this->assertSame('manual', $forced['source']);
        $this->assertSame($globalOverride, $forced['override_id']);

        $this->addStock($tenantId, $establishmentId, $productId, $this->unitId('PC'), 0);
        $this->assertSame('manual', $availability->resolve($tenantId, $establishmentId, $productId)['source']);

        $this->addOverride($tenantId, $productId, false, 'Arrêt de vente Plateau', null, $establishmentId);
        $blocked = $availability->resolve($tenantId, $establishmentId, $productId);
        $this->assertFalse($blocked['is_available']);
        $this->assertSame('Arrêt de vente Plateau', $blocked['override_reason']);
        $this->assertSame('manual', $availability->resolve($tenantId, $otherEstablishmentId, $productId)['source']);

        $this->addOverride($tenantId, $productId, true, 'Variante famille autorisée', $variantId, $establishmentId);
        $variantResult = $availability->resolve($tenantId, $establishmentId, $productId, $variantId);
        $this->assertTrue($variantResult['is_available']);
        $this->assertSame('Variante famille autorisée', $variantResult['override_reason']);
        $this->assertFalse($availability->resolve($tenantId, $establishmentId, $productId)['is_available']);
    }

    public function test_override_validity_window_is_honoured(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, 'Glace', 'glace-dispo', $this->unitId('PC'));

        $this->addOverride(
            $tenantId,
            $productId,
            false,
            'Panne congélateur',
            null,
            null,
            now()->addDay(),
            now()->addDays(2),
        );

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $this->assertSame('stock', $availability->resolve($tenantId, $establishmentId, $productId)['source']);
        $this->assertFalse($availability->resolve(
            $tenantId,
            $establishmentId,
            $productId,
            null,
            1,
            now()->addDays(3),
        )['is_available']);
        $this->assertSame('stock', $availability->resolve(
            $tenantId,
            $establishmentId,
            $productId,
            null,
            1,
            now()->addDays(4),
        )['source']);
    }

    public function test_service_untracked_inactive_and_deleted_products_are_resolved(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $serviceId = $this->createProduct($tenantId, 'Massage', 'massage-dispo', $this->unitId('H'), true, false);
        $untrackedId = $this->createProduct($tenantId, 'Cadeau', 'cadeau-dispo', $this->unitId('PC'), false, false);
        $inactiveId = $this->createProduct($tenantId, 'Ancien plat', 'ancien-plat-dispo', $this->unitId('PC'), false, true, false);
        $deletedId = $this->createProduct($tenantId, 'Produit supprimé', 'produit-supprime-dispo', $this->unitId('PC'));
        DB::table('products')->where('id', $deletedId)->update(['deleted_at' => now()]);

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $service = $availability->resolve($tenantId, $establishmentId, $serviceId);
        $this->assertTrue($service['is_available']);
        $this->assertSame('service', $service['source']);

        $untracked = $availability->resolve($tenantId, $establishmentId, $untrackedId);
        $this->assertTrue($untracked['is_available']);
        $this->assertSame('untracked', $untracked['source']);

        $inactive = $availability->resolve($tenantId, $establishmentId, $inactiveId);
        $this->assertFalse($inactive['is_available']);
        $this->assertSame('product', $inactive['source']);
        $this->assertSame('Produit désactivé.', $inactive['reason']);

        $deleted = $availability->resolve($tenantId, $establishmentId, $deletedId);
        $this->assertFalse($deleted['is_available']);
        $this->assertSame('Produit introuvable.', $deleted['reason']);
    }

    public function test_availability_uses_only_the_current_tenant_and_establishment(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $plateauId = (int) $scenario['plateau']->id;
        $cocodyId = (int) $scenario['cocody']->id;
        $otherTenantId = (int) $scenario['otherTenant']->id;

        $productId = $this->createProduct($tenantId, 'Boisson', 'boisson-dispo', $this->unitId('PC'));
        $foreignProductId = $this->createProduct($otherTenantId, 'Boisson externe', 'boisson-externe-dispo', $this->unitId('PC'));

        $this->addStock($tenantId, $cocodyId, $productId, $this->unitId('PC'), 4);
        $this->addStock($otherTenantId, (int) $scenario['otherEstablishment']->id, $foreignProductId, $this->unitId('PC'), 10);

        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $this->assertFalse($availability->resolve($tenantId, $plateauId, $productId)['is_available']);
        $this->assertTrue($availability->resolve($tenantId, $cocodyId, $productId)['is_available']);
        $foreign = $availability->resolve($tenantId, $plateauId, $foreignProductId);
        $this->assertFalse($foreign['is_available']);
        $this->assertSame('Produit introuvable.', $foreign['reason']);
    }

    public function test_manager_can_create_and_delete_an_audited_override_without_cross_tenant_access(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;
        $otherTenantId = (int) $scenario['otherTenant']->id;

        $productId = $this->createProduct($tenantId, 'Plat du jour', 'plat-du-jour-dispo', $this->unitId('PC'));
        $foreignProductId = $this->createProduct($otherTenantId, 'Plat externe', 'plat-externe-dispo', $this->unitId('PC'));
        $foreignOverrideId = $this->addOverride($otherTenantId, $foreignProductId, true, 'Dérogation externe');

        $this->actingAs($scenario['manager'])
            ->post('/catalog/overrides', [
                'product_id' => $productId,
                'establishment_id' => $establishmentId,
                'is_available' => 0,
                'reason' => 'Ingrédient indisponible aujourd’hui',
                'valid_from' => now()->subHour()->toDateTimeString(),
            ])
            ->assertRedirect();

        $override = DB::table('product_availability_overrides')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->first();

        $this->assertNotNull($override);
        $this->assertSame(
            CatalogKeys::availabilityScopeKey(null, $establishmentId),
            $override->scope_key,
        );
        $this->assertSame(0, (int) $override->is_available);
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'catalog.availability_override')
            ->count());

        $this->actingAs($scenario['manager'])
            ->delete("/catalog/overrides/{$foreignOverrideId}")
            ->assertNotFound();

        $this->assertNotNull(DB::table('product_availability_overrides')->where('id', $foreignOverrideId)->first());

        $this->actingAs($scenario['manager'])
            ->delete("/catalog/overrides/{$override->id}")
            ->assertRedirect();

        $this->assertNull(DB::table('product_availability_overrides')->where('id', $override->id)->first());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'catalog.availability_override_removed')
            ->count());
    }

    public function test_recipe_service_reuses_the_same_active_version_for_availability_and_cost(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $productId = $this->createProduct($tenantId, 'Sandwich', 'sandwich-dispo', $this->unitId('PC'));
        $breadId = $this->createProduct($tenantId, 'Pain', 'pain-dispo', $this->unitId('PC'));

        $recipeId = $this->createRecipe($tenantId, $productId, 'Sandwich recette', 'sandwich-dispo-recette');
        $versionId = $this->createVersion($tenantId, $recipeId, 1, $this->unitId('PC'), (int) $scenario['manager']->id, false);
        $this->addIngredient($tenantId, $versionId, $breadId, $this->unitId('PC'), 2);

        /** @var RecipeService $recipes */
        $recipes = app(RecipeService::class);
        /** @var AvailabilityService $availability */
        $availability = app(AvailabilityService::class);

        $this->assertNull($recipes->activeVersion($tenantId, $productId));

        DB::table('recipe_versions')->where('id', $versionId)->update([
            'is_active' => true,
            'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);

        $this->assertSame($versionId, (int) $recipes->activeVersion($tenantId, $productId)?->id);
        $this->assertSame(
            $versionId,
            $availability->resolve($tenantId, (int) $scenario['plateau']->id, $productId)['recipe_version_id'],
        );
    }

    private function createProduct(
        int $tenantId,
        string $name,
        string $slug,
        int $baseUnitId,
        bool $isService = false,
        bool $trackStock = true,
        bool $isActive = true,
    ): int {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'category_id' => null,
            'base_unit_id' => $baseUnitId,
            'name' => $name,
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'description' => null,
            'is_service' => $isService,
            'track_stock' => $trackStock,
            'is_active' => $isActive,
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
            'attributes' => json_encode(['taille' => 'F'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createRecipe(int $tenantId, int $productId, string $name, string $slug): int
    {
        return (int) DB::table('recipes')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'name' => $name,
            'slug' => $slug,
            'description' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVersion(
        int $tenantId,
        int $recipeId,
        int $version,
        int $yieldUnitId,
        int $createdBy,
        bool $isActive = true,
    ): int {
        return (int) DB::table('recipe_versions')->insertGetId([
            'tenant_id' => $tenantId,
            'recipe_id' => $recipeId,
            'version' => $version,
            'yield_quantity' => 1,
            'yield_unit_id' => $yieldUnitId,
            'cost_minor' => null,
            'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
            'is_active' => $isActive,
            'created_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addIngredient(
        int $tenantId,
        int $versionId,
        int $productId,
        int $unitId,
        float $quantity,
        bool $isOptional = false,
    ): void {
        DB::table('recipe_items')->insert([
            'tenant_id' => $tenantId,
            'recipe_version_id' => $versionId,
            'product_id' => $productId,
            'unit_id' => $unitId,
            'quantity' => $quantity,
            'is_optional' => $isOptional,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addStock(
        int $tenantId,
        int $establishmentId,
        int $productId,
        int $unitId,
        float $quantity,
        float $reserved = 0,
    ): void {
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

    private function addOverride(
        int $tenantId,
        int $productId,
        bool $isAvailable,
        string $reason,
        ?int $variantId = null,
        ?int $establishmentId = null,
        ?Carbon $validFrom = null,
        ?Carbon $validUntil = null,
    ): int {
        return (int) DB::table('product_availability_overrides')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'establishment_id' => $establishmentId,
            'is_available' => $isAvailable,
            'reason' => $reason,
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'scope_key' => CatalogKeys::availabilityScopeKey($variantId, $establishmentId),
            'created_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
