<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import {
    Check,
    MapPinned,
    MoveRight,
    Pause,
    Play,
    Plus,
    Sparkles,
    Table2,
    Users,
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

interface ServiceTable {
    id: number;
    name: string;
    code: string;
    capacity: number;
    position_x: number | null;
    position_y: number | null;
    shape: string;
    status: string;
    order_id: number | null;
    order_number: string | null;
    order_status: string | null;
    order_total_minor: number | null;
    group_id: number | null;
    group_name: string | null;
}

interface ServiceZone {
    id: number;
    name: string;
    slug: string;
    sort_order: number;
    tables: ServiceTable[];
}

interface ActiveOrder {
    id: number;
    number: string;
    status: string;
    total_minor: number;
    table_id: number;
    table_code: string;
}

const props = defineProps<{
    zones: ServiceZone[];
    activeOrders: ActiveOrder[];
    can: { view: boolean; manage: boolean };
}>();

const page = usePage<SharedPageProps>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['zones', 'activeOrders'] }),
    { mode: 'rest', background: 'pause' },
);

const zoneForm = useForm({
    name: '',
    slug: '',
    sort_order: 0,
});

const tableForm = useForm({
    zone_id: '' as string | number,
    name: '',
    code: '',
    capacity: 2,
});

const moveForm = useForm({
    order_id: '' as string | number,
    table_id: '' as string | number,
});

const groupForm = useForm({
    name: '',
    table_ids: [] as number[],
});

const selectedTables = ref<number[]>([]);

const currency = computed(
    () => page.props.establishment?.currency ?? page.props.tenant?.currency ?? page.props.app.currency,
);

const zoneOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une zone' },
    ...props.zones.map((zone) => ({ value: zone.id, label: zone.name })),
]);

const tableOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une table' },
    ...props.zones.flatMap((zone) =>
        zone.tables.map((table) => ({ value: table.id, label: `${table.code} — ${table.name}` })),
    ),
]);

const orderOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une commande' },
    ...props.activeOrders.map((order) => ({
        value: order.id,
        label: `${order.number} · ${order.table_code}`,
    })),
]);

const firstError = computed<string | null>(() => {
    const errors = [zoneForm.errors, tableForm.errors, moveForm.errors, groupForm.errors];

    for (const group of errors) {
        const message = Object.values(group).find((value) => typeof value === 'string' && value.length > 0);

        if (typeof message === 'string' && message.length > 0) {
            return message;
        }
    }

    const shared = Object.values(page.props.errors).find((value) => typeof value === 'string' && value.length > 0);

    return typeof shared === 'string' && shared.length > 0 ? shared : null;
});

const statusLabels: Record<string, string> = {
    free: 'Libre',
    awaiting_order: 'En attente commande',
    preparing: 'En préparation',
    awaiting_payment: 'À encaisser',
    dirty: 'À nettoyer',
    cleaning: 'Nettoyage',
};

function statusVariant(status: string): BadgeVariant {
    const variants: Record<string, BadgeVariant> = {
        free: 'success',
        awaiting_order: 'info',
        preparing: 'warning',
        awaiting_payment: 'brand',
        dirty: 'danger',
        cleaning: 'warning',
    };

    return variants[status] ?? 'neutral';
}

function statusLabel(status: string): string {
    return statusLabels[status] ?? status;
}

