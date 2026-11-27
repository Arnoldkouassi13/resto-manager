<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, ClipboardCheck, ClipboardList, Plus } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info';

interface InventoryCount {
    id: number;
    product_id: number;
    product_name: string;
    unit_code: string;
    theoretical_quantity: number;
    counted_quantity: number;
    difference_quantity: number;
}

interface InventorySession {
    id: number;
    reference: string;
    status: string;
    opened_at: string | null;
    closed_at: string | null;
    establishment_id: number;
    establishment_name: string;
    counts: InventoryCount[];
}

const props = defineProps<{
    sessions: InventorySession[];
    options: { establishments: Option[]; products: Option[]; units: Option[] };
    can: { view: boolean; manage: boolean };
}>();

const sessionForm = useForm({
    establishment_id: '' as string,
    reference: '' as string,
    notes: '' as string,
});

const countForm = useForm({
    product_id: '' as string,
    unit_id: '' as string,
    counted_quantity: 0 as number,
    notes: '' as string,
});

const selectedSessionId = ref<number | null>(null);
const selectedSession = computed<InventorySession | null>(
    () => props.sessions.find((session) => session.id === selectedSessionId.value) ?? null,
);

const productOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un produit' },
    ...props.options.products,
]);

const firstError = computed<string | null>(() => {
    const errors = [
        ...Object.values(sessionForm.errors),
        ...Object.values(countForm.errors),
    ].filter((error): error is string => typeof error === 'string' && error.length > 0);

    return errors[0] ?? null;
});

