<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit\AuditLogger;
use App\Support\Recipes\RecipeService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class RecipeController extends Controller
{
    public function __construct(
        private readonly RecipeService $recipes,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, TenantContext $context): Response
    {
        $tenantId = $context->requireTenantId();
        $establishment = $context->requireEstablishment();

        $recipes = DB::table('recipes')
            ->join('products', function ($join): void {
                $join->on('products.id', '=', 'recipes.product_id')
                    ->on('products.tenant_id', '=', 'recipes.tenant_id');
            })
            ->where('recipes.tenant_id', $tenantId)
            ->whereNull('products.deleted_at')
            ->orderBy('recipes.name')
            ->get([
                'recipes.id',
                'recipes.product_id',
                'recipes.name',
                'recipes.slug',
                'recipes.description',
                'recipes.is_active',
                'products.name as product_name',
            ])
            ->map(fn ($recipe) => [
                'id' => (int) $recipe->id,
                'product_id' => (int) $recipe->product_id,
                'product_name' => $recipe->product_name,
                'name' => $recipe->name,
                'slug' => $recipe->slug,
                'description' => $recipe->description,
                'is_active' => (bool) $recipe->is_active,
            ])
            ->all();

        $versions = DB::table('recipe_versions')
            ->join('recipes', 'recipes.id', '=', 'recipe_versions.recipe_id')
            ->join('units', 'units.id', '=', 'recipe_versions.yield_unit_id')
            ->where('recipe_versions.tenant_id', $tenantId)
            ->orderByDesc('recipe_versions.id')
            ->get([
                'recipe_versions.id',
                'recipe_versions.recipe_id',
                'recipe_versions.version',
                'recipe_versions.yield_quantity',
                'recipe_versions.cost_minor',
                'recipe_versions.effective_at',
                'recipe_versions.is_active',
                'recipes.name as recipe_name',
                'units.code as yield_unit_code',
            ])
            ->map(fn ($version) => [
                'id' => (int) $version->id,
                'recipe_id' => (int) $version->recipe_id,
                'recipe_name' => $version->recipe_name,
                'version' => (int) $version->version,
                'yield_quantity' => (float) $version->yield_quantity,
                'yield_unit_code' => $version->yield_unit_code,
                'cost_minor' => $version->cost_minor === null ? null : (int) $version->cost_minor,
                'effective_at' => $version->effective_at,
                'is_active' => (bool) $version->is_active,
                'is_locked' => DB::table('recipe_snapshots')
                    ->where('tenant_id', $tenantId)
                    ->where('recipe_version_id', $version->id)
                    ->exists(),
            ])
            ->all();

        $items = DB::table('recipe_items')
            ->join('recipe_versions', 'recipe_versions.id', '=', 'recipe_items.recipe_version_id')
            ->join('products', 'products.id', '=', 'recipe_items.product_id')
            ->join('units', 'units.id', '=', 'recipe_items.unit_id')
            ->where('recipe_items.tenant_id', $tenantId)
            ->orderBy('recipe_items.id')
            ->get([
                'recipe_items.id',
                'recipe_items.recipe_version_id',
                'recipe_items.product_id',
                'recipe_items.quantity',
                'recipe_items.is_optional',
                'recipe_versions.version',
                'products.name as product_name',
                'units.code as unit_code',
            ])
            ->map(fn ($item) => [
                'id' => (int) $item->id,
                'version_id' => (int) $item->recipe_version_id,
                'version_number' => (int) $item->version,
                'product_id' => (int) $item->product_id,
                'product_name' => $item->product_name,
                'unit_code' => $item->unit_code,
                'quantity' => (float) $item->quantity,
                'is_optional' => (bool) $item->is_optional,
            ])
            ->all();

        $productOptions = DB::table('products')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($product) => [
                'value' => (string) $product->id,
                'label' => $product->name,
            ])
            ->all();

        return Inertia::render('Recipes/Index', [
            'recipes' => $recipes,
            'versions' => $versions,
            'items' => $items,
            'snapshots' => $this->recipes->allSnapshots($tenantId),
            'options' => [
                'products' => $productOptions,
                'units' => DB::table('units')->where('is_active', true)->orderBy('code')
                    ->get(['id', 'code', 'name'])
                    ->map(fn ($unit) => [
                        'value' => (string) $unit->id,
                        'label' => $unit->code.' — '.$unit->name,
                    ])
                    ->all(),
            ],
            'can' => [
                'view' => $request->user()->hasPermission('recipes.view'),
                'manage' => $request->user()->hasPermission('recipes.manage'),
            ],
            'context' => [
                'tenant_name' => $context->requireTenant()->name,
                'establishment_name' => $establishment->name,
                'currency_code' => $establishment->effectiveCurrency(),
            ],
        ]);
    }

    public function storeRecipe(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $this->validateRecipe($request, $tenantId);

        $id = DB::table('recipes')->insertGetId([
            'tenant_id' => $tenantId,
            'product_id' => (int) $data['product_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'recette'),
            'description' => $data['description'],
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('recipe.created', null, [], $data, [
            'tenant_id' => $tenantId,
            'recipe_id' => $id,
        ], 'Recette créée.');

        return back()->with('success', 'Recette créée.');
    }

    public function updateRecipe(Request $request, TenantContext $context, int $recipe): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('recipes', $tenantId, $recipe);

        if ($existing === null) {
            abort(404);
        }

        $data = $this->validateRecipe($request, $tenantId, $recipe);
        $newValues = [
            'product_id' => (int) $data['product_id'],
            'name' => $data['name'],
            'slug' => $this->slug($data['slug'], $data['name'], 'recette'),
            'description' => $data['description'],
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];

        DB::table('recipes')->where('id', $recipe)->where('tenant_id', $tenantId)
            ->update($newValues + ['updated_at' => now()]);

        $this->audit->log('recipe.updated', null, (array) $existing, $newValues, [
            'tenant_id' => $tenantId,
            'recipe_id' => $recipe,
        ], 'Recette mise à jour.');

        return back()->with('success', 'Recette mise à jour.');
    }

    public function destroyRecipe(TenantContext $context, int $recipe): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('recipes', $tenantId, $recipe);

        if ($existing === null) {
            abort(404);
        }

        $used = DB::table('recipe_versions')->where('tenant_id', $tenantId)->where('recipe_id', $recipe)->exists();

        if ($used) {
            throw ValidationException::withMessages([
                'recipe' => 'Cette recette possède des versions et ne peut pas être supprimée.',
            ]);
        }

        DB::table('recipes')->where('id', $recipe)->where('tenant_id', $tenantId)->delete();

        $this->audit->log('recipe.deleted', null, (array) $existing, [], [
            'tenant_id' => $tenantId,
            'recipe_id' => $recipe,
        ], 'Recette supprimée.');

        return back()->with('success', 'Recette supprimée.');
    }

    public function storeVersion(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $request->validate([
            'recipe_id' => [Rule::exists('recipes', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'yield_quantity' => ['required', 'numeric', 'min:0.001'],
            'yield_unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'effective_at' => ['nullable', 'date'],
        ]);

        $recipe = $this->findTenantRow('recipes', $tenantId, (int) $data['recipe_id']);

        if ($recipe === null) {
            abort(404);
        }

        $version = $this->recipes->nextVersion($tenantId, (int) $data['recipe_id']);
        $id = DB::table('recipe_versions')->insertGetId([
            'tenant_id' => $tenantId,
            'recipe_id' => (int) $data['recipe_id'],
            'version' => $version,
            'yield_quantity' => $data['yield_quantity'],
            'yield_unit_id' => (int) $data['yield_unit_id'],
            'cost_minor' => null,
            'effective_at' => ($data['effective_at'] ?? null) === null
                ? null
                : Carbon::parse($data['effective_at'])->toDateTimeString(),
            'is_active' => false,
            'created_by' => $request->user()->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('recipe.version_created', null, [], $data + ['version' => $version], [
            'tenant_id' => $tenantId,
            'recipe_id' => (int) $data['recipe_id'],
            'version_id' => $id,
        ], 'Nouvelle version de recette créée.');

        return back()->with('success', 'Version '.$version.' créée. Ajoutez les ingrédients puis publiez-la.');
    }

    public function publishVersion(Request $request, TenantContext $context, int $version): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('recipe_versions', $tenantId, $version);

        if ($existing === null) {
            abort(404);
        }

        if ((bool) $existing->is_active || DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $version)
            ->exists()) {
            throw ValidationException::withMessages([
                'version' => 'Cette version est déjà publiée et son instantané est immuable.',
            ]);
        }

        $data = $request->validate([
            'effective_at' => ['required', 'date'],
        ]);

        $snapshot = $this->recipes->publishVersion(
            $tenantId,
            $version,
            Carbon::parse($data['effective_at']),
            $context->requireEstablishment()->effectiveCurrency(),
            $request->user()->getKey(),
        );

        $this->audit->log('recipe.version_published', null, (array) $existing, [
            'effective_at' => $data['effective_at'],
            'snapshot_id' => $snapshot['id'],
        ], [
            'tenant_id' => $tenantId,
            'version_id' => $version,
            'snapshot_hash' => $snapshot['ingredients_hash'],
        ], 'Version de recette publiée et instantanée.');

        return back()->with('success', 'Version publiée. L’instantané des ingrédients est figé.');
    }

    public function storeIngredient(Request $request, TenantContext $context): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $data = $request->validate([
            'version_id' => [Rule::exists('recipe_versions', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'unit_id' => [Rule::exists('units', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'is_optional' => ['boolean'],
        ]);

        $this->assertVersionEditable($tenantId, (int) $data['version_id']);

        $duplicate = DB::table('recipe_items')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $data['version_id'])
            ->where('product_id', $data['product_id'])
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'product_id' => 'Cet ingrédient est déjà présent dans cette version.',
            ]);
        }

        $id = DB::table('recipe_items')->insertGetId([
            'tenant_id' => $tenantId,
            'recipe_version_id' => (int) $data['version_id'],
            'product_id' => (int) $data['product_id'],
            'unit_id' => (int) $data['unit_id'],
            'quantity' => $data['quantity'],
            'is_optional' => (bool) ($data['is_optional'] ?? false),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->log('recipe.ingredient_created', null, [], $data, [
            'tenant_id' => $tenantId,
            'recipe_id' => (int) $data['version_id'],
            'ingredient_id' => $id,
        ], 'Ingrédient ajouté à une version de recette.');

        return back()->with('success', 'Ingrédient ajouté.');
    }

    public function destroyIngredient(TenantContext $context, int $ingredient): RedirectResponse
    {
        $tenantId = $context->requireTenantId();
        $existing = $this->findTenantRow('recipe_items', $tenantId, $ingredient);

        if ($existing === null) {
            abort(404);
        }

        $this->assertVersionEditable($tenantId, (int) $existing->recipe_version_id);

        DB::table('recipe_items')->where('id', $ingredient)->where('tenant_id', $tenantId)->delete();

        $this->audit->log('recipe.ingredient_deleted', null, (array) $existing, [], [
            'tenant_id' => $tenantId,
            'ingredient_id' => $ingredient,
        ], 'Ingrédient retiré d’une version de recette.');

        return back()->with('success', 'Ingrédient retiré.');
    }

    private function assertVersionEditable(int $tenantId, int $versionId): void
    {
        $version = $this->findTenantRow('recipe_versions', $tenantId, $versionId);

        if ($version === null) {
            abort(404);
        }

        $locked = (bool) $version->is_active || DB::table('recipe_snapshots')
            ->where('tenant_id', $tenantId)
            ->where('recipe_version_id', $versionId)
            ->exists();

        if ($locked) {
            throw ValidationException::withMessages([
                'version_id' => 'Cette version est publiée : créez une nouvelle version pour modifier les ingrédients.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRecipe(Request $request, int $tenantId, ?int $ignore = null): array
    {
        $slugRule = Rule::unique('recipes', 'slug')->where(fn ($query) => $query->where('tenant_id', $tenantId));

        if ($ignore !== null) {
            $slugRule->ignore($ignore);
        }

        $data = $request->validate([
            'product_id' => [Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9-]+$/', $slugRule],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ]);

        $data['slug'] = $data['slug'] ?? null;
        $data['description'] = $data['description'] ?? null;

        return $data;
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
