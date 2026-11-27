<script setup lang="ts">
import { computed } from 'vue';
import { Head, router, usePoll } from '@inertiajs/vue3';
import {
    Ban,
    ChefHat,
    ClipboardList,
    Clock3,
    Pause,
    Play,
    Send,
    Wine,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface PreparationItem {
    productName: string;
    quantity: number;
    status: string;
    notes: string | null;
}

interface PreparationTicket {
    id: number;
    number: string;
    status: string;
    stationName: string;
    orderId: number;
    orderNumber: string;
    orderStatus: string;
    tableCode: string | null;
    serverName: string | null;
    elapsedSeconds: number;
    receivedAt: string | null;
    startedAt: string | null;
    readyAt: string | null;
    handedAt: string | null;
    items: PreparationItem[];
}

const props = defineProps<{
    kind: 'kitchen' | 'bar';
    tickets: PreparationTicket[];
    statuses: string[];
    can: { manage: boolean };
}>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['tickets'] }),
    { mode: 'rest', background: 'pause' },
);

const title = computed(() => (props.kind === 'kitchen' ? 'Cuisine' : 'Bar'));
const description = computed(() => props.kind === 'kitchen'
    ? 'Bons de préparation routés vers les postes cuisine actifs.'
    : 'Bons de préparation routés vers les postes bar actifs.');

const statusLabels: Record<string, string> = {
    new: 'Nouvelle',
    pending: 'En attente',
    preparing: 'En préparation',
    ready: 'Prête',
    handed: 'Remise au service',
    cancelled: 'Annulée',
};

const transitions: Record<string, string[]> = {
    new: ['pending', 'preparing'],
    pending: ['preparing'],
    preparing: ['ready'],
    ready: ['handed'],
    handed: [],
    cancelled: [],
};

function statusVariant(status: string): BadgeVariant {
    const variants: Record<string, BadgeVariant> = {
        new: 'info',
        pending: 'neutral',
        preparing: 'warning',
        ready: 'success',
        handed: 'brand',
        cancelled: 'danger',
    };

    return variants[status] ?? 'neutral';
}

function statusLabel(status: string): string {
    return statusLabels[status] ?? status;
}

function elapsedLabel(seconds: number): string {
    const safeSeconds = Math.max(0, Math.floor(seconds));
    const minutes = Math.floor(safeSeconds / 60);
    const remainder = safeSeconds % 60;

    return `${String(minutes).padStart(2, '0')}:${String(remainder).padStart(2, '0')}`;
}

function transition(ticket: PreparationTicket, status: string): void {
    const url = props.kind === 'kitchen'
        ? `/kitchen/tickets/${ticket.id}/status`
        : `/bar/tickets/${ticket.id}/status`;

    router.post(url, { status }, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head :title="title" />

        <PageHeader
            eyebrow="Service"
            :title="title"
            :description="description"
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

        <div v-if="props.tickets.length > 0" class="grid gap-4 lg:grid-cols-2 2xl:grid-cols-3">
            <AppCard v-for="ticket in props.tickets" :key="ticket.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ ticket.number }}</h2>
                        <p class="mt-1 text-xs text-muted">
                            {{ ticket.stationName }} · {{ ticket.orderNumber }}
                            <template v-if="ticket.tableCode"> · {{ ticket.tableCode }}</template>
                        </p>
                    </div>
                </template>
                <template #actions>
                    <AppBadge :variant="statusVariant(ticket.status)" dot>{{ statusLabel(ticket.status) }}</AppBadge>
                </template>

                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
                        <span class="inline-flex items-center gap-1.5">
                            <Clock3 class="size-3.5" />
                            {{ elapsedLabel(ticket.elapsedSeconds) }}
                        </span>
                        <span v-if="ticket.serverName">{{ ticket.serverName }}</span>
                        <span>Commande : {{ statusLabel(ticket.orderStatus) }}</span>
                    </div>

                    <div
                        v-for="(item, index) in ticket.items"
                        :key="index"
                        class="rounded-xl border border-line px-3 py-2.5"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <p class="min-w-0 flex-1 text-[13px] font-semibold text-ink">
                                {{ item.quantity }} × {{ item.productName }}
                            </p>
                            <AppBadge :variant="statusVariant(item.status)">{{ statusLabel(item.status) }}</AppBadge>
                        </div>
                        <p v-if="item.notes" class="mt-1 text-xs italic text-muted">{{ item.notes }}</p>
                    </div>

                    <div v-if="props.can.manage" class="flex flex-wrap gap-2">
                        <AppButton
                            v-for="status in transitions[ticket.status] ?? []"
                            :key="status"
                            size="sm"
                            :variant="status === 'handed' ? 'accent' : 'primary'"
                            @click="transition(ticket, status)"
                        >
                            <template #icon><Send v-if="status !== 'handed'" class="size-4" /><ClipboardList v-else class="size-4" /></template>
                            {{ status === 'pending' ? 'Mettre en attente' : statusLabel(status) }}
                        </AppButton>

                        <AppButton
                            v-if="['new', 'pending', 'preparing', 'ready'].includes(ticket.status)"
                            size="sm"
                            variant="danger"
                            @click="transition(ticket, 'cancelled')"
                        >
                            <template #icon><Ban class="size-4" /></template>
                            Annuler
                        </AppButton>
                    </div>
                </div>

                <template #footer>
                    <p class="text-xs leading-5 text-muted">
                        Reçu à {{ ticket.receivedAt ? new Date(ticket.receivedAt).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '—' }}
                        <template v-if="ticket.readyAt"> · prêt à {{ new Date(ticket.readyAt).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) }}</template>
                    </p>
                </template>
            </AppCard>
        </div>

        <AppCard v-else :title="`Aucun bon ${title.toLowerCase()}`" description="Les bons apparaîtront dès l’envoi d’une commande.">
            <EmptyState
                :icon="props.kind === 'kitchen' ? ChefHat : Wine"
                :title="`Aucun bon ${title.toLowerCase()}`"
                description="Les commandes envoyées vers ce poste s’afficheront ici automatiquement."
            />
        </AppCard>
    </div>
</template>
