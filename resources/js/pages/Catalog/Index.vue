<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, ChefHat, Euro, ImagePlus, Package, Plus, Tag, Trash2, X } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string; label: string };

interface Availability {
    is_available: boolean;
    source: string;
    reason: string | null;
    description?: string;
    checked_quantity: number;
}

interface PriceHistory {
    id: number;
    variant_name: string;
    establishment_name: string;
    currency_code: string;
    price_minor: number;
    effective_at: string | null;
    is_active: boolean;
}

interface CategoryRow {
    id: number;
    parent_id: number | null;
    parent_name: string | null;
    name: string;
    slug: string;
    sort_order: number;
    is_active: boolean;
}

interface ProductRow {
    id: number;
    category_id: number | null;
    category_name: string;
    base_unit_id: number;
    unit_code: string;
    name: string;
    slug: string;
    sku: string | null;
    description: string | null;
    image_url: string | null;
    is_service: boolean;
    track_stock: boolean;
    is_active: boolean;
    price_minor: number | null;
    price_scope: string | null;
    price_history: PriceHistory[];
    availability: Availability;
}

interface VariantRow {
    id: number;
    product_id: number;
    product_name: string;
    name: string;
    sku: string | null;
    barcode: string | null;
    attributes: string | null;
    is_active: boolean;
}

interface OverrideRow {
    id: number;
    product_name: string;
    scope_label: string;
    variant_name: string;
    is_available: boolean;
    reason: string;
    valid_from: string | null;
    valid_until: string | null;
}

interface StationLink {
    product_id: number;
    station_id: number;
    station_name: string;
    is_primary: boolean;
}

const props = defineProps<{
    categories: CategoryRow[];
    products: ProductRow[];
    variants: VariantRow[];
    overrides: OverrideRow[];
    productStations: StationLink[];
    options: {
        categories: Option[];
        products: Option[];
        units: Option[];
        currencies: Option[];
        taxRates: Option[];
        stations: Option[];
        establishments: Option[];
    };
    can: { view: boolean; manage: boolean };
    context: { tenant_name: string; establishment_name: string; currency_code: string };
}>();

const editingCategoryId = ref<number | null>(null);
const editingProductId = ref<number | null>(null);
const editingVariantId = ref<number | null>(null);
const productImagePreview = ref<string | null>(null);
const productImageInput = ref<HTMLInputElement | null>(null);
let previewObjectUrl: string | null = null;

const categoryForm = useForm({
    name: '',
    slug: '',
    parent_id: '' as string,
    sort_order: 0,
    is_active: true,
});
const productForm = useForm({
    category_id: '' as string,
    base_unit_id: '' as string,
    name: '',
    slug: '',
    sku: '',
    description: '',
    image: null as File | null,
    remove_image: false,
    is_service: false,
    track_stock: true,
    is_active: true,
});
const variantForm = useForm({
    product_id: '' as string,
    name: '',
    sku: '',
    barcode: '',
    is_active: true,
});
const priceForm = useForm({
    product_id: '' as string,
    variant_id: '' as string,
    establishment_id: '' as string,
    currency_code: props.context.currency_code,
    price_minor: 0,
    cost_minor: null as number | null,
    tax_rate_id: '' as string,
    effective_at: '',
    is_active: true,
});
const overrideForm = useForm({
    product_id: '' as string,
    variant_id: '' as string,
    establishment_id: '' as string,
    is_available: '0',
    reason: '',
    valid_from: '',
    valid_until: '',
});
const stationLinkForm = useForm({
    product_id: '' as string,
    station_id: '' as string,
    is_primary: false,
});

const emptyOption: Option = { value: '', label: 'Aucune portée particulière' };
const productOption: Option = { value: '', label: 'Choisir un produit' };

const categoryOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucune catégorie' },
    ...props.options.categories,
]);
const productOptions = computed<Option[]>(() => [productOption, ...props.options.products]);
const variantOptions = computed<Option[]>(() => [
    emptyOption,
    ...props.variants
        .filter((variant) => variant.product_id === Number(priceForm.product_id || overrideForm.product_id))
        .map((variant) => ({ value: String(variant.id), label: variant.name })),
]);
const stationProductOptions = computed<Option[]>(() => productOptions.value.slice(1));

const firstError = computed<string | null>(() => {
    const errors = [
        ...Object.values(categoryForm.errors),
        ...Object.values(productForm.errors),
        ...Object.values(variantForm.errors),
        ...Object.values(priceForm.errors),
        ...Object.values(overrideForm.errors),
        ...Object.values(stationLinkForm.errors),
    ].filter((error): error is string => typeof error === 'string' && error.length > 0);

    return errors[0] ?? null;
});

function formatMinor(amount: number | null): string {
    if (amount === null) {
        return '—';
    }

    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${props.context.currency_code}`;
}

function availabilityVariant(availability: Availability): 'success' | 'warning' {
    return availability.is_available ? 'success' : 'warning';
}

function availabilityLabel(availability: Availability): string {
    if (availability.is_available) {
        return availability.source === 'manual'
            ? 'Disponible par dérogation'
            : `Disponible (${availability.source})`;
    }

    return availability.reason ?? 'Indisponible';
}

function stationNames(productId: number): string {
    return props.productStations
        .filter((link) => link.product_id === productId)
        .map((link) => (link.is_primary ? `${link.station_name} ★` : link.station_name))
        .join(', ');
}

function editCategory(category: CategoryRow): void {
    editingCategoryId.value = category.id;
    categoryForm.name = category.name;
    categoryForm.slug = category.slug;
    categoryForm.parent_id = category.parent_id === null ? '' : String(category.parent_id);
    categoryForm.sort_order = category.sort_order;
    categoryForm.is_active = category.is_active;
}

function submitCategory(): void {
    const onSuccess = () => {
        editingCategoryId.value = null;
        categoryForm.reset();
    };

    if (editingCategoryId.value !== null) {
        categoryForm.put(`/catalog/categories/${editingCategoryId.value}`, { preserveScroll: true, onSuccess });
        return;
    }

    categoryForm.post('/catalog/categories', { preserveScroll: true, onSuccess });
}

function editProduct(product: ProductRow): void {
    editingProductId.value = product.id;
    productForm.category_id = product.category_id === null ? '' : String(product.category_id);
    productForm.base_unit_id = String(product.base_unit_id);
    productForm.name = product.name;
    productForm.slug = product.slug;
    productForm.sku = product.sku ?? '';
    productForm.description = product.description ?? '';
    productForm.image = null;
    productForm.remove_image = false;
    productForm.is_service = product.is_service;
    productForm.track_stock = product.track_stock;
    productForm.is_active = product.is_active;
    productImagePreview.value = product.image_url;
    clearPreviewObjectUrl();

    if (productImageInput.value) {
        productImageInput.value.value = '';
    }
}

function clearPreviewObjectUrl(): void {
    if (previewObjectUrl !== null) {
        URL.revokeObjectURL(previewObjectUrl);
        previewObjectUrl = null;
    }
}

function selectProductImage(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    productForm.image = file;
    productForm.remove_image = false;
    clearPreviewObjectUrl();

    if (file !== null) {
        previewObjectUrl = URL.createObjectURL(file);
        productImagePreview.value = previewObjectUrl;

        return;
    }

    productImagePreview.value = editingProductId.value === null
        ? null
        : (props.products.find((product) => product.id === editingProductId.value)?.image_url ?? null);
}

function removeProductImage(): void {
    productForm.image = null;
    productForm.remove_image = true;
    productImagePreview.value = null;
    clearPreviewObjectUrl();

    if (productImageInput.value) {
        productImageInput.value.value = '';
    }
}

function resetProductForm(): void {
    editingProductId.value = null;
    productForm.reset();
    productForm.image = null;
    productForm.remove_image = false;
    productImagePreview.value = null;
    clearPreviewObjectUrl();

    if (productImageInput.value) {
        productImageInput.value.value = '';
    }
}

onBeforeUnmount(clearPreviewObjectUrl);

function submitProduct(): void {
    const onSuccess = () => {
        resetProductForm();
    };

    if (editingProductId.value !== null) {
        productForm.put(`/catalog/products/${editingProductId.value}`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess,
        });

        return;
    }

    productForm.post('/catalog/products', { forceFormData: true, preserveScroll: true, onSuccess });
}

function editVariant(variant: VariantRow): void {
    editingVariantId.value = variant.id;
    variantForm.product_id = String(variant.product_id);
    variantForm.name = variant.name;
    variantForm.sku = variant.sku ?? '';
    variantForm.barcode = variant.barcode ?? '';
    variantForm.is_active = variant.is_active;
}

function submitVariant(): void {
    const onSuccess = () => {
        editingVariantId.value = null;
        variantForm.reset();
    };

    if (editingVariantId.value !== null) {
        variantForm.put(`/catalog/variants/${editingVariantId.value}`, { preserveScroll: true, onSuccess });
        return;
    }

    variantForm.post('/catalog/variants', { preserveScroll: true, onSuccess });
}

function submitPrice(): void {
    priceForm.post('/catalog/prices', {
        preserveScroll: true,
        onSuccess: () => priceForm.reset(),
    });
}

function submitOverride(): void {
    overrideForm.post('/catalog/overrides', {
        preserveScroll: true,
        onSuccess: () => overrideForm.reset(),
    });
}

function attachStation(): void {
    const productId = stationLinkForm.product_id;

    stationLinkForm.post(`/catalog/products/${productId}/stations`, {
        preserveScroll: true,
        onSuccess: () => stationLinkForm.reset('station_id', 'is_primary'),
    });
}

function remove(url: string): void {
    router.delete(url, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Catalogue" />

        <PageHeader
            eyebrow="Exploitation"
            title="Catalogue"
            :description="`${props.context.tenant_name} · ${props.context.establishment_name}. Prix et disponibilités résolus côté serveur, historique conservé.`"
        >
            <template #actions>
                <AppBadge variant="brand" dot>Variante > établissement > entreprise</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Catégories" description="Classement des produits, unique par entreprise." padding="none">
            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 lg:grid-cols-[1.2fr_1fr_1fr_0.6fr_auto]">
                <AppInput v-model="categoryForm.name" label="Nom" :error="categoryForm.errors.name" :disabled="!props.can.manage" />
                <AppInput v-model="categoryForm.slug" label="Slug" :error="categoryForm.errors.slug" :disabled="!props.can.manage" />
                <AppSelect v-model="categoryForm.parent_id" label="Parent" :options="categoryOptions" :error="categoryForm.errors.parent_id" :disabled="!props.can.manage" />
                <AppInput v-model="categoryForm.sort_order" type="number" label="Ordre" :error="categoryForm.errors.sort_order" :disabled="!props.can.manage" />
                <div class="flex items-end gap-2">
                    <AppButton size="sm" :loading="categoryForm.processing" :disabled="!props.can.manage" @click="submitCategory">
                        <template #icon>
                            <Check v-if="editingCategoryId !== null" class="size-4" />
                            <Plus v-else class="size-4" />
                        </template>
                        {{ editingCategoryId !== null ? 'Modifier' : 'Ajouter' }}
                    </AppButton>
                    <AppButton v-if="editingCategoryId !== null" size="sm" variant="ghost" @click="editingCategoryId = null; categoryForm.reset()">
                        Annuler
                    </AppButton>
                </div>
            </div>

            <div v-if="props.categories.length > 0" class="divide-y divide-line/80">
                <div v-for="category in props.categories" :key="category.id" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                    <Tag class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ category.name }}</p>
                        <p class="text-[11px] text-muted">{{ category.slug }} · {{ category.parent_name ?? 'Racine' }}</p>
                    </div>
                    <AppBadge :variant="category.is_active ? 'success' : 'neutral'" dot>
                        {{ category.is_active ? 'Active' : 'Inactive' }}
                    </AppBadge>
                    <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="editCategory(category)">Modifier</AppButton>
                    <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="remove(`/catalog/categories/${category.id}`)">
                        <template #icon><Trash2 class="size-4" /></template>
                    </AppButton>
                </div>
            </div>
            <EmptyState v-else :icon="Tag" title="Aucune catégorie" description="Créez une catégorie pour structurer le catalogue." />
        </AppCard>

        <AppCard title="Produits" description="Prix effectif et disponibilité calculée dans l’établissement actif." padding="none">
            <div v-if="props.products.length > 0" class="divide-y divide-line/80">
                <div v-for="product in props.products" :key="product.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <img
                            v-if="product.image_url"
                            :src="product.image_url"
                            :alt="product.name"
                            class="size-11 shrink-0 rounded-lg object-cover ring-1 ring-line"
                            loading="lazy"
                        />
                        <span v-else class="grid size-11 shrink-0 place-items-center rounded-lg bg-muted-surface text-muted">
                            <Package class="size-4" aria-hidden="true" />
                        </span>
                        <div class="min-w-48 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ product.name }}</p>
                            <p class="text-[11px] text-muted">
                                {{ product.category_name }} · {{ product.unit_code }} · {{ product.sku ?? 'sans SKU' }}
                                <span v-if="stationNames(product.id)"> · {{ stationNames(product.id) }}</span>
                            </p>
                        </div>
                        <AppBadge :variant="product.is_active ? 'success' : 'neutral'" dot>
                            {{ product.is_active ? 'Actif' : 'Inactif' }}
                        </AppBadge>
                        <AppBadge :variant="availabilityVariant(product.availability)" dot>
                            {{ availabilityLabel(product.availability) }}
                        </AppBadge>
                        <span class="text-sm font-semibold text-ink">{{ formatMinor(product.price_minor) }}</span>
                        <span v-if="product.price_scope" class="text-[11px] text-muted">{{ product.price_scope }}</span>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="editProduct(product)">Modifier</AppButton>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="remove(`/catalog/products/${product.id}`)">
                            <template #icon><Trash2 class="size-4" /></template>
                        </AppButton>
                    </div>

                    <div v-if="product.price_history.length > 0" class="flex flex-wrap gap-2 pl-7">
                        <span
                            v-for="price in product.price_history.slice(0, 4)"
                            :key="price.id"
                            class="rounded-lg border border-line bg-muted-surface px-2 py-1 text-[11px] text-muted"
                        >
                            {{ formatMinor(price.price_minor) }} · {{ price.establishment_name }} · {{ price.variant_name }}
                            <template v-if="price.effective_at"> · {{ price.effective_at.slice(0, 10) }}</template>
                        </span>
                    </div>
                </div>
            </div>
            <EmptyState v-else :icon="Package" title="Aucun produit" description="Ajoutez un produit pour le vendre et suivre sa disponibilité." />

            <div class="grid gap-4 border-t border-line/80 p-5 sm:p-6 xl:grid-cols-2">
                <div class="space-y-4">
                    <AppInput v-model="productForm.name" label="Nom du produit" :error="productForm.errors.name" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="productForm.category_id" label="Catégorie" :options="categoryOptions" :error="productForm.errors.category_id" :disabled="!props.can.manage" />
                        <AppSelect v-model="productForm.base_unit_id" label="Unité de base" :options="props.options.units" :error="productForm.errors.base_unit_id" :disabled="!props.can.manage" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="productForm.slug" label="Slug" :error="productForm.errors.slug" :disabled="!props.can.manage" />
                        <AppInput v-model="productForm.sku" label="SKU" :error="productForm.errors.sku" :disabled="!props.can.manage" />
                    </div>

                    <div>
                        <label for="product-description" class="mb-1.5 block text-[13px] font-semibold text-ink">
                            Description
                        </label>
                        <textarea
                            id="product-description"
                            v-model="productForm.description"
                            rows="2"
                            maxlength="2000"
                            class="w-full rounded-xl border border-line bg-raised px-3 py-2 text-sm text-ink placeholder:text-muted/70 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20"
                            :disabled="!props.can.manage"
                            placeholder="Ingrédients, allergènes, présentation…"
                        />
                        <p v-if="productForm.errors.description" class="mt-1 text-xs text-rose-600">
                            {{ productForm.errors.description }}
                        </p>
                    </div>

                    <div class="rounded-xl border border-line p-3">
                        <p class="text-[13px] font-semibold text-ink">Photo du plat ou de la boisson</p>
                        <p class="mt-0.5 text-[11px] leading-5 text-muted">
                            JPG, PNG ou WebP · 4 Mo maximum. Affichée sur le menu client et la borne.
                        </p>
                        <div class="mt-3 flex items-center gap-3">
                            <img
                                v-if="productImagePreview"
                                :src="productImagePreview"
                                alt="Aperçu de la photo du produit"
                                class="size-20 shrink-0 rounded-xl object-cover ring-1 ring-line"
                            />
                            <span v-else class="grid size-20 shrink-0 place-items-center rounded-xl bg-muted-surface text-muted">
                                <ImagePlus class="size-6" aria-hidden="true" />
                            </span>
                            <div class="flex flex-wrap gap-2">
                                <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-line px-3 py-2 text-xs font-semibold text-ink hover:bg-muted-surface">
                                    <ImagePlus class="size-3.5" aria-hidden="true" />
                                    {{ productImagePreview ? 'Remplacer' : 'Choisir une photo' }}
                                    <input
                                        ref="productImageInput"
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        class="sr-only"
                                        :disabled="!props.can.manage"
                                        @change="selectProductImage"
                                    />
                                </label>
                                <button
                                    v-if="productImagePreview"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg border border-line px-3 py-2 text-xs font-semibold text-rose-600 hover:bg-rose-50 disabled:opacity-50 dark:hover:bg-rose-950/30"
                                    :disabled="!props.can.manage"
                                    @click="removeProductImage"
                                >
                                    <X class="size-3.5" aria-hidden="true" />
                                    Retirer
                                </button>
                            </div>
                        </div>
                        <p v-if="productForm.errors.image" class="mt-2 text-xs text-rose-600">
                            {{ productForm.errors.image }}
                        </p>
                    </div>
                    <label class="flex flex-wrap items-center gap-4 text-[13px] font-medium text-ink">
                        <span class="flex items-center gap-2"><input v-model="productForm.is_service" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" /> Prestation</span>
                        <span class="flex items-center gap-2"><input v-model="productForm.track_stock" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" /> Suivi stock</span>
                        <span class="flex items-center gap-2"><input v-model="productForm.is_active" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" /> Actif</span>
                    </label>
                    <div class="flex gap-2">
                        <AppButton size="sm" :loading="productForm.processing" :disabled="!props.can.manage" @click="submitProduct">
                            <template #icon>
                                <Check v-if="editingProductId !== null" class="size-4" />
                                <Plus v-else class="size-4" />
                            </template>
                            {{ editingProductId !== null ? 'Mettre à jour' : 'Ajouter le produit' }}
                        </AppButton>
                        <AppButton v-if="editingProductId !== null" size="sm" variant="ghost" @click="resetProductForm">
                            Annuler
                        </AppButton>
                    </div>
                </div>

                <div class="space-y-4">
                    <AppSelect v-model="priceForm.product_id" label="Produit" :options="productOptions" :error="priceForm.errors.product_id" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="priceForm.variant_id" label="Variante" :options="variantOptions" :error="priceForm.errors.variant_id" :disabled="!props.can.manage" />
                        <AppSelect v-model="priceForm.establishment_id" label="Établissement" :options="props.options.establishments" :error="priceForm.errors.establishment_id" :disabled="!props.can.manage" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="priceForm.price_minor" type="number" label="Prix (minor)" :error="priceForm.errors.price_minor" :disabled="!props.can.manage" />
                        <AppInput v-model="priceForm.cost_minor" type="number" label="Coût (minor)" :error="priceForm.errors.cost_minor" :disabled="!props.can.manage" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="priceForm.currency_code" label="Devise" :options="props.options.currencies" :error="priceForm.errors.currency_code" :disabled="!props.can.manage" />
                        <AppSelect v-model="priceForm.tax_rate_id" label="Taxe" :options="[{ value: '', label: 'Aucune' }, ...props.options.taxRates]" :error="priceForm.errors.tax_rate_id" :disabled="!props.can.manage" />
                    </div>
                    <AppInput v-model="priceForm.effective_at" type="datetime-local" label="Date d’effet" :error="priceForm.errors.effective_at" hint="Laissez vide pour un prix immédiat et permanent." :disabled="!props.can.manage" />
                    <AppButton size="sm" :loading="priceForm.processing" :disabled="!props.can.manage" @click="submitPrice">
                        <template #icon><Euro class="size-4" /></template>
                        Ajouter à l’historique des prix
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <div class="grid gap-6 xl:grid-cols-2">
            <AppCard title="Variantes" description="Chaque variante peut porter son propre prix." padding="none">
                <div v-if="props.variants.length > 0" class="divide-y divide-line/80">
                    <div v-for="variant in props.variants" :key="variant.id" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ variant.name }}</p>
                            <p class="text-[11px] text-muted">{{ variant.product_name }} · {{ variant.sku ?? 'sans SKU' }}</p>
                        </div>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="editVariant(variant)">Modifier</AppButton>
                    </div>
                </div>
                <EmptyState v-else :icon="Package" title="Aucune variante" description="Les variantes restent optionnelles." />

                <div class="space-y-4 border-t border-line/80 p-5 sm:p-6">
                    <AppSelect v-model="variantForm.product_id" label="Produit" :options="productOptions" :error="variantForm.errors.product_id" :disabled="!props.can.manage" />
                    <AppInput v-model="variantForm.name" label="Nom de la variante" :error="variantForm.errors.name" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="variantForm.sku" label="SKU" :error="variantForm.errors.sku" :disabled="!props.can.manage" />
                        <AppInput v-model="variantForm.barcode" label="Code-barres" :error="variantForm.errors.barcode" :disabled="!props.can.manage" />
                    </div>
                    <AppButton size="sm" :loading="variantForm.processing" :disabled="!props.can.manage" @click="submitVariant">
                        <template #icon>
                            <Check v-if="editingVariantId !== null" class="size-4" />
                            <Plus v-else class="size-4" />
                        </template>
                        {{ editingVariantId !== null ? 'Mettre à jour' : 'Ajouter la variante' }}
                    </AppButton>
                </div>
            </AppCard>

            <AppCard title="Dérogations de disponibilité" description="Le choix du gérant prend le pas sur le stock et la recette." padding="none">
                <div v-if="props.overrides.length > 0" class="divide-y divide-line/80">
                    <div v-for="override in props.overrides" :key="override.id" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ override.product_name }}</p>
                            <p class="text-[11px] text-muted">{{ override.scope_label }} · {{ override.variant_name }} · {{ override.reason }}</p>
                        </div>
                        <AppBadge :variant="override.is_available ? 'success' : 'danger'" dot>
                            {{ override.is_available ? 'Forcé disponible' : 'Forcé indisponible' }}
                        </AppBadge>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="remove(`/catalog/overrides/${override.id}`)">
                            <template #icon><Trash2 class="size-4" /></template>
                        </AppButton>
                    </div>
                </div>
                <EmptyState v-else :icon="ChefHat" title="Aucune dérogation" description="La disponibilité suit le stock et la recette active." />

                <div class="space-y-4 border-t border-line/80 p-5 sm:p-6">
                    <AppSelect v-model="overrideForm.product_id" label="Produit" :options="productOptions" :error="overrideForm.errors.product_id" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="overrideForm.variant_id" label="Variante" :options="variantOptions" :error="overrideForm.errors.variant_id" :disabled="!props.can.manage" />
                        <AppSelect v-model="overrideForm.establishment_id" label="Établissement" :options="props.options.establishments" :error="overrideForm.errors.establishment_id" :disabled="!props.can.manage" />
                    </div>
                    <AppSelect
                        v-model="overrideForm.is_available"
                        label="Décision"
                        :options="[{ value: '0', label: 'Indisponible' }, { value: '1', label: 'Disponible' }]"
                        :error="overrideForm.errors.is_available"
                        :disabled="!props.can.manage"
                    />
                    <AppInput v-model="overrideForm.reason" label="Motif" :error="overrideForm.errors.reason" :disabled="!props.can.manage" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="overrideForm.valid_from" type="datetime-local" label="Valide depuis" :error="overrideForm.errors.valid_from" :disabled="!props.can.manage" />
                        <AppInput v-model="overrideForm.valid_until" type="datetime-local" label="Valide jusqu’au" :error="overrideForm.errors.valid_until" :disabled="!props.can.manage" />
                    </div>
                    <AppButton size="sm" :loading="overrideForm.processing" :disabled="!props.can.manage" @click="submitOverride">
                        <template #icon><Check class="size-4" /></template>
                        Enregistrer la dérogation
                    </AppButton>
                </div>
            </AppCard>
        </div>

        <AppCard title="Postes de préparation" description="Routage des tickets cuisine, bar et autres postes." padding="none">
            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 lg:grid-cols-[1fr_1fr_auto_auto]">
                <AppSelect v-model="stationLinkForm.product_id" label="Produit" :options="stationProductOptions" :disabled="!props.can.manage" />
                <AppSelect v-model="stationLinkForm.station_id" label="Poste" :options="props.options.stations" :error="stationLinkForm.errors.station_id" :disabled="!props.can.manage" />
                <label class="flex items-center gap-2 text-[13px] font-medium text-ink">
                    <input v-model="stationLinkForm.is_primary" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" />
                    Poste principal
                </label>
                <div class="flex items-end">
                    <AppButton size="sm" :loading="stationLinkForm.processing" :disabled="!props.can.manage" @click="attachStation">
                        <template #icon><Plus class="size-4" /></template>
                        Associer
                    </AppButton>
                </div>
            </div>
            <div v-if="props.productStations.length > 0" class="divide-y divide-line/80">
                <div v-for="link in props.productStations" :key="`${link.product_id}-${link.station_id}`" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                    <ChefHat class="size-4 text-muted" />
                    <p class="min-w-0 flex-1 truncate text-[13px] text-ink">
                        {{ props.products.find((product) => product.id === link.product_id)?.name ?? `#${link.product_id}` }} → {{ link.station_name }}
                    </p>
                    <AppBadge :variant="link.is_primary ? 'brand' : 'neutral'">
                        {{ link.is_primary ? 'Principal' : 'Secondaire' }}
                    </AppBadge>
                </div>
            </div>
            <EmptyState v-else :icon="ChefHat" title="Aucun poste associé" description="Les produits non routés restent visibles sans ticket de préparation." />
        </AppCard>
    </div>
</template>
