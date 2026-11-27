<script setup lang="ts">
import { computed } from 'vue';
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Banknote,
    Clock3,
    Pause,
    Play,
    Wallet,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatCurrency, formatDateTime } from '@/lib/utils';

type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface CashSession {
    id: number;
    reference: string;
    opening_balance_minor: number;
    theoretical_balance_minor: number;
    opened_at: string;
    opened_by: number;
}

interface CashMovement {
    id: number;
    type: 'in' | 'out';
    amount_minor: number;
    reason: string;
    created_at: string;
}

const props = defineProps<{
    session: CashSession | null;
    movements: CashMovement[];
    confirmedCashMinor: number;
    currencyCode: string;
    can: { open: boolean; close: boolean };
}>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['session', 'movements', 'confirmedCashMinor'] }),
    { mode: 'rest', background: 'pause' },
);

const openForm = useForm({
    opening_balance_minor: 0,
});

const closeForm = useForm({
    counted_balance_minor: 0,
});

const closingDifferenceMinor = computed(() => {
    if (props.session === null) {
        return null;
    }

    return props.session.theoretical_balance_minor - (Number(closeForm.counted_balance_minor) || 0);
});

function movementVariant(type: CashMovement['type']): BadgeVariant {
    return type === 'in' ? 'success' : 'danger';
}

function submitOpen(): void {
    openForm.post('/cash/open', {
        preserveScroll: true,
        onSuccess: () => openForm.reset(),
    });
}

