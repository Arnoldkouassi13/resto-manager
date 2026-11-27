<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { BookOpen, Check, History, Layers3, Plus, Trash2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string; label: string };

interface RecipeRow {
    id: number;
    product_id: number;
    product_name: string;
    name: string;
    slug: string;
    description: string | null;
    is_active: boolean;
}

interface VersionRow {
    id: number;
    recipe_id: number;
    recipe_name: string;
    version: number;
    yield_quantity: number;
    yield_unit_code: string;
    cost_minor: number | null;
    effective_at: string | null;
    is_active: boolean;
    is_locked: boolean;
}

interface IngredientRow {
    id: number;
    version_id: number;
    version_number: number;
    product_name: string;
    unit_code: string;
    quantity: number;
    is_optional: boolean;
}

interface SnapshotIngredient {
    product_name?: string;
    quantity?: number;
    unit_code?: string;
}

interface SnapshotRow {
    id: number;
    version: number;
    name: string;
    yield_quantity: number;
    cost_minor: number | null;
    effective_at: string | null;
    ingredients: SnapshotIngredient[];
    ingredients_hash: string;
}

const props = defineProps<{
    recipes: RecipeRow[];
    versions: VersionRow[];
    items: IngredientRow[];
    snapshots: SnapshotRow[];
    options: { products: Option[]; units: Option[] };
    can: { view: boolean; manage: boolean };
    context: { tenant_name: string; establishment_name: string; currency_code: string };
}>();

const editingRecipeId = ref<number | null>(null);

const recipeForm = useForm({
    product_id: '' as string,
    name: '',
    slug: '',
    description: '',
    is_active: true,
});
const versionForm = useForm({
    recipe_id: '' as string,
    yield_quantity: 1,
    yield_unit_id: '' as string,
    effective_at: '',
});
const ingredientForm = useForm({
    version_id: '' as string,
    product_id: '' as string,
    unit_id: '' as string,
    quantity: 1,
    is_optional: false,
});
const publishForm = useForm({ effective_at: '' });

const recipeOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une recette' },
    ...props.recipes.map((recipe) => ({ value: String(recipe.id), label: recipe.name })),
]);
const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const firstError = computed<string | null>(() => {
    const errors = [
        ...Object.values(recipeForm.errors),
        ...Object.values(versionForm.errors),
        ...Object.values(ingredientForm.errors),
        ...Object.values(publishForm.errors),
    ].filter((error): error is string => typeof error === 'string' && error.length > 0);

    return errors[0] ?? null;
});

