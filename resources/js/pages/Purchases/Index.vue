<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, PackageCheck, Plus, Receipt, ShoppingCart, Trash2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import type { SharedPageProps } from '@/types';

type Option = { value: string; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info';

interface OrderItem {
    id: number;
    product_id: number;
    product_name: string;
    unit_code: string;
    quantity: number;
    received_quantity: number;
    unit_price_minor: number;
}

interface PurchaseOrder {
    id: number;
    supplier_id: number;
    supplier_name: string;
    establishment_id: number;
    establishment_name: string;
    reference: string;
    status: string;
    currency_code: string;
    ordered_at: string | null;
    items: OrderItem[];
}

interface ReceiptItem {
    id: number;
    product_name: string;
    unit_code: string;
    quantity: number;
    unit_price_minor: number;
    lot_number: string;
    expiry_date: string | null;
}

interface PurchaseReceipt {
    id: number;
    order_id: number;
    order_reference: string;
    supplier_name: string;
    reference: string;
    received_at: string | null;
    notes: string | null;
    items: ReceiptItem[];
}

interface DraftOrderItem {
    product_id: string;
    unit_id: string;
    quantity: number;
    unit_price_minor: number;
}

interface DraftReceiptItem {
    order_item_id: number;
    product_id: string;
    unit_id: string;
    quantity: number;
    unit_price_minor: number;
    lot_number: string;
    expiry_date: string;
}

const props = defineProps<{
    orders: PurchaseOrder[];
    receipts: PurchaseReceipt[];
    options: {
        suppliers: Option[];
        establishments: Option[];
        products: Option[];
        units: Option[];
    };
    can: { view: boolean; manage: boolean };
}>();

const page = usePage<SharedPageProps>();
const currency = computed(
    () => page.props.establishment?.currency ?? page.props.tenant?.currency ?? page.props.app.currency,
);

function emptyOrderItem(): DraftOrderItem {
    return { product_id: '', unit_id: '', quantity: 1, unit_price_minor: 0 };
}

const orderForm = useForm({
    supplier_id: '' as string,
    establishment_id: '' as string,
    reference: '' as string,
    currency_code: currency.value,
    items: [emptyOrderItem()] as DraftOrderItem[],
});

const receiveForm = useForm({
    reference: '' as string,
    notes: '' as string,
    items: [] as DraftReceiptItem[],
});

const receivingOrderId = ref<number | null>(null);
const receivingOrder = computed<PurchaseOrder | null>(
    () => props.orders.find((order) => order.id === receivingOrderId.value) ?? null,
);

const supplierOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un fournisseur' },
    ...props.options.suppliers,
]);

const establishmentOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un établissement' },
    ...props.options.establishments,
]);

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const firstError = computed<string | null>(() => {
    const errors = [
        ...Object.values(orderForm.errors),
        ...Object.values(receiveForm.errors),
    ].filter((error): error is string => typeof error === 'string' && error.length > 0);

    return errors[0] ?? null;
});

