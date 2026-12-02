<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import {
    ClipboardList,
    Pause,
    Play,
    Plus,
    Receipt,
    Send,
    Split,
    Trash2,
    Users,
    X,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatDateTime } from '@/lib/utils';
import type { SharedPageProps } from '@/types';

type Option = { value: string | number; label: string; disabled?: boolean };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface PreparationTicket {
    id: number;
    number: string;
    status: string;
    stationName: string;
    stationKind: string;
}

interface OrderItem {
    id: number;
    product_name: string;
    quantity: number;
    notes: string | null;
    status: string;
    unit_price_minor: number;
    total_minor: number;
}

interface OrderRow {
    id: number;
    number: string;
    channel: string;
    status: string;
    customer_name: string | null;
    total_minor: number;
    currency_code: string;
    assigned_server_id: number | null;
    server_name: string | null;
    table_id: number | null;
    table_code: string | null;
    table_name: string | null;
    stock_reserved_at: string | null;
    reservation_lines: number;
    created_at: string | null;
    served_at: string | null;
    items: OrderItem[];
}

interface ProductOption {
    id: number;
    name: string;
    slug: string;
    unit_code: string;
    track_stock: boolean;
    is_available: boolean;
    reason: string | null;
    remaining: number;
}

interface ServerOption {
    id: number;
    name: string;
}

interface IncomingRequestItem {
    product_name: string;
    variant_name: string | null;
    quantity: number;
    unit_price_minor: number;
    total_minor: number;
    notes: string | null;
}

interface IncomingRequest {
    id: number;
    channel: string;
    source: string;
    status: string;
    customer_name: string | null;
    customer_phone: string | null;
    notes: string | null;
    total_minor: number;
    currency_code: string;
    payment_method: string;
    payment_status: string;
    table_code: string | null;
    table_name: string | null;
    created_at: string | null;
    items: IncomingRequestItem[];
}

interface ServiceTable {
    id: number;
    code: string;
    name: string;
}

interface ServiceZone {
    id: number;
    name: string;
    tables: ServiceTable[];
}

const props = defineProps<{
    orders: OrderRow[];
    tickets: Record<string, PreparationTicket[]>;
    incomingRequests: IncomingRequest[];
    products: ProductOption[];
    servers: ServerOption[];
    zones: ServiceZone[];
    currencyCode: string;
    statuses: string[];
    can: { view: boolean; manage: boolean; createSale: boolean };
}>();

const page = usePage<SharedPageProps>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['orders', 'tickets', 'zones', 'incomingRequests'] }),
    { mode: 'rest', background: 'pause' },
);

const createForm = useForm({
    channel: 'dine_in',
    customer_name: '',
    table_id: '' as string | number,
    assigned_server_id: '' as string | number,
    items: [{ product_id: '' as string | number, quantity: 1 as number, notes: '' }],
});

const cancelReasons = ref<Record<number, string>>({});
const requestReasons = ref<Record<number, string>>({});
const noteDrafts = ref<Record<number, string>>({});
const splitTarget = ref<OrderRow | null>(null);
const splitCount = ref(2);
const splitAssignments = ref<Record<number, number>>({});
const splitError = ref<string | null>(null);

const transitions: Record<string, string[]> = {
    pending: ['sent'],
    sent: ['preparing'],
    preparing: ['ready'],
    ready: ['awaiting_payment', 'served'],
    awaiting_payment: ['served'],
    served: [],
    cancelled: [],
};

const statusLabels: Record<string, string> = {
    new: 'Nouvelle',
    pending: 'En attente',
    sent: 'Envoyée',
    preparing: 'En préparation',
    ready: 'Prête',
    handed: 'Remise au service',
    awaiting_payment: 'À encaisser',
    served: 'Servie',
    cancelled: 'Annulée',
};

const channelLabels: Record<string, string> = {
    dine_in: 'Sur place',
    takeaway: 'À emporter',
    delivery: 'Livraison',
};

const sourceLabels: Record<string, string> = {
    qr: 'QR de table',
    kiosk: 'Borne comptoir',
    web: 'En ligne',
};

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.products.map((product) => ({
        value: product.id,
        label: product.is_available
            ? `${product.name} · ${product.unit_code}${product.track_stock ? ` · ${product.remaining} dispo.` : ''}`
            : `${product.name} · Indisponible`,
        disabled: !product.is_available,
    })),
]);

const tableOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucune table' },
    ...props.zones.flatMap((zone) =>
        zone.tables.map((table) => ({ value: table.id, label: `${table.code} — ${table.name}` })),
    ),
]);

const serverOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucun serveur' },
    ...props.servers.map((server) => ({ value: server.id, label: server.name })),
]);

const firstError = computed<string | null>(() => {
    const formMessage = Object.values(createForm.errors).find((value) => typeof value === 'string' && value.length > 0);

    if (typeof formMessage === 'string' && formMessage.length > 0) {
        return formMessage;
    }

    const shared = Object.values(page.props.errors).find((value) => typeof value === 'string' && value.length > 0);

    return typeof shared === 'string' && shared.length > 0 ? shared : null;
});

function statusVariant(status: string): BadgeVariant {
    const variants: Record<string, BadgeVariant> = {
        new: 'info',
        pending: 'neutral',
        sent: 'info',
        preparing: 'warning',
        ready: 'brand',
        handed: 'success',
        awaiting_payment: 'warning',
        served: 'success',
        cancelled: 'danger',
    };

    return variants[status] ?? 'neutral';
}

function statusLabel(status: string): string {
    return statusLabels[status] ?? status;
}

function formatMinor(amount: number, currencyCode: string = props.currencyCode): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currencyCode}`;
}

function addItem(): void {
    createForm.items.push({ product_id: '', quantity: 1, notes: '' });
}

function removeItem(index: number): void {
    if (createForm.items.length > 1) {
        createForm.items.splice(index, 1);
    }
}

function submitCreate(): void {
    createForm.post('/orders', {
        preserveScroll: true,
        onSuccess: () => {
            createForm.reset('customer_name', 'table_id', 'assigned_server_id');
            createForm.items = [{ product_id: '', quantity: 1, notes: '' }];
        },
    });
}

function changeStatus(order: OrderRow, status: string): void {
    const url = status === 'sent' ? `/orders/${order.id}/send` : `/orders/${order.id}/status`;
    const payload = status === 'sent' ? {} : { status };

    router.post(url, payload, { preserveScroll: true });
}

function cancelOrder(order: OrderRow): void {
    router.post(
        `/orders/${order.id}/cancel`,
        { reason: cancelReasons.value[order.id] || 'Annulation depuis le service' },
        { preserveScroll: true },
    );
}

function acceptRequest(request: IncomingRequest): void {
    router.post(`/order-requests/${request.id}/accept`, {}, { preserveScroll: true });
}

function rejectRequest(request: IncomingRequest): void {
    router.post(
        `/order-requests/${request.id}/reject`,
        { reason: requestReasons.value[request.id] ?? 'Demande refusée par le personnel' },
        { preserveScroll: true },
    );
}

function changeServer(order: OrderRow, serverId: string | number): void {    router.post(
        `/orders/${order.id}/server`,
        { server_id: serverId },
        { preserveScroll: true },
    );
}

function saveNotes(order: OrderRow, item: OrderItem): void {
    router.post(
        `/orders/${order.id}/items/${item.id}/notes`,
        { notes: noteDrafts.value[item.id] ?? item.notes ?? '' },
        { preserveScroll: true },
    );
}

function openSplit(order: OrderRow): void {
    splitTarget.value = order;
    splitError.value = null;
    splitCount.value = Math.min(2, order.items.length);
    const assignments: Record<number, number> = {};

    order.items.forEach((item, index) => {
        assignments[item.id] = (index % splitCount.value) + 1;
    });

    splitAssignments.value = assignments;
}

function closeSplit(): void {
    splitTarget.value = null;
    splitError.value = null;
}

function submitSplit(): void {
    const order = splitTarget.value;

    if (order === null) {
        return;
    }

    const parts: Array<{ allocations: Array<{ order_item_id: number; quantity: number }> }> = [];

    for (let part = 1; part <= splitCount.value; part += 1) {
        const allocations = order.items
            .filter((item) => splitAssignments.value[item.id] === part)
            .map((item) => ({ order_item_id: item.id, quantity: item.quantity }));

        if (allocations.length === 0) {
            splitError.value = `La part ${part} ne contient aucune ligne.`;
            return;
        }

        parts.push({ allocations });
    }

    splitError.value = null;

    router.post(
        `/orders/${order.id}/split`,
        { parts },
        {
            preserveScroll: true,
            onSuccess: () => closeSplit(),
        },
    );
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Commandes" />

        <PageHeader
            eyebrow="Service"
            title="Commandes"
            description="Prise de commande, suivi des statuts, affectation du serveur et division en ventes brouillons."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Actualisation automatique</AppBadge>
                <AppButton
                    size="sm"
                    variant="secondary"
                    :aria-label="polling ? 'Suspendre l’actualisation' : 'Reprendre l’actualisation'"
                    @click="polling ? stop() : start()"
                >
                    <template #icon>
                        <Pause v-if="polling" class="size-4" />
                        <Play v-else class="size-4" />
                    </template>
                    {{ polling ? 'Suspendre' : 'Reprendre' }}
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
            v-if="props.can.manage"
            title="Demandes client en attente"
            :description="props.incomingRequests.length === 0
                ? 'Les commandes QR, borne et à emporter arrivent ici avant d’être transformées en commandes.'
                : `${props.incomingRequests.length} demande(s) à confirmer.`"
            padding="none"
            :tone="props.incomingRequests.length > 0 ? 'brand' : 'default'"
        >
            <div v-if="props.incomingRequests.length > 0" class="divide-y divide-line/80">
                <article
                    v-for="request in props.incomingRequests"
                    :key="request.id"
                    class="space-y-3 px-5 py-4 sm:px-6"
                >
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="font-display text-sm font-semibold text-ink">Demande #{{ request.id }}</p>
                                <AppBadge variant="info">{{ sourceLabels[request.source] ?? request.source }}</AppBadge>
                                <AppBadge variant="neutral">{{ channelLabels[request.channel] ?? request.channel }}</AppBadge>
                                <AppBadge v-if="request.table_code" variant="brand">Table {{ request.table_code }}</AppBadge>
                                <AppBadge :variant="request.payment_method === 'online' ? 'warning' : 'neutral'">
                                    {{ request.payment_method === 'online' ? 'Paiement en ligne' : 'Paiement comptoir' }}
                                </AppBadge>
                            </div>
                            <p class="text-xs leading-5 text-muted">
                                <span v-if="request.customer_name">{{ request.customer_name }} · </span>
                                {{ formatMinor(request.total_minor, request.currency_code) }}
                                <span v-if="request.customer_phone"> · {{ request.customer_phone }}</span>
                            </p>
                            <p v-if="request.notes" class="text-xs leading-5 text-muted">{{ request.notes }}</p>
                        </div>
                        <p class="text-[11px] text-muted">{{ formatDateTime(request.created_at) }}</p>
                    </div>

                    <div class="rounded-xl border border-line/80 bg-muted-surface/40 px-3 py-2.5">
                        <p
                            v-for="(item, index) in request.items"
                            :key="index"
                            class="flex items-start justify-between gap-3 py-0.5 text-xs text-ink"
                        >
                            <span class="min-w-0">
                                {{ item.quantity }} × {{ item.product_name }}
                                <span v-if="item.variant_name" class="text-muted"> · {{ item.variant_name }}</span>
                                <span v-if="item.notes" class="block text-[11px] text-muted">{{ item.notes }}</span>
                            </span>
                            <span class="shrink-0 font-semibold tabular-nums">{{ formatMinor(item.total_minor, request.currency_code) }}</span>
                        </p>
                    </div>

                    <div class="grid items-end gap-2 sm:grid-cols-[1fr_auto_auto]">
                        <AppInput
                            v-model="requestReasons[request.id]"
                            label="Motif si refus"
                            placeholder="Ex. rupture de stock"
                        />
                        <AppButton size="sm" variant="danger" @click="rejectRequest(request)">
                            <template #icon><X class="size-4" /></template>
                            Refuser
                        </AppButton>
                        <AppButton size="sm" @click="acceptRequest(request)">
                            <template #icon><Receipt class="size-4" /></template>
                            Accepter et envoyer
                        </AppButton>
                    </div>
                </article>
            </div>
            <EmptyState
                v-else
                :icon="ClipboardList"
                title="Aucune demande en attente"
                description="Activez la commande publique dans les paramètres pour recevoir les commandes QR, borne et à emporter."
            />
        </AppCard>

        <AppCard v-if="props.can.manage" title="Nouvelle commande" description="Les prix et les recettes sont figés à la prise de commande." padding="none">
            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 xl:grid-cols-4">
                <AppSelect v-model="createForm.channel" label="Canal" :options="[
                    { value: 'dine_in', label: 'Sur place' },
                    { value: 'takeaway', label: 'À emporter' },
                    { value: 'delivery', label: 'Livraison' },
                ]" :error="createForm.errors.channel" />
                <AppInput v-model="createForm.customer_name" label="Client (optionnel)" :error="createForm.errors.customer_name" />
                <AppSelect v-model="createForm.table_id" label="Table" :options="tableOptions" :error="createForm.errors.table_id" />
                <AppSelect v-model="createForm.assigned_server_id" label="Serveur" :options="serverOptions" :error="createForm.errors.assigned_server_id" />
            </div>

            <div class="space-y-3 p-5 sm:p-6">
                <div
                    v-for="(item, index) in createForm.items"
                    :key="index"
                    class="grid items-start gap-3 sm:grid-cols-[2fr_1fr_2fr_auto]"
                >
                    <AppSelect
                        v-model="item.product_id"
                        label="Produit"
                        :options="productOptions"
                        :error="createForm.errors[`items.${index}.product_id`]"
                    />
                    <AppInput
                        v-model.number="item.quantity"
                        type="number"
                        label="Quantité"
                        :error="createForm.errors[`items.${index}.quantity`]"
                    />
                    <AppInput
                        v-model="item.notes"
                        label="Instructions"
                        :error="createForm.errors[`items.${index}.notes`]"
                    />
                    <AppButton
                        size="sm"
                        variant="ghost"
                        class="mt-6"
                        :aria-label="`Retirer la ligne ${index + 1}`"
                        :disabled="createForm.items.length === 1"
                        @click="removeItem(index)"
                    >
                        <template #icon><Trash2 class="size-4" /></template>
                    </AppButton>
                </div>

                <AppButton size="sm" variant="secondary" :loading="createForm.processing" @click="submitCreate">
                    <template #icon><Plus class="size-4" /></template>
                    Créer la commande
                </AppButton>
            </div>
            <template #footer>
                <p class="text-xs leading-5 text-muted">
                    La réservation de stock intervient à l’envoi en cuisine, jamais à la création.
                    Les lignes déjà envoyées ne peuvent plus être modifiées.
                </p>
            </template>
        </AppCard>

        <AppCard v-if="splitTarget && props.can.createSale" title="Division de la commande" :description="splitTarget.number" tone="brand" padding="none">
            <div class="space-y-4 p-5 sm:p-6">
                <div class="flex flex-wrap items-center gap-3">
                    <AppSelect
                        v-model="splitCount"
                        label="Nombre de parts"
                        :options="Array.from({ length: Math.max(1, splitTarget.items.length - 1) }, (_, index) => ({
                            value: index + 2,
                            label: `${index + 2} parts`,
                        }))"
                    />
                    <p class="pt-6 text-xs leading-5 text-muted">
                        Chaque ligne est attribuée entièrement à une part. Aucune quantité ne peut être perdue.
                    </p>
                </div>

                <div v-for="item in splitTarget.items" :key="item.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-line px-3 py-2.5">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ item.product_name }}</p>
                        <p class="text-[11px] text-muted">{{ item.quantity }} unité(s) · {{ formatMinor(item.total_minor, splitTarget.currency_code) }}</p>
                    </div>
                    <AppSelect
                        v-model="splitAssignments[item.id]"
                        label="Part"
                        :options="Array.from({ length: splitCount }, (_, index) => ({
                            value: index + 1,
                            label: `Part ${index + 1}`,
                        }))"
                    />
                </div>

                <div
                    v-if="splitError"
                    class="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
                    role="alert"
                >
                    {{ splitError }}
                </div>

                <div class="flex justify-end gap-2">
                    <AppButton size="sm" variant="secondary" @click="closeSplit">Annuler</AppButton>
                    <AppButton size="sm" @click="submitSplit">
                        <template #icon><Split class="size-4" /></template>
                        Créer les ventes brouillons
                    </AppButton>
                </div>
            </div>
        </AppCard>

        <div v-if="props.orders.length > 0" class="grid gap-4 xl:grid-cols-2">
            <AppCard v-for="order in props.orders" :key="order.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ order.number }}</h2>
                        <p class="mt-1 text-xs text-muted">
                            {{ channelLabels[order.channel] ?? order.channel }}
                            <template v-if="order.table_code"> · {{ order.table_code }}</template>
                            <template v-if="order.customer_name"> · {{ order.customer_name }}</template>
                        </p>
                    </div>
                </template>
                <template #actions>
                    <AppBadge :variant="statusVariant(order.status)" dot>{{ statusLabel(order.status) }}</AppBadge>
                </template>

                <div class="space-y-3">
                    <div v-for="item in order.items" :key="item.id" class="rounded-xl border border-line px-3 py-2.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <p class="min-w-0 flex-1 truncate text-[13px] font-semibold text-ink">
                                {{ item.quantity }} × {{ item.product_name }}
                            </p>
                            <span class="text-xs font-medium text-ink">{{ formatMinor(item.total_minor, order.currency_code) }}</span>
                            <AppBadge :variant="statusVariant(item.status)">{{ statusLabel(item.status) }}</AppBadge>
                        </div>
                        <p v-if="item.notes" class="mt-1 text-xs italic text-muted">{{ item.notes }}</p>
                        <div v-if="props.can.manage && order.status === 'pending'" class="mt-2 flex gap-2">
                            <AppInput
                                v-model="noteDrafts[item.id]"
                                :placeholder="item.notes ?? 'Instructions (ex. : sans piment)'"
                                :aria-label="`Instructions pour ${item.product_name}`"
                            />
                            <AppButton size="sm" variant="secondary" @click="saveNotes(order, item)">Enregistrer</AppButton>
                        </div>
                    </div>

                    <div v-if="props.can.manage && !['served', 'cancelled'].includes(order.status)" class="flex flex-wrap items-center gap-2">
                        <AppButton
                            v-for="status in transitions[order.status] ?? []"
                            :key="status"
                            size="sm"
                            :variant="status === 'served' ? 'accent' : 'primary'"
                            @click="changeStatus(order, status)"
                        >
                            <template #icon><Send v-if="status === 'sent'" class="size-4" /><Receipt v-else class="size-4" /></template>
                            {{ status === 'sent' ? 'Envoyer en cuisine' : statusLabel(status) }}
                        </AppButton>

                        <select
                            class="h-9 rounded-lg border border-line bg-raised px-2 text-xs text-ink shadow-sm outline-none focus:border-brand-500"
                            :value="order.assigned_server_id ?? ''"
                            aria-label="Serveur assigné"
                            @change="changeServer(order, ($event.target as HTMLSelectElement).value)"
                        >
                            <option value="">Sans serveur</option>
                            <option v-for="server in props.servers" :key="server.id" :value="server.id">{{ server.name }}</option>
                        </select>

                        <AppButton
                            v-if="props.can.createSale && order.items.length > 1"
                            size="sm"
                            variant="secondary"
                            @click="openSplit(order)"
                        >
                            <template #icon><Split class="size-4" /></template>
                            Diviser
                        </AppButton>
                    </div>

                    <div v-if="props.can.manage && !['served', 'cancelled'].includes(order.status)" class="flex items-center gap-2">
                        <AppInput
                            v-model="cancelReasons[order.id]"
                            placeholder="Motif d’annulation"
                            :aria-label="`Motif d’annulation de ${order.number}`"
                        />
                        <AppButton size="sm" variant="danger" @click="cancelOrder(order)">
                            <template #icon><X class="size-4" /></template>
                            Annuler
                        </AppButton>
                    </div>

                    <div v-if="(props.tickets[order.id] ?? []).length > 0" class="space-y-2 border-t border-line/80 pt-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Bons de préparation</p>
                        <div
                            v-for="ticket in props.tickets[order.id] ?? []"
                            :key="ticket.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg bg-muted-surface px-3 py-2 text-xs"
                        >
                            <span class="font-semibold text-ink">{{ ticket.number }}</span>
                            <span class="text-muted">{{ ticket.stationName }}</span>
                            <AppBadge :variant="statusVariant(ticket.status)">{{ statusLabel(ticket.status) }}</AppBadge>
                        </div>
                    </div>
                </div>

                <template #footer>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
                        <span class="inline-flex items-center gap-1.5">
                            <ClipboardList class="size-3.5" />
                            {{ order.items.length }} ligne(s) · {{ formatMinor(order.total_minor, order.currency_code) }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <Users class="size-3.5" />
                            {{ order.server_name ?? 'Serveur non assigné' }}
                        </span>
                        <span v-if="order.stock_reserved_at" class="inline-flex items-center gap-1.5">
                            Stock réservé · {{ order.reservation_lines }} ligne(s)
                        </span>
                    </div>
                </template>
            </AppCard>
        </div>

        <AppCard v-else title="Aucune commande" description="Les commandes du établissement actif apparaîtront ici.">
            <EmptyState
                :icon="ClipboardList"
                title="Aucune commande en cours"
                description="Créez une commande pour lancer le suivi de service et la réservation de stock."
            />
        </AppCard>
    </div>
</template>