function formatMinor(amount: number | null): string {
    if (amount === null) {
        return 'Non calculé';
    }

    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${props.context.currency_code}`;
}

function ingredientsFor(versionId: number): IngredientRow[] {
    return props.items.filter((item) => item.version_id === versionId);
}

function editRecipe(recipe: RecipeRow): void {
    editingRecipeId.value = recipe.id;
    recipeForm.product_id = String(recipe.product_id);
    recipeForm.name = recipe.name;
    recipeForm.slug = recipe.slug;
    recipeForm.description = recipe.description ?? '';
    recipeForm.is_active = recipe.is_active;
}

function submitRecipe(): void {
    const onSuccess = () => {
        editingRecipeId.value = null;
        recipeForm.reset();
    };

    if (editingRecipeId.value !== null) {
        recipeForm.put(`/recipes/${editingRecipeId.value}`, { preserveScroll: true, onSuccess });
        return;
    }

    recipeForm.post('/recipes', { preserveScroll: true, onSuccess });
}

function prepareVersion(recipeId: number): void {
    versionForm.recipe_id = String(recipeId);
}

function submitVersion(): void {
    versionForm.post('/recipes/versions', {
        preserveScroll: true,
        onSuccess: () => {
            versionForm.reset('yield_quantity', 'yield_unit_id', 'effective_at');
        },
    });
}

function submitIngredient(): void {
    ingredientForm.post('/recipes/ingredients', {
        preserveScroll: true,
        onSuccess: () => ingredientForm.reset('product_id', 'unit_id', 'quantity', 'is_optional'),
    });
}

function publish(version: VersionRow): void {
    publishForm.effective_at = version.effective_at ?? new Date().toISOString().slice(0, 16);

    publishForm.post(`/recipes/versions/${version.id}/publish`, { preserveScroll: true });
}

function remove(url: string): void {
    router.delete(url, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Recettes" />

        <PageHeader
            eyebrow="Production"
            title="Recettes"
            :description="`${props.context.tenant_name} · ${props.context.establishment_name}. Les versions publiées sont figées dans un instantané utilisable par les ventes.`"
        >
            <template #actions>
                <AppBadge variant="brand" dot>Dérogation > recette > stock</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Recettes" description="Une recette est rattachée à un produit vendable." padding="none">
            <div v-if="props.recipes.length > 0" class="divide-y divide-line/80">
                <div v-for="recipe in props.recipes" :key="recipe.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                    <BookOpen class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ recipe.name }}</p>
                        <p class="text-[11px] text-muted">{{ recipe.product_name }} · {{ recipe.slug }}</p>
                    </div>
                    <AppBadge :variant="recipe.is_active ? 'success' : 'neutral'" dot>
                        {{ recipe.is_active ? 'Active' : 'Inactive' }}
                    </AppBadge>
                    <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="editRecipe(recipe)">Modifier</AppButton>
                    <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="remove(`/recipes/${recipe.id}`)">
                        <template #icon><Trash2 class="size-4" /></template>
                    </AppButton>
                </div>
            </div>
            <EmptyState v-else :icon="BookOpen" title="Aucune recette" description="Créez une recette puis ajoutez une version avec ses ingrédients." />

            <div class="grid gap-4 border-t border-line/80 p-5 sm:p-6 lg:grid-cols-[1fr_1fr_1fr_auto]">
                <AppSelect v-model="recipeForm.product_id" label="Produit" :options="productOptions" :error="recipeForm.errors.product_id" :disabled="!props.can.manage" />
                <AppInput v-model="recipeForm.name" label="Nom de la recette" :error="recipeForm.errors.name" :disabled="!props.can.manage" />
                <AppInput v-model="recipeForm.slug" label="Slug" :error="recipeForm.errors.slug" :disabled="!props.can.manage" />
                <div class="flex items-end">
                    <AppButton size="sm" :loading="recipeForm.processing" :disabled="!props.can.manage" @click="submitRecipe">
                        <template #icon>
                            <Check v-if="editingRecipeId !== null" class="size-4" />
                            <Plus v-else class="size-4" />
                        </template>
                        {{ editingRecipeId !== null ? 'Modifier' : 'Créer' }}
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <AppCard title="Versions" description="Une seule version active par recette ; les versions publiées ne sont plus modifiables." padding="none">
            <div v-if="props.versions.length > 0" class="divide-y divide-line/80">
                <div v-for="version in props.versions" :key="version.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <Layers3 class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ version.recipe_name }} · v{{ version.version }}</p>
                            <p class="text-[11px] text-muted">
                                Rendement : {{ version.yield_quantity }} {{ version.yield_unit_code }} ·
                                coût : {{ formatMinor(version.cost_minor) }}
                                <template v-if="version.effective_at"> · effet au {{ version.effective_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <AppBadge :variant="version.is_active ? 'success' : 'neutral'" dot>
                            {{ version.is_active ? 'Active' : 'Brouillon' }}
                        </AppBadge>
                        <AppBadge v-if="version.is_locked" variant="info" dot>Instantané figé</AppBadge>
                        <AppButton
                            v-if="!version.is_locked"
                            size="sm"
                            :loading="publishForm.processing"
                            :disabled="!props.can.manage"
                            @click="publish(version)"
                        >
                            <template #icon><Check class="size-4" /></template>
                            Publier
                        </AppButton>
                    </div>

                    <div v-if="ingredientsFor(version.id).length > 0" class="flex flex-wrap gap-2 pl-7">
                        <span
                            v-for="item in ingredientsFor(version.id)"
                            :key="item.id"
                            class="rounded-lg border border-line bg-muted-surface px-2 py-1 text-[11px] text-muted"
                        >
                            {{ item.product_name }} · {{ item.quantity }} {{ item.unit_code }}
                            <template v-if="item.is_optional"> · optionnel</template>
                            <button
                                v-if="!version.is_locked && props.can.manage"
                                type="button"
                                class="ml-1 text-rose-600 hover:underline"
                                @click="remove(`/recipes/ingredients/${item.id}`)"
                            >
                                retirer
                            </button>
                        </span>
                    </div>
                </div>
            </div>
            <EmptyState v-else :icon="Layers3" title="Aucune version" description="Créez une version pour saisir les ingrédients et publier la recette." />

            <div class="grid gap-4 border-t border-line/80 p-5 sm:p-6 xl:grid-cols-2">
                <div class="space-y-4">
                    <AppSelect v-model="versionForm.recipe_id" label="Recette" :options="recipeOptions" :error="versionForm.errors.recipe_id" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="versionForm.yield_quantity" type="number" label="Rendement" :error="versionForm.errors.yield_quantity" :disabled="!props.can.manage" />
                        <AppSelect v-model="versionForm.yield_unit_id" label="Unité de rendement" :options="props.options.units" :error="versionForm.errors.yield_unit_id" :disabled="!props.can.manage" />
                    </div>
                    <AppInput v-model="versionForm.effective_at" type="datetime-local" label="Date d’effet prévue" :error="versionForm.errors.effective_at" :disabled="!props.can.manage" />
                    <AppButton size="sm" :loading="versionForm.processing" :disabled="!props.can.manage" @click="submitVersion">
                        <template #icon><Plus class="size-4" /></template>
                        Créer une version
                    </AppButton>
                </div>

                <div class="space-y-4">
                    <AppSelect v-model="ingredientForm.version_id" label="Version brouillon" :options="props.versions.filter((version) => !version.is_locked).map((version) => ({ value: String(version.id), label: `${version.recipe_name} · v${version.version}` }))" :error="ingredientForm.errors.version_id" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="ingredientForm.product_id" label="Ingrédient" :options="productOptions" :error="ingredientForm.errors.product_id" :disabled="!props.can.manage" />
                        <AppSelect v-model="ingredientForm.unit_id" label="Unité" :options="props.options.units" :error="ingredientForm.errors.unit_id" :disabled="!props.can.manage" />
                    </div>
                    <AppInput v-model="ingredientForm.quantity" type="number" label="Quantité pour le rendement" :error="ingredientForm.errors.quantity" :disabled="!props.can.manage" />
                    <label class="flex items-center gap-2 text-[13px] font-medium text-ink">
                        <input v-model="ingredientForm.is_optional" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" />
                        Ingrédient optionnel
                    </label>
                    <AppButton size="sm" :loading="ingredientForm.processing" :disabled="!props.can.manage" @click="submitIngredient">
                        <template #icon><Plus class="size-4" /></template>
                        Ajouter l’ingrédient
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <AppCard title="Instantanés" description="Copies immuables des ingrédients et du coût au moment de la publication." padding="none">
            <div v-if="props.snapshots.length > 0" class="divide-y divide-line/80">
                <div v-for="snapshot in props.snapshots" :key="snapshot.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                    <History class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ snapshot.name }} · v{{ snapshot.version }}</p>
                        <p class="text-[11px] text-muted">
                            {{ snapshot.ingredients.length }} ingrédient(s) · {{ snapshot.yield_quantity }} unité(s) ·
                            hash {{ snapshot.ingredients_hash.slice(0, 12) }}
                        </p>
                    </div>
                    <span class="text-sm font-semibold text-ink">{{ formatMinor(snapshot.cost_minor) }}</span>
                    <span v-if="snapshot.effective_at" class="text-[11px] text-muted">{{ snapshot.effective_at.slice(0, 10) }}</span>
                </div>
            </div>
            <EmptyState v-else :icon="History" title="Aucun instantané" description="Publiez une version pour figer définitivement sa composition." />
        </AppCard>
    </div>
</template>
