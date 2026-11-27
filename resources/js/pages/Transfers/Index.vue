<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Plus, Truck, Trash2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info';

interface TransferItem {
    id: number;
    quantity: number;
    received_quantity: number;
    product_name: string;
    unit_code: string;
}

interface Transfer {
    id: number;
    reference: string;
    status: string;
    shipped_at: string | null;
    received_at: string | null;
    from_name: string;
    to_name: string;
    items: TransferItem[];
}

interface DraftItem {
    product_id: string;
    unit_id: string;
    quantity: number;
}

const props = defineProps<{
    transfers: Transfer[];
    options: { establishments: Option[]; products: Option[]; units: Option[] };
    can: { manage: boolean };
}>();

function emptyItem(): DraftItem {
    return { product_id: '', unit_id: '', quantity: 1 };
}

const transferForm = useForm({
    from_establishment_id: '' as string,
    to_establishment_id: '' as string,
    reference: '' as string,
    notes: '' as string,
    items: [emptyItem()] as DraftItem[],
});

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const receivingId = ref<number | null>(null);
const receiptQuantities = ref<Record<number, number>>({});

const firstError = computed<string | null>(() => {
    const errors = Object.values(transferForm.errors).filter(
        (error): error is string => typeof error === 'string' && error.length > 0,
    );

    return errors[0] ?? null;
});

function statusVariant(status: string): BadgeVariant {
    const normalized = status.toLowerCase();

    if (normalized.includes('receive') || normalized.includes('done') || normalized.includes('closed')) {
        return 'success';
    }

    if (normalized.includes('ship') || normalized.includes('transit')) {
        return 'info';
    }

    if (normalized.includes('cancel')) {
        return 'danger';
    }

    return 'warning';
}

function statusLabel(status: string): string {
    return status.replace(/_/g, ' ');
}

function itemVariant(item: TransferItem): BadgeVariant {
    if (item.received_quantity >= item.quantity) {
        return 'success';
    }

    if (item.received_quantity > 0) {
        return 'info';
    }

    return 'warning';
}

function itemLabel(item: TransferItem): string {
    return `${item.received_quantity} / ${item.quantity} ${item.unit_code}`;
}

function addItem(): void {
    transferForm.items.push(emptyItem());
}

function removeItem(index: number): void {
    if (transferForm.items.length > 1) {
        transferForm.items.splice(index, 1);
    }
}

function submitTransfer(): void {
    transferForm.post('/transfers', {
        preserveScroll: true,
        onSuccess: () => {
            transferForm.reset();
            transferForm.items = [emptyItem()];
        },
    });
}

function ship(transfer: Transfer): void {
    router.post(`/transfers/${transfer.id}/ship`, {}, { preserveScroll: true });
}

function toggleReceive(transfer: Transfer): void {
    if (receivingId.value === transfer.id) {
        receivingId.value = null;
        return;
    }

    openReceive(transfer);
}

function openReceive(transfer: Transfer): void {
    receivingId.value = transfer.id;
    const quantities: Record<number, number> = {};

    for (const item of transfer.items) {
        quantities[item.id] = Math.max(item.quantity - item.received_quantity, 0);
    }

    receiptQuantities.value = quantities;
}

