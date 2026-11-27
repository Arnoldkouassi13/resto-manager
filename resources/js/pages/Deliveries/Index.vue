<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm, usePoll, usePage } from '@inertiajs/vue3';
import {
    ClipboardList,
    MapPin,
    Pause,
    Phone,
    Play,
    Plus,
    Receipt,
    Truck,
    UserRound,
    X,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import type { SharedPageProps } from '@/types';

type Option = { value: string | number; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface DeliveryEvent {
    id: number;
    fromStatus: string | null;
    toStatus: string;
    changedAt: string;
    metadata: Record<string, unknown>;
}

interface DeliveryRow {
    id: number;
    number: string;
    status: string;
    orderNumber: string;
    orderStatus: string;
    customerName: string | null;
    customerPhone: string | null;
    address: string;
    notes: string | null;
    totalMinor: number;
    amountToRemitMinor: number;
    currencyCode: string;
    zoneName: string | null;
    driverName: string | null;
    expectedAt: string | null;
    assignedAt: string | null;
    pickedUpAt: string | null;
    onTheWayAt: string | null;
    deliveredAt: string | null;
    cancelledAt: string | null;
    createdAt: string;
    history: DeliveryEvent[];
}

interface AvailableOrder {
    id: number;
    number: string;
    customerName: string | null;
    totalMinor: number;
}

interface Driver {
    id: number;
    name: string;
    position: string | null;
}

const props = defineProps<{
    deliveries: DeliveryRow[];
    availableOrders: AvailableOrder[];
    zones: Array<{ id: number; name: string }>;
    drivers: Driver[];
    currencyCode: string;
    statuses: string[];
    transitions: Record<string, string[]>;
    can: { view: boolean; manage: boolean };
}>();

const page = usePage<SharedPageProps>();

const { polling, start, stop } = usePoll(
    6000,
    () => ({ only: ['deliveries', 'availableOrders'] }),
    { mode: 'rest', background: 'pause' },
);

const form = useForm({
    order_id: '' as string | number,
    zone_id: '' as string | number,
    driver_employee_id: '' as string | number,
    customer_name: '',
    customer_phone: '',
    address: '',
    notes: '',
    expected_at: '',
});

const assignmentDrafts = ref<Record<number, string | number>>({});
const cancelReasons = ref<Record<number, string>>({});

const statusLabels: Record<string, string> = {
    to_assign: 'À affecter',
    assigned: 'Livreur affecté',
    picked_up: 'Retirée en cuisine',
    on_the_way: 'En route',
    delivered: 'Livrée',
    cancelled: 'Annulée',
};

const statusVariants: Record<string, BadgeVariant> = {
    to_assign: 'warning',
    assigned: 'info',
    picked_up: 'brand',
    on_the_way: 'brand',
    delivered: 'success',
    cancelled: 'danger',
};

const orderStatusLabels: Record<string, string> = {
    pending: 'En attente',
    sent: 'Envoyée',
    preparing: 'En préparation',
    ready: 'Prête',
    awaiting_payment: 'En attente de paiement',
    served: 'Servie',
    cancelled: 'Annulée',
};

const actionLabels: Record<string, string> = {
    picked_up: 'Retirée en cuisine',
    on_the_way: 'Mettre en route',
    delivered: 'Marquer livrée',
};

const orderOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une commande à livrer' },
    ...props.availableOrders.map((order) => ({
        value: order.id,
        label: `${order.number} · ${formatMinor(order.totalMinor, props.currencyCode)}`,
    })),
]);

const zoneOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucune zone' },
    ...props.zones.map((zone) => ({ value: zone.id, label: zone.name })),
]);

const driverOptions = computed<Option[]>(() => [
    { value: '', label: 'Affecter plus tard' },
    ...props.drivers.map((driver) => ({
        value: driver.id,
        label: driver.position === null ? driver.name : `${driver.name} · ${driver.position}`,
    })),
]);

const firstError = computed<string | null>(() => {
    const formMessage = Object.values(form.errors).find((value) => typeof value === 'string' && value.length > 0);
    const shared = Object.values(page.props.errors).find((value) => typeof value === 'string' && value.length > 0);

    if (typeof formMessage === 'string' && formMessage.length > 0) {
        return formMessage;
    }

    return typeof shared === 'string' && shared.length > 0 ? shared : null;
});

