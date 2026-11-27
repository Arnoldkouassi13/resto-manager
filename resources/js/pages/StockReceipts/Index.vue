<script setup lang="ts">
import { computed, watch } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Boxes, PackagePlus, Plus, Trash2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string | number; label: string };
type ProductOption = Option & { unit_id: string };
type VariantOption = Option & { product_id: number };

type ReceiptLine = {
    product_id: string;
    variant_id: string;
    unit_id: string;
    quantity: number;
    unit_cost_minor: number | null;
    lot_number: string;
    expiry_date: string;
};

interface ReceiptRow {
    id: number;
    number: string;
    issued_at: string | null;
    lines: number;
    quantity: number;
}

const props = defineProps<{
    receipts: ReceiptRow[];
    options: {
        products: ProductOption[];
        variants: VariantOption[];
        units: Option[];
    };
    can: { view: boolean; manage: boolean };
}>();

function uuid(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
        const random = Math.floor(Math.random() * 16);
        const value = character === 'x' ? random : (random & 0x3) | 0x8;

        return value.toString(16);
    });
}

function blankLine(): ReceiptLine {
    return {
        product_id: '',
        variant_id: '',
        unit_id: '',
        quantity: 1,
        unit_cost_minor: null,
        lot_number: '',
        expiry_date: '',
    };
}

const form = useForm({
    request_id: uuid(),
    lines: [blankLine()] as ReceiptLine[],
});

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const firstError = computed<string | null>(() => {
    const errors = Object.values(form.errors).filter(
        (error): error is string => typeof error === 'string' && error.length > 0,
    );

    return errors[0] ?? null;
});

watch(
    () => form.lines.map((line) => line.product_id),
    (productIds) => {
        productIds.forEach((productId, index) => {
            const product = props.options.products.find((option) => option.value === productId);
            const line = form.lines[index];

            if (line === undefined) {
                return;
            }

            line.variant_id = '';
            line.unit_id = product?.unit_id ?? '';
        });
    },
);

function variantOptions(productId: string): Option[] {
    if (!productId) {
        return [{ value: '', label: 'Choisir d’abord un produit' }];
    }

    return [
        { value: '', label: 'Aucune variante' },
        ...props.options.variants
            .filter((variant) => String(variant.product_id) === String(productId))
            .map((variant) => ({ value: variant.value, label: variant.label })),
    ];
}

function addLine(): void {
    if (form.lines.length >= 50) {
        return;
    }

    form.lines.push(blankLine());
}

function removeLine(index: number): void {
    if (form.lines.length === 1) {
        return;
    }

    form.lines.splice(index, 1);
}

function submit(): void {
    if (!form.request_id) {
        form.request_id = uuid();
    }

    form.post('/stocks/receipts', {
        preserveScroll: true,
        onSuccess: () => {
            form.lines = [blankLine()];
            form.request_id = uuid();
        },
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Réception de marchandise" />

        <PageHeader
            eyebrow="Exploitation"
            title="Stocker la marchandise"
            description="Enregistrez les produits achetés : le stock, les lots et le coût unitaire sont mis à jour immédiatement."
        >
            <template #actions>
                <AppButton href="/stocks" variant="secondary" size="sm">
                    <template #icon><ArrowLeft class="size-4" /></template>
                    Retour aux stocks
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

        <AppCard
            title="Bon de réception"
            description="Chaque ligne crée un mouvement entrant tracé dans le journal de stock."
            padding="none"
        >
            <div class="space-y-4 border-b border-line/80 p-5 sm:p-6">
                <div
                    v-for="(line, index) in form.lines"
                    :key="index"
                    class="rounded-2xl border border-line bg-muted-surface/30 p-4"
                >
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <p class="text-[13px] font-semibold text-ink">Ligne {{ index + 1 }}</p>
                        <button
                            v-if="form.lines.length > 1"
                            type="button"
                            class="inline-flex items-center gap-1 text-[11px] font-semibold text-rose-600 transition hover:text-rose-700 disabled:opacity-50"
                            :disabled="form.processing || !props.can.manage"
                            @click="removeLine(index)"
                        >
                            <Trash2 class="size-3.5" />
                            Retirer
                        </button>
                    </div>

                    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                        <AppSelect
                            v-model="line.product_id"
                            label="Produit"
                            :options="productOptions"
                            :error="form.errors[`lines.${index}.product_id`]"
                            :disabled="!props.can.manage"
                        />
                        <AppSelect
                            v-model="line.variant_id"
                            label="Variante"
                            :options="variantOptions(String(line.product_id))"
                            :error="form.errors[`lines.${index}.variant_id`]"
                            :disabled="!props.can.manage"
                        />
                        <AppSelect
                            v-model="line.unit_id"
                            label="Unité"
                            :options="props.options.units"
                            :error="form.errors[`lines.${index}.unit_id`]"
                            :disabled="!props.can.manage"
                        />
                        <AppInput
                            v-model.number="line.quantity"
                            type="number"
                            label="Quantité reçue"
                            :error="form.errors[`lines.${index}.quantity`]"
                            :disabled="!props.can.manage"
                        />
                        <AppInput
                            v-model.number="line.unit_cost_minor"
                            type="number"
                            label="Coût unitaire (minor)"
                            :error="form.errors[`lines.${index}.unit_cost_minor`]"
                            :disabled="!props.can.manage"
                        />
                        <AppInput
                            v-model="line.lot_number"
                            label="Numéro de lot"
                            :error="form.errors[`lines.${index}.lot_number`]"
                            :disabled="!props.can.manage"
                        />
                        <AppInput
                            v-model="line.expiry_date"
                            type="date"
                            label="Date d’expiration"
                            :error="form.errors[`lines.${index}.expiry_date`]"
                            :disabled="!props.can.manage"
                        />
                    </div>
                </div>

                <AppButton
                    variant="secondary"
                    size="sm"
                    :disabled="form.processing || !props.can.manage || form.lines.length >= 50"
                    @click="addLine"
                >
                    <template #icon><Plus class="size-4" /></template>
                    Ajouter une ligne
                </AppButton>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 sm:px-6">
                <AppBadge variant="brand" dot>
                    Réception dans l’établissement actif · {{ form.lines.length }} ligne(s)
                </AppBadge>
                <AppButton size="sm" :loading="form.processing" :disabled="!props.can.manage" @click="submit">
                    <template #icon><PackagePlus class="size-4" /></template>
                    Stocker la marchandise
                </AppButton>
            </div>
        </AppCard>

        <AppCard title="Réceptions enregistrées" description="Derniers bons de réception de l’établissement actif." padding="none">
            <div v-if="props.receipts.length > 0" class="divide-y divide-line/80">
                <div
                    v-for="receipt in props.receipts"
                    :key="receipt.id"
                    class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6"
                >
                    <Boxes class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ receipt.number }}</p>
                        <p class="text-[11px] text-muted">
                            {{ receipt.lines }} ligne(s) · {{ receipt.quantity }} unité(s)
                            <template v-if="receipt.issued_at"> · {{ receipt.issued_at.slice(0, 10) }}</template>
                        </p>
                    </div>
                    <AppBadge variant="success" dot>Stockée</AppBadge>
                </div>
            </div>
            <EmptyState
                v-else
                :icon="PackagePlus"
                title="Aucune réception"
                description="Les marchandises stockées apparaîtront ici avec leur numéro de bon."
            />
        </AppCard>
    </div>
</template>