function submitReceive(transfer: Transfer): void {
    if (receivingId.value !== transfer.id) {
        return;
    }

    router.post(`/transfers/${transfer.id}/receive`, { quantities: receiptQuantities.value }, {
        preserveScroll: true,
        onSuccess: () => {
            receivingId.value = null;
            receiptQuantities.value = {};
        },
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Transferts" />

        <PageHeader
            eyebrow="Exploitation"
            title="Transferts"
            description="Expédiez des produits entre établissements puis enregistrez les quantités reçues, même partiellement."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Expédition → réception</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Nouveau transfert" description="Ajoutez une ou plusieurs lignes avant l’expédition." padding="none">
            <div class="space-y-4 border-b border-line/80 p-5 sm:p-6">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <AppSelect v-model="transferForm.from_establishment_id" label="Établissement source" :options="props.options.establishments" :error="transferForm.errors.from_establishment_id" :disabled="!props.can.manage" />
                    <AppSelect v-model="transferForm.to_establishment_id" label="Établissement destination" :options="props.options.establishments" :error="transferForm.errors.to_establishment_id" :disabled="!props.can.manage" />
                    <AppInput v-model="transferForm.reference" label="Référence" :error="transferForm.errors.reference" :disabled="!props.can.manage" />
                    <AppInput v-model="transferForm.notes" label="Notes" :error="transferForm.errors.notes" :disabled="!props.can.manage" />
                </div>

                <div class="space-y-3">
                    <div
                        v-for="(item, index) in transferForm.items"
                        :key="index"
                        class="grid gap-3 rounded-xl border border-line bg-muted-surface/40 p-3 sm:grid-cols-[1.4fr_0.8fr_0.6fr_auto]"
                    >
                        <AppSelect v-model="item.product_id" :label="`Produit ${index + 1}`" :options="productOptions" :error="transferForm.errors[`items.${index}.product_id`]" :disabled="!props.can.manage" />
                        <AppSelect v-model="item.unit_id" :label="`Unité ${index + 1}`" :options="props.options.units" :error="transferForm.errors[`items.${index}.unit_id`]" :disabled="!props.can.manage" />
                        <AppInput v-model="item.quantity" type="number" :label="`Quantité ${index + 1}`" :error="transferForm.errors[`items.${index}.quantity`]" :disabled="!props.can.manage" />
                        <div class="flex items-end">
                            <AppButton size="sm" variant="ghost" :disabled="!props.can.manage || transferForm.items.length === 1" @click="removeItem(index)">
                                <template #icon><Trash2 class="size-4" /></template>
                            </AppButton>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <AppButton size="sm" variant="secondary" :disabled="!props.can.manage" @click="addItem">
                        <template #icon><Plus class="size-4" /></template>
                        Ajouter une ligne
                    </AppButton>
                    <AppButton size="sm" :loading="transferForm.processing" :disabled="!props.can.manage" @click="submitTransfer">
                        <template #icon><Check class="size-4" /></template>
                        Créer le transfert
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <AppCard title="Transferts" description="Suivi des expéditions et des réceptions partielles." padding="none">
            <div v-if="props.transfers.length > 0" class="divide-y divide-line/80">
                <div v-for="transfer in props.transfers" :key="transfer.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <Truck class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ transfer.reference }}</p>
                            <p class="text-[11px] text-muted">
                                {{ transfer.from_name }} → {{ transfer.to_name }}
                                <template v-if="transfer.shipped_at"> · expédié le {{ transfer.shipped_at.slice(0, 10) }}</template>
                                <template v-if="transfer.received_at"> · reçu le {{ transfer.received_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <AppBadge :variant="statusVariant(transfer.status)" dot>{{ statusLabel(transfer.status) }}</AppBadge>
                        <AppButton
                            v-if="!transfer.shipped_at"
                            size="sm"
                            variant="secondary"
                            :disabled="!props.can.manage"
                            @click="ship(transfer)"
                        >
                            <template #icon><Truck class="size-4" /></template>
                            Expédier
                        </AppButton>
                        <AppButton
                            v-if="transfer.shipped_at"
                            size="sm"
                            variant="ghost"
                            :disabled="!props.can.manage"
                            @click="toggleReceive(transfer)"
                        >
                            <template #icon><Check class="size-4" /></template>
                            Réceptionner
                        </AppButton>
                    </div>

                    <div class="space-y-1.5 pl-7">
                        <div
                            v-for="item in transfer.items"
                            :key="item.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-muted-surface px-2.5 py-1.5 text-[11px]"
                        >
                            <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ item.product_name }}</span>
                            <AppBadge :variant="itemVariant(item)">{{ itemLabel(item) }}</AppBadge>
                            <label v-if="receivingId === transfer.id" class="flex items-center gap-2 text-muted">
                                reçu :
                                <span class="w-24">
                                    <AppInput v-model="receiptQuantities[item.id]" type="number" :disabled="!props.can.manage" />
                                </span>
                            </label>
                        </div>
                    </div>

                    <div v-if="receivingId === transfer.id" class="flex justify-end pl-7">
                        <AppButton size="sm" :disabled="!props.can.manage" @click="submitReceive(transfer)">
                            <template #icon><Check class="size-4" /></template>
                            Valider la réception
                        </AppButton>
                    </div>
                </div>
            </div>
            <EmptyState v-else :icon="Truck" title="Aucun transfert" description="Créez un transfert pour déplacer du stock entre établissements." />
        </AppCard>
    </div>
</template>