function formatMinor(amount: number | null): string {
    if (amount === null) {
        return '';
    }

    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currency.value}`;
}

function toggleTable(tableId: number): void {
    if (!props.can.manage) {
        return;
    }

    selectedTables.value = selectedTables.value.includes(tableId)
        ? selectedTables.value.filter((id) => id !== tableId)
        : [...selectedTables.value, tableId];
}

function submitZone(): void {
    zoneForm.post('/tables/zones', {
        preserveScroll: true,
        onSuccess: () => zoneForm.reset(),
    });
}

function submitTable(): void {
    tableForm.post('/tables', {
        preserveScroll: true,
        onSuccess: () => tableForm.reset('name', 'code'),
    });
}

function submitMove(): void {
    moveForm.post('/tables/move', {
        preserveScroll: true,
        onSuccess: () => moveForm.reset('order_id', 'table_id'),
    });
}

function submitGroup(): void {
    groupForm.table_ids = [...selectedTables.value];
    groupForm.post('/tables/groups', {
        preserveScroll: true,
        onSuccess: () => {
            groupForm.reset();
            selectedTables.value = [];
        },
    });
}

function toggleCleaning(table: ServiceTable): void {
    if (!props.can.manage || !['dirty', 'cleaning'].includes(table.status)) {
        return;
    }

    const action = table.status === 'dirty' ? 'start-cleaning' : 'finish-cleaning';

    router.post(`/tables/${table.id}/${action}`, {}, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Plan de salle" />

        <PageHeader
            eyebrow="Service"
            title="Plan de salle"
            description="Affectations, regroupements et nettoyage des tables du établissement actif."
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

        <div v-if="props.can.manage" class="grid gap-4 xl:grid-cols-3">
            <AppCard title="Nouvelle zone" description="Une zone regroupe les tables d’un même service." padding="none">
                <div class="space-y-3 p-5 sm:p-6">
                    <AppInput v-model="zoneForm.name" label="Nom" :error="zoneForm.errors.name" required />
                    <AppInput v-model="zoneForm.slug" label="Slug" :error="zoneForm.errors.slug" hint="Généré depuis le nom si laissé vide." />
                    <AppInput v-model.number="zoneForm.sort_order" type="number" label="Ordre d’affichage" :error="zoneForm.errors.sort_order" />
                </div>
                <template #footer>
                    <div class="flex justify-end">
                        <AppButton size="sm" :loading="zoneForm.processing" @click="submitZone">
                            <template #icon><Plus class="size-4" /></template>
                            Créer la zone
                        </AppButton>
                    </div>
                </template>
            </AppCard>

            <AppCard title="Nouvelle table" description="Le code de table est unique dans l’établissement." padding="none">
                <div class="space-y-3 p-5 sm:p-6">
                    <AppSelect v-model="tableForm.zone_id" label="Zone" :options="zoneOptions" :error="tableForm.errors.zone_id" required />
                    <AppInput v-model="tableForm.name" label="Nom" :error="tableForm.errors.name" required />
                    <AppInput v-model="tableForm.code" label="Code" :error="tableForm.errors.code" required />
                    <AppInput v-model.number="tableForm.capacity" type="number" label="Capacité" :error="tableForm.errors.capacity" />
                </div>
                <template #footer>
                    <div class="flex justify-end">
                        <AppButton size="sm" :loading="tableForm.processing" @click="submitTable">
                            <template #icon><Table2 class="size-4" /></template>
                            Créer la table
                        </AppButton>
                    </div>
                </template>
            </AppCard>

            <AppCard title="Déplacer et regrouper" description="Les modifications sont tracées dans le journal d’audit." padding="none">
                <div class="space-y-3 p-5 sm:p-6">
                    <AppSelect v-model="moveForm.order_id" label="Commande active" :options="orderOptions" :error="moveForm.errors.order_id" />
                    <AppSelect v-model="moveForm.table_id" label="Table cible" :options="tableOptions" :error="moveForm.errors.table_id" />
                    <AppButton
                        size="sm"
                        variant="secondary"
                        block
                        :loading="moveForm.processing"
                        :disabled="!moveForm.order_id || !moveForm.table_id"
                        @click="submitMove"
                    >
                        <template #icon><MoveRight class="size-4" /></template>
                        Déplacer la commande
                    </AppButton>

                    <div class="border-t border-line/80 pt-3">
                        <AppInput v-model="groupForm.name" label="Nom du groupe (optionnel)" :error="groupForm.errors.name" />
                        <p class="mt-2 text-xs leading-5 text-muted">
                            Sélectionnez au moins deux tables sur le plan, puis créez le groupe.
                            {{ selectedTables.length }} table(s) sélectionnée(s).
                        </p>
                        <AppButton
                            size="sm"
                            variant="secondary"
                            block
                            class="mt-3"
                            :loading="groupForm.processing"
                            :disabled="selectedTables.length < 2"
                            @click="submitGroup"
                        >
                            <template #icon><Users class="size-4" /></template>
                            Regrouper les tables
                        </AppButton>
                    </div>
                </div>
            </AppCard>
        </div>

        <template v-if="props.zones.length > 0">
            <AppCard
                v-for="zone in props.zones"
                :key="zone.id"
                :title="zone.name"
                :description="`${zone.tables.length} table(s) · slug ${zone.slug}`"
                padding="none"
            >
                <template #actions>
                    <AppBadge variant="neutral"><MapPinned class="mr-1 inline size-3" />Zone {{ zone.sort_order }}</AppBadge>
                </template>

                <div class="grid gap-3 p-5 sm:grid-cols-2 sm:p-6 lg:grid-cols-3 xl:grid-cols-4">
                    <div
                        v-for="table in zone.tables"
                        :key="table.id"
                        role="button"
                        tabindex="0"
                        :aria-pressed="selectedTables.includes(table.id)"
                        class="rounded-xl border p-4 text-left shadow-soft transition"
                        :class="[
                            selectedTables.includes(table.id)
                                ? 'border-brand-500 bg-brand-50/70 ring-2 ring-brand-500/20 dark:bg-brand-950/30'
                                : 'border-line bg-raised hover:border-line-strong',
                            props.can.manage ? 'cursor-pointer' : 'cursor-default',
                        ]"
                        @click="toggleTable(table.id)"
                        @keydown.enter="toggleTable(table.id)"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-display text-[15px] font-semibold text-ink">{{ table.code }}</p>
                                <p class="truncate text-xs text-muted">{{ table.name }} · {{ table.capacity }} place(s)</p>
                            </div>
                            <Check v-if="selectedTables.includes(table.id)" class="size-4 shrink-0 text-brand-600" />
                            <Table2 v-else class="size-4 shrink-0 text-muted" />
                        </div>

                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <AppBadge :variant="statusVariant(table.status)" dot>{{ statusLabel(table.status) }}</AppBadge>
                            <AppBadge v-if="table.group_name" variant="brand">{{ table.group_name }}</AppBadge>
                        </div>

                        <p v-if="table.order_number" class="mt-3 text-xs font-semibold text-ink">
                            {{ table.order_number }}
                            <span v-if="table.order_total_minor !== null" class="font-normal text-muted">
                                · {{ formatMinor(table.order_total_minor) }}
                            </span>
                        </p>

                        <button
                            v-if="props.can.manage && ['dirty', 'cleaning'].includes(table.status)"
                            type="button"
                            class="mt-3 inline-flex items-center gap-1.5 rounded-lg border border-line px-2.5 py-1.5 text-xs font-semibold text-ink transition hover:bg-muted-surface"
                            @click.stop="toggleCleaning(table)"
                        >
                            <Sparkles class="size-3.5" />
                            {{ table.status === 'dirty' ? 'Démarrer le nettoyage' : 'Terminer le nettoyage' }}
                        </button>
                    </div>
                </div>
            </AppCard>
        </template>

        <AppCard v-else title="Aucune zone active" description="Créez une zone puis ajoutez les tables du service.">
            <EmptyState
                :icon="MapPinned"
                title="Plan de salle vide"
                description="Les zones et les tables créées apparaîtront ici avec leur statut en temps réel."
            />
        </AppCard>
    </div>
</template>