function statusVariant(status: string): BadgeVariant {
    const normalized = status.toLowerCase();

    if (normalized.includes('close') || normalized.includes('done') || normalized.includes('valid')) {
        return 'success';
    }

    if (normalized.includes('count')) {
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

function signed(value: number): string {
    if (value > 0) {
        return `+${value}`;
    }

    return String(value);
}

function differenceVariant(difference: number): BadgeVariant {
    if (difference === 0) {
        return 'success';
    }

    return difference > 0 ? 'info' : 'danger';
}

function isOpen(session: InventorySession): boolean {
    const status = session.status.toLowerCase();

    return !['closed', 'done', 'cancelled', 'canceled'].includes(status);
}

function prepareCount(session: InventorySession): void {
    selectedSessionId.value = session.id;
    countForm.product_id = '';
    countForm.unit_id = '';
    countForm.counted_quantity = 0;
    countForm.notes = '';
}

function submitSession(): void {
    sessionForm.post('/inventories', {
        preserveScroll: true,
        onSuccess: () => sessionForm.reset(),
    });
}

function submitCount(): void {
    if (selectedSessionId.value === null) {
        return;
    }

    countForm.post(`/inventories/${selectedSessionId.value}/count`, {
        preserveScroll: true,
        onSuccess: () => countForm.reset('product_id', 'unit_id', 'counted_quantity', 'notes'),
    });
}

function runAction(url: string): void {
    router.post(url, {}, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Inventaires" />

        <PageHeader
            eyebrow="Exploitation"
            title="Inventaires"
            description="Ouvrez une session, saisissez les comptages puis clôturez pour régulariser les écarts."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Théorique vs compté</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Sessions d’inventaire" description="Chaque session regroupe les comptages d’un établissement." padding="none">
            <div v-if="props.sessions.length > 0" class="divide-y divide-line/80">
                <div v-for="session in props.sessions" :key="session.id" class="space-y-3 px-5 py-4 sm:px-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <ClipboardList class="size-4 shrink-0 text-muted" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ session.reference }}</p>
                            <p class="text-[11px] text-muted">
                                {{ session.establishment_name }} ·
                                <template v-if="session.opened_at">ouvert le {{ session.opened_at.slice(0, 10) }}</template>
                                <template v-else>non ouvert</template>
                                <template v-if="session.closed_at"> · clôturé le {{ session.closed_at.slice(0, 10) }}</template>
                            </p>
                        </div>
                        <AppBadge :variant="statusVariant(session.status)" dot>{{ statusLabel(session.status) }}</AppBadge>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="prepareCount(session)">
                            <template #icon><Plus class="size-4" /></template>
                            Comptage
                        </AppButton>
                        <AppButton
                            v-if="isOpen(session)"
                            size="sm"
                            variant="secondary"
                            :disabled="!props.can.manage"
                            @click="runAction(`/inventories/${session.id}/mark-counted`)"
                        >
                            <template #icon><ClipboardCheck class="size-4" /></template>
                            Marquer compté
                        </AppButton>
                        <AppButton
                            v-if="isOpen(session)"
                            size="sm"
                            :disabled="!props.can.manage"
                            @click="runAction(`/inventories/${session.id}/close`)"
                        >
                            <template #icon><Check class="size-4" /></template>
                            Clôturer
                        </AppButton>
                    </div>

                    <div v-if="session.counts.length > 0" class="space-y-1.5 pl-7">
                        <div
                            v-for="count in session.counts"
                            :key="count.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg border border-line bg-muted-surface px-2.5 py-1.5 text-[11px]"
                        >
                            <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ count.product_name }}</span>
                            <span class="text-muted">théorique : {{ count.theoretical_quantity }} {{ count.unit_code }}</span>
                            <span class="text-muted">compté : {{ count.counted_quantity }} {{ count.unit_code }}</span>
                            <AppBadge :variant="differenceVariant(count.difference_quantity)">
                                {{ signed(count.difference_quantity) }} {{ count.unit_code }}
                            </AppBadge>
                        </div>
                    </div>
                    <p v-else class="pl-7 text-[11px] text-muted">Aucun comptage saisi.</p>
                </div>
            </div>
            <EmptyState v-else :icon="ClipboardList" title="Aucun inventaire" description="Créez une session pour commencer un inventaire." />

            <div class="grid gap-4 border-t border-line/80 p-5 sm:p-6 xl:grid-cols-2">
                <div class="space-y-4">
                    <h3 class="text-[13px] font-semibold text-ink">Nouvelle session</h3>
                    <AppSelect v-model="sessionForm.establishment_id" label="Établissement" :options="props.options.establishments" :error="sessionForm.errors.establishment_id" :disabled="!props.can.manage" />
                    <AppInput v-model="sessionForm.reference" label="Référence" :error="sessionForm.errors.reference" :disabled="!props.can.manage" />
                    <AppInput v-model="sessionForm.notes" label="Notes" :error="sessionForm.errors.notes" :disabled="!props.can.manage" />
                    <AppButton size="sm" :loading="sessionForm.processing" :disabled="!props.can.manage" @click="submitSession">
                        <template #icon><Plus class="size-4" /></template>
                        Ouvrir l’inventaire
                    </AppButton>
                </div>

                <div class="space-y-4">
                    <h3 class="text-[13px] font-semibold text-ink">
                        Comptage
                        <span v-if="selectedSession" class="font-normal text-muted">· {{ selectedSession.reference }}</span>
                        <span v-else class="font-normal text-muted">· sélectionnez une session</span>
                    </h3>
                    <AppSelect v-model="countForm.product_id" label="Produit" :options="productOptions" :error="countForm.errors.product_id" :disabled="!props.can.manage || selectedSession === null" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect v-model="countForm.unit_id" label="Unité" :options="props.options.units" :error="countForm.errors.unit_id" :disabled="!props.can.manage || selectedSession === null" />
                        <AppInput v-model="countForm.counted_quantity" type="number" label="Quantité comptée" :error="countForm.errors.counted_quantity" :disabled="!props.can.manage || selectedSession === null" />
                    </div>
                    <AppInput v-model="countForm.notes" label="Notes" :error="countForm.errors.notes" :disabled="!props.can.manage || selectedSession === null" />
                    <AppButton size="sm" :loading="countForm.processing" :disabled="!props.can.manage || selectedSession === null" @click="submitCount">
                        <template #icon><Check class="size-4" /></template>
                        Enregistrer le comptage
                    </AppButton>
                </div>
            </div>
        </AppCard>
    </div>
</template>