function formatMinor(amount: number, currencyCode: string): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currencyCode}`;
}

function statusVariant(status: string): BadgeVariant {
    const normalized = status.toLowerCase();

    if (normalized.includes('receive') || normalized.includes('done') || normalized.includes('closed')) {
        return 'success';
    }

    if (normalized.includes('place') || normalized.includes('order') || normalized.includes('sent')) {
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

function canPlace(status: string): boolean {
    const normalized = status.toLowerCase();

    return !['placed', 'received', 'done', 'closed', 'cancelled', 'canceled'].includes(normalized);
}

function canReceive(status: string): boolean {
    const normalized = status.toLowerCase();

    return !['draft', 'received', 'done', 'closed', 'cancelled', 'canceled'].includes(normalized);
}

function addOrderItem(): void {
    orderForm.items.push(emptyOrderItem());
}

function removeOrderItem(index: number): void {
    if (orderForm.items.length > 1) {
        orderForm.items.splice(index, 1);
    }
}

function submitOrder(): void {
    orderForm.post('/purchases/orders', {
        preserveScroll: true,
        onSuccess: () => {
            orderForm.reset();
            orderForm.items = [emptyOrderItem()];
        },
    });
}

function placeOrder(order: PurchaseOrder): void {
    router.post(`/purchases/orders/${order.id}/place`, {}, { preserveScroll: true });
}

function unitIdForCode(unitCode: string): string {
    return props.options.units.find((unit) => unit.label === unitCode)?.value ?? '';
}

function openReceive(order: PurchaseOrder): void {
    receivingOrderId.value = order.id;
    receiveForm.reference = '';
    receiveForm.notes = '';
    receiveForm.items = order.items.map((item) => ({
        order_item_id: item.id,
        product_id: String(item.product_id),
        unit_id: unitIdForCode(item.unit_code),
        quantity: Math.max(item.quantity - item.received_quantity, 0),
        unit_price_minor: item.unit_price_minor,
        lot_number: '',
        expiry_date: '',
    }));
}

function toggleReceive(order: PurchaseOrder): void {
    if (receivingOrderId.value === order.id) {
        receivingOrderId.value = null;
        receiveForm.reset();
        return;
    }

    openReceive(order);
}

function submitReceive(): void {
    if (receivingOrderId.value === null) {
        return;
    }

    receiveForm.post(`/purchases/orders/${receivingOrderId.value}/receive`, {
        preserveScroll: true,
        onSuccess: () => {
            receivingOrderId.value = null;
            receiveForm.reset();
        },
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Achats" />

        <PageHeader
            eyebrow="Exploitation"
            title="Achats"
            description="Commandes fournisseurs, réceptions partielles et traçabilité des lots reçus."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Commande → réception → stock</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Nouvelle commande" description="Sélectionnez le fournisseur, l’établissement de livraison et les lignes à commander." padding="none">
            <div class="space-y-4 border-b border-line/80 p-5 sm:p-6">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <AppSelect v-model="orderForm.supplier_id" label="Fournisseur" :options="supplierOptions" :error="orderForm.errors.supplier_id" :disabled="!props.can.manage" />
                    <AppSelect v-model="orderForm.establishment_id" label="Établissement" :options="establishmentOptions" :error="orderForm.errors.establishment_id" :disabled="!props.can.manage" />
                    <AppInput v-model="orderForm.reference" label="Référence" :error="orderForm.errors.reference" :disabled="!props.can.manage" />
                    <AppInput v-model="orderForm.currency_code" label="Devise" :error="orderForm.errors.currency_code" :disabled="!props.can.manage" />
                </div>

                <div class="space-y-3">
                    <div
                        v-for="(item, index) in orderForm.items"
                        :key="index"
                        class="grid gap-3 rounded-xl border border-line bg-muted-surface/40 p-3 sm:grid-cols-[1.4fr_0.8fr_0.6fr_0.8fr_auto]"
                    >
                        <AppSelect v-model="item.product_id" :label="`Produit ${index + 1}`" :options="productOptions" :error="orderForm.errors[`items.${index}.product_id`]" :disabled="!props.can.manage" />
                        <AppSelect v-model="item.unit_id" :label="`Unité ${index + 1}`" :options="props.options.units" :error="orderForm.errors[`items.${index}.unit_id`]" :disabled="!props.can.manage" />
                        <AppInput v-model="item.quantity" type="number" :label="`Quantité ${index + 1}`" :error="orderForm.errors[`items.${index}.quantity`]" :disabled="!props.can.manage" />
                        <AppInput v-model="item.unit_price_minor" type="number" :label="`Prix unitaire (minor) ${index + 1}`" :error="orderForm.errors[`items.${index}.unit_price_minor`]" :disabled="!props.can.manage" />
                        <div class="flex items-end">
                            <AppButton size="sm" variant="ghost" :disabled="!props.can.manage || orderForm.items.length === 1" @click="removeOrderItem(index)">
                                <template #icon><Trash2 class="size-4" /></template>
                            </AppButton>
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <AppButton size="sm" variant="secondary" :disabled="!props.can.manage" @click="addOrderItem">
                        <template #icon><Plus class="size-4" /></template>
                        Ajouter une ligne
                    </AppButton>
                    <AppButton size="sm" :loading="orderForm.processing" :disabled="!props.can.manage" @click="submitOrder">
                        <template #icon><Plus class="size-4" /></template>
                        Créer la commande
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <AppCard title="Commandes" description="Les commandes sont soldées par une ou plusieurs réceptions." padding="none">
            <div v-if="props.orders.length > 0" class="divide-y divide-line/80">
                <div v-for="order in props.orders" :key="order.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <ShoppingCart class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ order.reference }}</p>
                            <p class="text-[11px] text-muted">
                                {{ order.supplier_name }} · {{ order.establishment_name }}
                                <template v-if="order.ordered_at"> · commandé le {{ order.ordered_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <AppBadge :variant="statusVariant(order.status)" dot>{{ statusLabel(order.status) }}</AppBadge>
                        <AppButton
                            v-if="canPlace(order.status)"
                            size="sm"
                            variant="secondary"
                            :disabled="!props.can.manage"
                            @click="placeOrder(order)"
                        >
                            <template #icon><Check class="size-4" /></template>
                            Valider la commande
                        </AppButton>
                        <AppButton
                            v-if="canReceive(order.status)"
                            size="sm"
                            variant="ghost"
                            :disabled="!props.can.manage"
                            @click="toggleReceive(order)"
                        >
                            <template #icon><PackageCheck class="size-4" /></template>
                            Réceptionner
                        </AppButton>
                    </div>

                    <div class="space-y-1.5 pl-7">
                        <div
                            v-for="item in order.items"
                            :key="item.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-muted-surface px-2.5 py-1.5 text-[11px]"
                        >
                            <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ item.product_name }}</span>
                            <span class="text-muted">{{ item.quantity }} {{ item.unit_code }} · reçu {{ item.received_quantity }}</span>
                            <span class="font-medium text-ink">{{ formatMinor(item.unit_price_minor, order.currency_code) }}</span>
                        </div>
                    </div>

                    <div v-if="receivingOrderId === order.id" class="space-y-3 rounded-xl border border-brand-200 bg-brand-50/50 p-3 dark:border-brand-900/60 dark:bg-brand-950/20">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <AppInput v-model="receiveForm.reference" label="Référence de réception" :error="receiveForm.errors.reference" :disabled="!props.can.manage" />
                            <AppInput v-model="receiveForm.notes" label="Notes" :error="receiveForm.errors.notes" :disabled="!props.can.manage" />
                        </div>
                        <div
                            v-for="(item, index) in receiveForm.items"
                            :key="item.order_item_id"
                            class="grid gap-3 rounded-lg border border-line bg-raised p-3 sm:grid-cols-2 xl:grid-cols-4"
                        >
                            <div class="flex items-center text-[13px] font-medium text-ink">
                                {{ receivingOrder?.items.find((orderItem) => orderItem.id === item.order_item_id)?.product_name ?? `Ligne ${index + 1}` }}
                            </div>
                            <AppSelect v-model="item.unit_id" :label="`Unité ${index + 1}`" :options="props.options.units" :error="receiveForm.errors[`items.${index}.unit_id`]" :disabled="!props.can.manage" />
                            <AppInput v-model="item.quantity" type="number" :label="`Quantité reçue ${index + 1}`" :error="receiveForm.errors[`items.${index}.quantity`]" :disabled="!props.can.manage" />
                            <AppInput v-model="item.unit_price_minor" type="number" :label="`Prix unitaire (minor) ${index + 1}`" :error="receiveForm.errors[`items.${index}.unit_price_minor`]" :disabled="!props.can.manage" />
                            <AppInput v-model="item.lot_number" :label="`Lot ${index + 1}`" :error="receiveForm.errors[`items.${index}.lot_number`]" :disabled="!props.can.manage" />
                            <AppInput v-model="item.expiry_date" type="date" :label="`Expiration ${index + 1}`" :error="receiveForm.errors[`items.${index}.expiry_date`]" :disabled="!props.can.manage" />
                        </div>
                        <div class="flex justify-end">
                            <AppButton size="sm" :loading="receiveForm.processing" :disabled="!props.can.manage" @click="submitReceive">
                                <template #icon><Check class="size-4" /></template>
                                Valider la réception
                            </AppButton>
                        </div>
                    </div>
                </div>
            </div>
            <EmptyState v-else :icon="ShoppingCart" title="Aucune commande" description="Créez une commande puis validez-la avant de la réceptionner." />
        </AppCard>

        <AppCard title="Réceptions" description="Détail des articles reçus, lots et dates d’expiration." padding="none">
            <div v-if="props.receipts.length > 0" class="divide-y divide-line/80">
                <div v-for="receipt in props.receipts" :key="receipt.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <Receipt class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ receipt.reference }}</p>
                            <p class="text-[11px] text-muted">
                                Commande {{ receipt.order_reference }} · {{ receipt.supplier_name }}
                                <template v-if="receipt.received_at"> · reçu le {{ receipt.received_at.slice(0, 10) }}</template>
                            </p>
                            <p v-if="receipt.notes" class="text-[11px] text-muted">{{ receipt.notes }}</p>
                        </div>
                        <AppBadge variant="success" dot>{{ receipt.items.length }} ligne(s)</AppBadge>
                    </div>
                    <div class="space-y-1.5 pl-7">
                        <div
                            v-for="item in receipt.items"
                            :key="item.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-muted-surface px-2.5 py-1.5 text-[11px]"
                        >
                            <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ item.product_name }}</span>
                            <span class="text-muted">{{ item.quantity }} {{ item.unit_code }} · lot {{ item.lot_number || '—' }}</span>
                            <span v-if="item.expiry_date" class="text-muted">expire le {{ item.expiry_date.slice(0, 10) }}</span>
                            <span class="font-medium text-ink">{{ formatMinor(item.unit_price_minor, currency) }}</span>
                        </div>
                    </div>
                </div>
            </div>
            <EmptyState v-else :icon="Receipt" title="Aucune réception" description="Les bons de réception apparaîtront ici après validation." />
        </AppCard>
    </div>
</template>