function formatMinor(amount: number, currencyCode: string = props.currencyCode): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currencyCode}`;
}

function formatDate(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(value));
}

function statusVariant(status: string): BadgeVariant {
    return statusVariants[status] ?? 'neutral';
}

function submitCreate(): void {
    form.post('/deliveries', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('order_id', 'zone_id', 'driver_employee_id', 'customer_name', 'customer_phone', 'address', 'notes', 'expected_at');
        },
    });
}

function assignDriver(delivery: DeliveryRow): void {
    const employeeId = assignmentDrafts.value[delivery.id];

    if (employeeId === undefined || employeeId === '') {
        return;
    }

    router.post(`/deliveries/${delivery.id}/assign`, { employee_id: employeeId }, { preserveScroll: true });
}

function changeStatus(delivery: DeliveryRow, status: string): void {
    router.post(`/deliveries/${delivery.id}/status`, { status }, { preserveScroll: true });
}

function cancelDelivery(delivery: DeliveryRow): void {
    router.post(
        `/deliveries/${delivery.id}/cancel`,
        { reason: cancelReasons.value[delivery.id] || 'Livraison annulée' },
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Livraisons" />

        <PageHeader
            eyebrow="Service"
            title="Livraisons"
            description="Préparez les courses, affectez le livreur et suivez chaque commande jusqu’à la livraison. Le montant indiqué reste à remettre par le livreur."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Suivi en direct</AppBadge>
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
            title="Nouvelle livraison"
            description="Une commande en livraison ne peut être suivie qu’une seule fois."
            padding="none"
        >
            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 xl:grid-cols-4">
                <AppSelect v-model="form.order_id" label="Commande" :options="orderOptions" :error="form.errors.order_id" required />
                <AppInput v-model="form.customer_name" label="Client" :error="form.errors.customer_name" />
                <AppInput v-model="form.customer_phone" label="Téléphone" inputmode="tel" :error="form.errors.customer_phone" />
                <AppInput v-model="form.address" label="Adresse de livraison" :error="form.errors.address" required />
            </div>
            <div class="grid gap-4 p-5 sm:p-6 xl:grid-cols-4">
                <AppSelect v-model="form.zone_id" label="Zone / quartier" :options="zoneOptions" :error="form.errors.zone_id" />
                <AppSelect v-model="form.driver_employee_id" label="Livreur" :options="driverOptions" :error="form.errors.driver_employee_id" />
                <AppInput v-model="form.expected_at" type="datetime-local" label="Heure prévue" :error="form.errors.expected_at" />
                <AppInput v-model="form.notes" label="Instructions" :error="form.errors.notes" />
            </div>
            <template #footer>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs leading-5 text-muted">
                        Le montant à remettre est repris de la commande. Aucun paiement n’est confirmé par la livraison.
                    </p>
                    <AppButton size="sm" :loading="form.processing" :disabled="props.availableOrders.length === 0" @click="submitCreate">
                        <template #icon><Plus class="size-4" /></template>
                        Créer la livraison
                    </AppButton>
                </div>
            </template>
        </AppCard>

        <div v-if="props.deliveries.length > 0" class="grid gap-4 xl:grid-cols-2">
            <AppCard v-for="delivery in props.deliveries" :key="delivery.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ delivery.number }}</h2>
                        <p class="mt-1 text-xs text-muted">
                            Commande {{ delivery.orderNumber }} · {{ orderStatusLabels[delivery.orderStatus] ?? delivery.orderStatus }}
                        </p>
                    </div>
                </template>
                <template #actions>
                    <AppBadge :variant="statusVariant(delivery.status)" dot>
                        {{ statusLabels[delivery.status] ?? delivery.status }}
                    </AppBadge>
                </template>

                <div class="space-y-3">
                    <div class="rounded-xl border border-line bg-muted-surface/40 px-3 py-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Montant à remettre</p>
                        <p class="mt-1 font-display text-lg font-semibold text-ink">
                            {{ formatMinor(delivery.amountToRemitMinor, delivery.currencyCode) }}
                        </p>
                        <p v-if="delivery.driverName" class="mt-1 inline-flex items-center gap-1.5 text-xs text-muted">
                            <UserRound class="size-3.5" />
                            {{ delivery.driverName }}
                        </p>
                    </div>

                    <div class="grid gap-2 text-xs text-muted">
                        <p v-if="delivery.customerName" class="inline-flex items-center gap-1.5">
                            <UserRound class="size-3.5" />
                            {{ delivery.customerName }}
                        </p>
                        <p class="inline-flex items-start gap-1.5">
                            <MapPin class="mt-0.5 size-3.5 shrink-0" />
                            <span>{{ delivery.address }}</span>
                        </p>
                        <p v-if="delivery.customerPhone" class="inline-flex items-center gap-1.5">
                            <Phone class="size-3.5" />
                            {{ delivery.customerPhone }}
                        </p>
                        <p v-if="delivery.zoneName" class="inline-flex items-center gap-1.5">
                            <Truck class="size-3.5" />
                            Zone {{ delivery.zoneName }}
                        </p>
                        <p v-if="delivery.expectedAt" class="inline-flex items-center gap-1.5">
                            <ClipboardList class="size-3.5" />
                            Prévue le {{ formatDate(delivery.expectedAt) }}
                        </p>
                        <p v-if="delivery.notes" class="italic">{{ delivery.notes }}</p>
                    </div>

                    <div v-if="props.can.manage && delivery.status === 'to_assign'" class="flex items-center gap-2">
                        <select
                            class="h-9 min-w-0 flex-1 rounded-lg border border-line bg-raised px-2 text-xs text-ink shadow-sm outline-none focus:border-brand-500"
                            :value="assignmentDrafts[delivery.id] ?? ''"
                            aria-label="Livreur à affecter"
                            @change="assignmentDrafts[delivery.id] = ($event.target as HTMLSelectElement).value"
                        >
                            <option value="">Choisir un livreur</option>
                            <option v-for="driver in props.drivers" :key="driver.id" :value="driver.id">{{ driver.name }}</option>
                        </select>
                        <AppButton size="sm" @click="assignDriver(delivery)">
                            <template #icon><UserRound class="size-4" /></template>
                            Affecter
                        </AppButton>
                    </div>

                    <div v-if="props.can.manage && (props.transitions[delivery.status] ?? []).length > 0" class="flex flex-wrap items-center gap-2">
                        <AppButton
                            v-for="status in props.transitions[delivery.status] ?? []"
                            :key="status"
                            size="sm"
                            :variant="status === 'delivered' ? 'accent' : 'primary'"
                            @click="changeStatus(delivery, status)"
                        >
                            <template #icon><Receipt class="size-4" /></template>
                            {{ actionLabels[status] ?? statusLabels[status] ?? status }}
                        </AppButton>
                    </div>

                    <div v-if="props.can.manage && !['delivered', 'cancelled'].includes(delivery.status)" class="flex items-center gap-2">
                        <AppInput
                            v-model="cancelReasons[delivery.id]"
                            placeholder="Motif d’annulation"
                            :aria-label="`Motif d’annulation de ${delivery.number}`"
                        />
                        <AppButton size="sm" variant="danger" @click="cancelDelivery(delivery)">
                            <template #icon><X class="size-4" /></template>
                            Annuler
                        </AppButton>
                    </div>

                    <div v-if="delivery.history.length > 0" class="space-y-2 border-t border-line/80 pt-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Suivi</p>
                        <div
                            v-for="event in [...delivery.history].reverse()"
                            :key="event.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg bg-muted-surface px-3 py-2 text-xs"
                        >
                            <AppBadge :variant="statusVariant(event.toStatus)">
                                {{ statusLabels[event.toStatus] ?? event.toStatus }}
                            </AppBadge>
                            <span class="text-muted">{{ formatDate(event.changedAt) }}</span>
                            <span v-if="typeof event.metadata.reason === 'string'" class="text-muted">
                                {{ event.metadata.reason }}
                            </span>
                        </div>
                    </div>
                </div>
            </AppCard>
        </div>

        <AppCard v-else title="Aucune livraison" description="Les livraisons de l’établissement actif apparaîtront ici.">
            <EmptyState
                :icon="Truck"
                title="Aucune livraison en cours"
                description="Créez une commande en livraison depuis les commandes, puis préparez sa course ici."
            />
        </AppCard>
    </div>
</template>
