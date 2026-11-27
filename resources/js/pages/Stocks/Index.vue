<script setup lang="ts">
import { computed, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { Boxes, ClipboardList, Package, PackagePlus, Plus } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import type { SharedPageProps } from '@/types';

type Option = { value: string; label: string };
type VariantOption = Option & { product_id: number };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface StockLevel {
    id: number;
    establishment_id: number;
    product_id: number;
    variant_id: number | null;
    product_name: string;
    variant_name: string | null;
    establishment_name: string;
    unit_code: string;
    quantity: number;
    reserved_quantity: number;
    available_quantity: number;
}

interface StockMovement {
    id: number;
    type: string;
    quantity: number;
    source_type: string;
    reference: string;
    unit_cost_minor: number | null;
    created_at: string | null;
    product_name: string;
    unit_code: string;
}

interface StockLot {
    id: number;
    lot_number: string;
    quantity: number;
    expiry_date: string | null;
    received_at: string | null;
    unit_cost_minor: number | null;
    product_name: string;
}

const props = defineProps<{
    levels: StockLevel[];
    movements: StockMovement[];
    lots: StockLot[];
    options: {
        products: Option[];
        variants: VariantOption[];
        units: Option[];
        establishments: Option[];
    };
    can: { view: boolean; manage: boolean };
}>();

const page = usePage<SharedPageProps>();
const currency = computed(
    () => page.props.establishment?.currency ?? page.props.tenant?.currency ?? page.props.app.currency,
);

const adjustmentForm = useForm({
    establishment_id: '' as string,
    product_id: '' as string,
    variant_id: '' as string,
    unit_id: '' as string,
    direction: 'in' as string,
    quantity: 1 as number,
    source_type: 'adjustment' as string,
    source_id: '' as string,
    reference: '' as string,
    lot_number: '' as string,
    expiry_date: '' as string,
    unit_cost_minor: null as number | null,
});

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const variantOptions = computed<Option[]>(() => {
    if (!adjustmentForm.product_id) {
        return [{ value: '', label: 'Choisir d’abord un produit' }];
    }

    return [
        { value: '', label: 'Aucune variante' },
        ...props.options.variants
            .filter((variant) => variant.product_id === Number(adjustmentForm.product_id))
            .map((variant) => ({ value: variant.value, label: variant.label })),
    ];
});

const directionOptions: Option[] = [
    { value: 'in', label: 'Entrée de stock' },
    { value: 'out', label: 'Sortie de stock' },
];

const firstError = computed<string | null>(() => {
    const errors = Object.values(adjustmentForm.errors).filter(
        (error): error is string => typeof error === 'string' && error.length > 0,
    );

    return errors[0] ?? null;
});

watch(
    () => adjustmentForm.product_id,
    () => {
        adjustmentForm.variant_id = '';
    },
);

function formatMinor(amount: number | null, currencyCode: string): string {
    if (amount === null) {
        return '—';
    }

    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currencyCode}`;
}

function quantityLabel(level: StockLevel): string {
    return `${level.quantity} ${level.unit_code}`;
}

function levelVariant(level: StockLevel): BadgeVariant {
    if (level.available_quantity <= 0) {
        return 'danger';
    }

    if (level.available_quantity < level.reserved_quantity) {
        return 'warning';
    }

    return 'success';
}

function movementVariant(movement: StockMovement): BadgeVariant {
    const type = movement.type.toLowerCase();

    if (type.includes('out') || type.includes('sale') || type.includes('consume')) {
        return 'danger';
    }

    if (type.includes('in') || type.includes('receive') || type.includes('purchase')) {
        return 'success';
    }

    return 'info';
}

function movementLabel(movement: StockMovement): string {
    const type = movement.type.toLowerCase();
    const isInflow = type.includes('in') || type.includes('receive') || type.includes('purchase');

    return `${isInflow ? '+' : '−'}${movement.quantity} ${movement.unit_code}`;
}

function lotVariant(lot: StockLot): BadgeVariant {
    if (!lot.expiry_date) {
        return 'neutral';
    }

    const expiry = new Date(`${lot.expiry_date.slice(0, 10)}T23:59:59`);
    return expiry.getTime() < Date.now() ? 'danger' : 'warning';
}

function submitAdjustment(): void {
    adjustmentForm.post('/stocks/adjust', {
        preserveScroll: true,
        onSuccess: () =>
            adjustmentForm.reset(
                'variant_id',
                'direction',
                'quantity',
                'source_type',
                'source_id',
                'reference',
                'lot_number',
                'expiry_date',
                'unit_cost_minor',
            ),
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Stocks" />

        <PageHeader
            eyebrow="Exploitation"
            title="Stocks"
            description="Niveaux par établissement, mouvements tracés et lots suivis jusqu’à leur expiration."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Disponible = stock − réservé</AppBadge>
                <AppButton v-if="props.can.manage" href="/stocks/receipts" variant="secondary" size="sm">
                    <template #icon><PackagePlus class="size-4" /></template>
                    Stocker la marchandise
                </AppButton>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Ajuster un stock" description="Toute entrée ou sortie est enregistrée comme un mouvement imputable." padding="none">
            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 xl:grid-cols-3">
                <AppSelect v-model="adjustmentForm.establishment_id" label="Établissement" :options="props.options.establishments" :error="adjustmentForm.errors.establishment_id" :disabled="!props.can.manage" />
                <AppSelect v-model="adjustmentForm.product_id" label="Produit" :options="productOptions" :error="adjustmentForm.errors.product_id" :disabled="!props.can.manage" />
                <AppSelect v-model="adjustmentForm.variant_id" label="Variante" :options="variantOptions" :error="adjustmentForm.errors.variant_id" :disabled="!props.can.manage" />
                <AppSelect v-model="adjustmentForm.unit_id" label="Unité" :options="props.options.units" :error="adjustmentForm.errors.unit_id" :disabled="!props.can.manage" />
                <AppSelect v-model="adjustmentForm.direction" label="Sens" :options="directionOptions" :error="adjustmentForm.errors.direction" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.quantity" type="number" label="Quantité" :error="adjustmentForm.errors.quantity" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.source_type" label="Type de source" :error="adjustmentForm.errors.source_type" hint="Ex. : adjustment, purchase, transfer, inventory." :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.source_id" label="Identifiant source" :error="adjustmentForm.errors.source_id" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.reference" label="Référence" :error="adjustmentForm.errors.reference" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.lot_number" label="Numéro de lot" :error="adjustmentForm.errors.lot_number" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.expiry_date" type="date" label="Date d’expiration" :error="adjustmentForm.errors.expiry_date" :disabled="!props.can.manage" />
                <AppInput v-model="adjustmentForm.unit_cost_minor" type="number" label="Coût unitaire (minor)" :error="adjustmentForm.errors.unit_cost_minor" :disabled="!props.can.manage" />
            </div>
            <div class="flex justify-end px-5 py-4 sm:px-6">
                <AppButton size="sm" :loading="adjustmentForm.processing" :disabled="!props.can.manage" @click="submitAdjustment">
                    <template #icon><Plus class="size-4" /></template>
                    Enregistrer le mouvement
                </AppButton>
            </div>
        </AppCard>

        <AppCard title="Niveaux de stock" description="Quantité physique, quantité réservée et quantité disponible." padding="none">
            <div v-if="props.levels.length > 0" class="divide-y divide-line/80">
                <div v-for="level in props.levels" :key="level.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                    <Boxes class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">
                            {{ level.product_name }}
                            <span v-if="level.variant_name" class="text-muted">· {{ level.variant_name }}</span>
                        </p>
                        <p class="text-[11px] text-muted">{{ level.establishment_name }} · {{ level.unit_code }}</p>
                    </div>
                    <span class="text-[13px] font-medium text-ink">{{ quantityLabel(level) }}</span>
                    <span class="text-[11px] text-muted">réservé : {{ level.reserved_quantity }}</span>
                    <AppBadge :variant="levelVariant(level)" dot>
                        {{ level.available_quantity }} disponibles
                    </AppBadge>
                </div>
            </div>
            <EmptyState v-else :icon="Boxes" title="Aucun niveau de stock" description="Enregistrez un mouvement pour alimenter le stock d’un établissement." />
        </AppCard>

        <div class="grid gap-6 xl:grid-cols-2">
            <AppCard title="Mouvements" description="Dernières entrées et sorties enregistrées." padding="none">
                <div v-if="props.movements.length > 0" class="divide-y divide-line/80">
                    <div v-for="movement in props.movements" :key="movement.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                        <ClipboardList class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ movement.product_name }}</p>
                            <p class="text-[11px] text-muted">
                                {{ movement.source_type }} · {{ movement.reference || 'sans référence' }}
                                <template v-if="movement.created_at"> · {{ movement.created_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <span class="text-[13px] font-semibold text-ink">{{ movementLabel(movement) }}</span>
                        <span class="text-[11px] text-muted">{{ formatMinor(movement.unit_cost_minor, currency) }}</span>
                        <AppBadge :variant="movementVariant(movement)" dot>{{ movement.type }}</AppBadge>
                    </div>
                </div>
                <EmptyState v-else :icon="ClipboardList" title="Aucun mouvement" description="Les ajustements apparaîtront ici avec leur source." />
            </AppCard>

            <AppCard title="Lots" description="Traçabilité des réceptions et dates d’expiration." padding="none">
                <div v-if="props.lots.length > 0" class="divide-y divide-line/80">
                    <div v-for="lot in props.lots" :key="lot.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                        <Package class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ lot.product_name }}</p>
                            <p class="text-[11px] text-muted">
                                {{ lot.lot_number }} · {{ lot.quantity }} unité(s)
                                <template v-if="lot.received_at"> · reçu le {{ lot.received_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <span class="text-[11px] text-muted">{{ formatMinor(lot.unit_cost_minor, currency) }}</span>
                        <AppBadge :variant="lotVariant(lot)" dot>
                            {{ lot.expiry_date ? `Expire le ${lot.expiry_date.slice(0, 10)}` : 'Sans expiration' }}
                        </AppBadge>
                    </div>
                </div>
                <EmptyState v-else :icon="Package" title="Aucun lot" description="Renseignez un numéro de lot lors d’une réception pour le suivre ici." />
            </AppCard>
        </div>
    </div>
</template>
