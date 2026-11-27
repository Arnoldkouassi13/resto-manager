<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Catalog\CatalogKeys;
use App\Support\Recipes\RecipeService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

class RecipeTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_manager_can_open_recipes_with_references(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $productId = $this->createProduct($tenantId, 'Gâteau', 'gateau', 'PLAT-040', $this->unitId('PC'));

        $this->createRecipe($tenantId, $productId, 'Gâteau', 'gateau-recette');

        $this->actingAs($scenario['manager'])
            ->get('/recipes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Recipes/Index')
                ->where('recipes.0.name', 'Gâteau')
                ->where('recipes.0.product_name', 'Gâteau')
                ->where('options.products.0.label', 'Gâteau')
                ->where('can.view', true)
                ->where('can.manage', true)
                ->where('context.currency_code', 'XOF')
                ->has('options.units')
                ->has('versions', 0)
                ->has('snapshots', 0));
    }

    public function test_recipe_slug_is_unique_within_tenant_and_cross_tenant_update_is_rejected(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $otherTenantId = (int) $scenario['otherTenant']->id;

        $productId = $this->createProduct($tenantId, 'Salade', 'salade', 'PLAT-041', $this->unitId('PC'));

        $this->actingAs($scenario['manager'])
            ->post('/recipes', [
                'product_id' => $productId,
                'name' => 'Salade verte',
                'slug' => 'salade-verte',
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->actingAs($scenario['manager'])
            ->post('/recipes', [
                'product_id' => $productId,
                'name' => 'Salade dupliquée',
                'slug' => 'salade-verte',
            ])
            ->assertSessionHasErrors('slug');

        $foreignProductId = $this->createProduct($otherTenantId, 'Salade externe', 'salade-externe', 'PLAT-041-E', $this->unitId('PC'));
        $foreignRecipeId = $this->createRecipe($otherTenantId, $foreignProductId, 'Salade externe', 'salade-externe');

        $this->actingAs($scenario['manager'])
            ->put('/recipes/'.$foreignRecipeId, [
                'product_id' => $productId,
                'name' => 'Modifiée depuis un autre tenant',
                'slug' => 'salade-verte',
            ])
            ->assertNotFound();

        $this->assertSame('Salade externe', DB::table('recipes')->where('id', $foreignRecipeId)->value('name'));
        $this->assertSame(1, DB::table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'recipe.created')
            ->count());
    }

    public function test_version_publication_creates_an_immutable_snapshot_and_is_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $managerId = (int) $scenario['manager']->id;

        $productId = $this->createProduct($tenantId, 'Gâteau', 'gateau-test', 'PLAT-042', $this->unitId('PC'));
        $flourId = $this->createProduct($tenantId, 'Farine', 'farine-test', 'ING-001', $this->unitId('KG'));
        $this->addPrice($tenantId, $flourId, 1000);

        $recipeId = $this->createRecipe($tenantId, $productId, 'Gâteau test', 'gateau-test-recette');

        $this->actingAs($scenario['manager'])
            ->post('/recipes/versions', [
                'recipe_id' => $recipeId,
                'yield_quantity' => 1,
                'yield_unit_id' => $this->unitId('PC'),
            ])
            ->assertRedirect();

        $versionId = (int) DB::table('recipe_versions')->where('recipe_id', $recipeId)->value('id');

        $this->actingAs($scenario['manager'])
            ->post('/recipes/ingredients', [
                'version_id' => $versionId,
                'product_id' => $flourId,
                'unit_id' => $this->unitId('G'),
                'quantity' => 500,
                'is_optional' => false,
            ])
            ->assertRedirect();

        $this->actingAs($scenario['manager'])
            ->post("/recipes/versions/{$versionId}/publish", [
                'effective_at' => now()->subDay()->toDateTimeString(),
            ])
            ->assertRedirect();

        $version = DB::table('recipe_versions')->where('id', $versionId)->first();
        $snapshot = DB::table('recipe_snapshots')->where('recipe_version_id', $versionId)->first();

        $this->assertSame(1, (int) $version->is_active);
        $this->assertSame(500, (int) $version->cost_minor);
        $this->assertNotNull($snapshot);
        $this->assertSame(64, strlen((string) $snapshot->ingredients_hash));
        $this->assertSame(500.0, (float) (json_decode((string) $snapshot->ingredients, true, 512, JSON_THROW_ON_ERROR)[0]['quantity']));
        $this->assertSame($managerId, (int) $snapshot->created_by);

        foreach (['recipe.version_created', 'recipe.ingredient_created', 'recipe.version_published'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')
                ->where('tenant_id', $tenantId)
                ->where('action', $action)
                ->count(), $action);
        }

        $this->actingAs($scenario['manager'])
            ->post('/recipes/ingredients', [
                'version_id' => $versionId,
                'product_id' => $productId,
                'unit_id' => $this->unitId('PC'),
                'quantity' => 1,
            ])
            ->assertSessionHasErrors('version_id');

        $this->actingAs($scenario['manager'])
            ->post("/recipes/versions/{$versionId}/publish", [
                'effective_at' => now()->toDateTimeString(),
            ])
            ->assertSessionHasErrors('version');

        $this->assertSame(1, DB::table('recipe_items')->where('recipe_version_id', $versionId)->count());
        $this->assertSame($snapshot->ingredients_hash, DB::table('recipe_snapshots')->where('id', $snapshot->id)->value('ingredients_hash'));
    }

    public function test_new_version_does_not_rewrite_a_sale_snapshot(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;
        $establishmentId = (int) $scenario['plateau']->id;

        $productId = $this->createProduct($tenantId, 'Gâteau', 'gateau-historique', 'PLAT-043', $this->unitId('PC'));
        $flourId = $this->createProduct($tenantId, 'Farine', 'farine-historique', 'ING-002', $this->unitId('KG'));
        $this->addPrice($tenantId, $flourId, 1000);

        $recipeId = $this->createRecipe($tenantId, $productId, 'Gâteau historique', 'gateau-historique-recette');

        $firstVersionId = $this->createVersion(
            $tenantId,
            $recipeId,
            1,
            (int) $scenario['manager']->id,
            1,
            $this->unitId('PC'),
            Carbon::parse('2026-01-01 00:00:00'),
            false,
        );
        $this->addIngredient($tenantId, $firstVersionId, $flourId, $this->unitId('G'), 500);

        /** @var RecipeService $recipes */
        $recipes = app(RecipeService::class);
        $firstSnapshot = $recipes->publishVersion(
            $tenantId,
            $firstVersionId,
            Carbon::parse('2026-01-01 00:00:00'),
            'XOF',
            (int) $scenario['manager']->id,
        );

        $saleId = DB::table('sales')->insertGetId([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'number' => 'VTE-RECETTE-0001',
            'status' => 'validated',
            'currency_code' => 'XOF',
            'subtotal_minor' => 2000,
            'tax_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => 2000,
            'idempotency_key' => 'sale-recette-0001',
            'created_by' => $scenario['manager']->id,
            'validated_at' => Carbon::parse('2026-02-01 12:00:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'tenant_id' => $tenantId,
            'sale_id' => $saleId,
            'product_id' => $productId,
            'recipe_version_id' => $firstVersionId,
            'recipe_snapshot_id' => $firstSnapshot['id'],
            'product_name' => 'Gâteau historique',
            'quantity' => 1,
            'unit_price_minor' => 2000,
            'total_minor' => 2000,
            'currency_code' => 'XOF',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $secondVersionId = $this->createVersion(
            $tenantId,
            $recipeId,
            2,
            (int) $scenario['manager']->id,
            1,
            $this->unitId('PC'),
        );
        $this->addIngredient($tenantId, $secondVersionId, $flourId, $this->unitId('G'), 800);
        $secondSnapshot = $recipes->publishVersion(
            $tenantId,
            $secondVersionId,
            now(),
            'XOF',
            (int) $scenario['manager']->id,
        );

        $this->assertSame(0, (int) DB::table('recipe_versions')->where('id', $firstVersionId)->value('is_active'));
        $this->assertSame(1, (int) DB::table('recipe_versions')->where('id', $secondVersionId)->value('is_active'));
        $this->assertNotSame($firstSnapshot['ingredients_hash'], $secondSnapshot['ingredients_hash']);
        $this->assertSame($firstSnapshot['ingredients_hash'], DB::table('recipe_snapshots')
            ->where('id', $firstSnapshot['id'])
            ->value('ingredients_hash'));
        $this->assertSame(500.0, (float) (json_decode((string) DB::table('recipe_snapshots')
            ->where('id', $firstSnapshot['id'])
            ->value('ingredients'), true, 512, JSON_THROW_ON_ERROR)[0]['quantity']));
        $this->assertSame($firstSnapshot['id'], (int) DB::table('sale_items')->where('sale_id', $saleId)->value('recipe_snapshot_id'));
        $this->assertSame(2000, (int) DB::table('sale_items')->where('sale_id', $saleId)->value('unit_price_minor'));
    }

    public function test_recipe_cost_uses_unit_conversion_and_ignores_optional_items(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $tenantId = (int) $scenario['tenant']->id;

        $productId = $this->createProduct($tenantId, 'Lait chocolat', 'lait-chocolat', 'BOI-010', $this->unitId('PC'));
        $milkId = $this->createProduct($tenantId, 'Lait', 'lait-ingredient', 'ING-010', $this->unitId('L'));
        $vanillaId = $this->createProduct($tenantId, 'Vanille', 'vanille-ingredient', 'ING-011', $this->unitId('PC'));

        $this->addPrice($tenantId, $milkId, 1000);
        $this->addPrice($tenantId, $vanillaId, 5000);

        $recipeId = $this->createRecipe($tenantId, $productId, 'Lait chocolat', 'lait-chocolat-recette');
        $versionId = $this->createVersion($tenantId, $recipeId, 1, (int) $scenario['manager']->id, 2, $this->unitId('PC'));
        $this->addIngredient($tenantId, $versionId, $milkId, $this->unitId('ML'), 500);
        $this->addIngredient($tenantId, $versionId, $vanillaId, $this->unitId('PC'), 1, true);

        /** @var RecipeService $recipes */
        $recipes = app(RecipeService::class);
        $version = DB::table('recipe_versions')->where('id', $versionId)->first();

        $this->assertSame(250, $recipes->computeCost($tenantId, $version, now(), 'XOF'));
    }

    public function test_cashier_cannot_manage_recipes_and_foreign_version_cannot_be_edited(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->actingAs($scenario['cashier'])
            ->get('/recipes')
            ->assertStatus(403);

        $this->actingAs($scenario['cashier'])
            ->post('/recipes', ['product_id' => 1, 'name' => 'Refus', 'slug' => 'refus'])
            ->assertStatus(403);

        $otherTenantId = (int) $scenario['otherTenant']->id;
        $foreignProductId = $this->createProduct($otherTenantId, 'Produit externe', 'produit-externe', 'EXT-001', $this->unitId('PC'));
        $foreignRecipeId = $this->createRecipe($otherTenantId, $foreignProductId, 'Recette externe', 'recette-externe');
        $foreignVersionId = $this->createVersion(
            $otherTenantId,
            $foreignRecipeId,
            1,
            (int) $scenario['owner']->id,
            1,
            $this->unitId('PC'),
        );

        $this->actingAs($scenario['manager'])
            ->post('/recipes/ingredients', [
                'version_id' => $foreignVersionId,
                'product_id' => $foreignProductId,
                'unit_id' => $this->unitId('PC'),
                'quantity' => 1,
            ])
            ->assertSessionHasErrors('version_id');

        $this->assertSame(0, DB::table('recipe_items')
            ->where('tenant_id', (int) $scenario['tenant']->id)
            ->count());
    }

    private function createProduct(int $tenantId, string $name, string $slug, string $sku, int $unitId): int
    {
        return (int) DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'category_id' => null,
            'base_unit_id' => $unitId,
            'name' => $name,
            'slug' => $slug,
            'sku' => $sku,
            'description' => null,
            'is_service' => false,
            'track_stock' => true,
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
        int $createdBy,
        float $yieldQuantity,
        int $yieldUnitId,
        ?Carbon $effectiveAt = null,
        bool $isActive = false,
    ): int {
        return (int) DB::table('recipe_versions')->insertGetId([
            'tenant_id' => $tenantId,
            'recipe_id' => $recipeId,
            'version' => $version,
            'yield_quantity' => $yieldQuantity,
            'yield_unit_id' => $yieldUnitId,
            'cost_minor' => null,
            'effective_at' => $effectiveAt,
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
    ): int {
        return (int) DB::table('recipe_items')->insertGetId([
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

    private function addPrice(int $tenantId, int $productId, int $priceMinor): void
    {
        DB::table('product_prices')->insert([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'variant_id' => null,
            'establishment_id' => null,
            'currency_code' => 'XOF',
            'price_minor' => $priceMinor,
            'cost_minor' => null,
            'tax_rate_id' => null,
            'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
            'is_active' => true,
            'price_scope_key' => CatalogKeys::priceScopeKey(null, null, 'XOF', '2026-01-01 00:00:00'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }
}