function submitClose(): void {
    if (props.session === null) {
        return;
    }

    closeForm.post(`/cash/${props.session.id}/close`, {
        preserveScroll: true,
        onSuccess: () => closeForm.reset(),
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Caisse" />

        <PageHeader
            eyebrow="Exploitation"
            title="Caisse"
            description="Session de caisse, mouvements en espèces et clôture avec écart calculé sur le solde théorique."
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

        <AppCard
            v-if="props.session"
            title="Session ouverte"
            :description="`Référence ${props.session.reference}`"
            tone="brand"
            padding="none"
        >
            <template #actions>
                <AppBadge variant="success" dot>En cours</AppBadge>
            </template>

            <div class="grid gap-4 border-b border-line/80 p-5 sm:p-6 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Ouverte le</p>
                    <p class="mt-1 inline-flex items-center gap-1.5 text-[13px] font-semibold text-ink">
                        <Clock3 class="size-3.5 text-muted" />
                        {{ formatDateTime(props.session.opened_at) }}
                    </p>
                </div>
                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Fond d’ouverture</p>
                    <p class="mt-1 text-[13px] font-semibold text-ink">
                        {{ formatCurrency(props.session.opening_balance_minor, props.currencyCode) }}
                    </p>
                </div>
                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Solde théorique</p>
                    <p class="mt-1 text-[13px] font-semibold text-ink">
                        {{ formatCurrency(props.session.theoretical_balance_minor, props.currencyCode) }}
                    </p>
                </div>
                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Espèces confirmées</p>
                    <p class="mt-1 text-[13px] font-semibold text-ink">
                        {{ formatCurrency(props.confirmedCashMinor, props.currencyCode) }}
                    </p>
                </div>
            </div>

            <div class="p-5 sm:p-6">
                <p class="text-xs leading-5 text-muted">
                    Solde théorique : fond d’ouverture + mouvements enregistrés.
                    Seuls les paiements espèces confirmés alimentent la caisse ; les paiements carte et Mobile Money restent en attente.
                </p>
            </div>
        </AppCard>

        <AppCard
            v-else
            title="Aucune session ouverte"
            description="Ouvrez une session pour enregistrer les encaissements en espèces."
        >
            <EmptyState
                :icon="Wallet"
                title="Aucune session de caisse active"
                description="Une session doit être ouverte avant de valider une vente comportant un paiement en espèces."
            />
        </AppCard>

        <div class="grid gap-4 xl:grid-cols-2">
            <AppCard
                v-if="props.can.open && !props.session"
                title="Ouvrir une session"
                description="Montant du fond d’ouverture en unités mineures (XOF), sans décimale."
            >
                <form class="space-y-4" @submit.prevent="submitOpen">
                    <AppInput
                        v-model.number="openForm.opening_balance_minor"
                        type="number"
                        inputmode="numeric"
                        label="Fond d’ouverture (unités mineures)"
                        :error="openForm.errors.opening_balance_minor"
                        :disabled="openForm.processing"
                    />
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-xs text-muted">
                            Équivalent : {{ formatCurrency(openForm.opening_balance_minor || 0, props.currencyCode) }}
                        </p>
                        <AppButton type="submit" :loading="openForm.processing" :disabled="openForm.processing">
                            <template #icon><Wallet class="size-4" /></template>
                            Ouvrir la caisse
                        </AppButton>
                    </div>
                </form>
            </AppCard>

            <AppCard
                v-if="props.can.close"
                title="Clôturer la session"
                description="Montant compté en unités mineures (XOF), saisi par le caissier."
                :tone="props.session ? 'default' : 'warning'"
            >
                <form class="space-y-4" @submit.prevent="submitClose">
                    <AppInput
                        v-model.number="closeForm.counted_balance_minor"
                        type="number"
                        inputmode="numeric"
                        label="Montant compté (unités mineures)"
                        :error="closeForm.errors.counted_balance_minor"
                        :disabled="props.session === null || closeForm.processing"
                    />
                    <div
                        v-if="props.session && closingDifferenceMinor !== null"
                        class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-muted-surface/60 px-3 py-2.5"
                    >
                        <p class="text-xs text-muted">Écart (théorique − compté)</p>
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-semibold text-ink">
                                {{ formatCurrency(closingDifferenceMinor, props.currencyCode) }}
                            </span>
                            <AppBadge :variant="closingDifferenceMinor === 0 ? 'success' : 'warning'" dot>
                                {{ closingDifferenceMinor === 0 ? 'Équilibrée' : ' À vérifier' }}
                            </AppBadge>
                        </div>
                    </div>
                    <p v-else class="text-xs leading-5 text-muted">
                        Aucune session ouverte : la clôture est indisponible.
                    </p>
                    <div class="flex justify-end">
                        <AppButton
                            type="submit"
                            variant="danger"
                            :loading="closeForm.processing"
                            :disabled="props.session === null || closeForm.processing"
                        >
                            <template #icon><Banknote class="size-4" /></template>
                            Clôturer la caisse
                        </AppButton>
                    </div>
                </form>
                <template #footer>
                    <p class="text-xs leading-5 text-muted">
                        La clôture enregistre l’écart constaté ; aucune régularisation automatique n’est appliquée.
                    </p>
                </template>
            </AppCard>
        </div>

        <AppCard title="Mouvements de caisse" description="40 derniers mouvements de la session active." padding="none">
            <div v-if="props.movements.length > 0" class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Date</th>
                            <th class="px-4 py-3 font-semibold">Sens</th>
                            <th class="px-4 py-3 font-semibold">Motif</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Montant</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/80">
                        <tr v-for="movement in props.movements" :key="movement.id" class="align-top transition hover:bg-muted-surface/35">
                            <td class="px-5 py-3.5 text-[12px] text-muted sm:px-6">
                                {{ formatDateTime(movement.created_at) }}
                            </td>
                            <td class="px-4 py-3.5">
                                <AppBadge :variant="movementVariant(movement.type)" dot>
                                    <template v-if="movement.type === 'in'">
                                        <ArrowDownLeft class="size-3" /> Entrée
                                    </template>
                                    <template v-else>
                                        <ArrowUpRight class="size-3" /> Sortie
                                    </template>
                                </AppBadge>
                            </td>
                            <td class="px-4 py-3.5 text-[13px] text-ink">{{ movement.reason }}</td>
                            <td class="px-5 py-3.5 text-right text-[13px] font-semibold text-ink sm:px-6">
                                {{ formatCurrency(movement.amount_minor, props.currencyCode) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-else
                :icon="Banknote"
                title="Aucun mouvement"
                description="Les entrées et sorties de la session ouverte apparaîtront ici."
            />
        </AppCard>
    </div>
</template>
