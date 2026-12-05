<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import {
    BadgeCheck,
    ChefHat,
    Clock3,
    CreditCard,
    MapPin,
    ReceiptText,
    RotateCcw,
    TriangleAlert,
    UtensilsCrossed,
    Wallet,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';

interface OrderRequestItem {
    product_name: string;
    variant_name: string | null;
    quantity: number;
    unit_price_minor: number;
    total_minor: number;
    notes: string | null;
}

interface OrderRequestView {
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
    order_number: string | null;
    created_at: string | null;
    accepted_at: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    items: OrderRequestItem[];
}

const props = withDefaults(
    defineProps<{
        establishment: {
            uuid: string;
            name: string;
            phone: string | null;
            currency_code: string;
        };
        orderRequest: OrderRequestView;
        menuUrl: string;
        onlinePaymentReady: boolean;
        kiosk?: boolean;
        kioskUrl?: string | null;
        autoReturnSeconds?: number;
    }>(),
    {
        kiosk: false,
        kioskUrl: null,
        autoReturnSeconds: 30,
    },
);

const secondsLeft = ref(props.autoReturnSeconds);
let countdownTimer: ReturnType<typeof setInterval> | null = null;

function stopCountdown(): void {
    if (countdownTimer !== null) {
        clearInterval(countdownTimer);
        countdownTimer = null;
    }
}

function finish(): void {
    if (props.kioskUrl) {
        router.visit(props.kioskUrl);
    }
}

onMounted(() => {
    if (!props.kiosk || !props.kioskUrl) {
        return;
    }

    countdownTimer = setInterval(() => {
        secondsLeft.value -= 1;

        if (secondsLeft.value <= 0) {
            stopCountdown();
            finish();
        }
    }, 1000);
});

onBeforeUnmount(stopCountdown);

const returnUrl = computed(() => (props.kiosk ? (props.kioskUrl ?? props.menuUrl) : props.menuUrl));

usePoll(
    7000,
    () => ({ only: ['orderRequest'] }),
    { mode: 'rest', background: 'pause' },
);

const status = computed(() => props.orderRequest.status);

const statusLabel = computed(() => {
    if (status.value === 'accepted') {
        return 'Commande confirmée';
    }

    if (status.value === 'rejected') {
        return 'Demande refusée';
    }

    return 'En attente de validation';
});

const statusVariant = computed(() => {
    if (status.value === 'accepted') {
        return 'success' as const;
    }

    if (status.value === 'rejected') {
        return 'danger' as const;
    }

    return 'warning' as const;
});

const channelLabel = computed(() =>
    props.orderRequest.channel === 'takeaway' ? 'À emporter' : 'Sur place',
);

const paymentLabel = computed(() => {
    if (props.orderRequest.payment_method === 'online') {
        return props.onlinePaymentReady ? 'Paiement en ligne' : 'Paiement en ligne (bientôt disponible)';
    }

    return 'Paiement au comptoir';
});

function formatMinor(amount: number): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${props.orderRequest.currency_code}`;
}
</script>

<template>
    <Head :title="`Suivi de commande — ${establishment.name}`" />

    <div :class="kiosk ? 'mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6' : 'mx-auto max-w-2xl space-y-6'">
        <div
            v-if="kiosk"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-900 dark:border-brand-900 dark:bg-brand-950/40 dark:text-brand-100"
            role="status"
        >
            <span class="font-medium">
                Retour à l’accueil de la borne dans {{ secondsLeft }} s.
            </span>
            <AppButton size="sm" variant="secondary" @click="finish">Terminer maintenant</AppButton>
        </div>

        <section class="overflow-hidden rounded-3xl border border-line bg-raised shadow-soft">
            <div class="space-y-3 bg-brand-700 px-5 py-6 text-brand-50 sm:px-7">
                <p class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-brand-100/90">
                    <UtensilsCrossed class="size-4" aria-hidden="true" />
                    {{ establishment.name }}
                </p>
                <h1 class="font-display text-2xl font-semibold sm:text-3xl">{{ statusLabel }}</h1>
                <p class="max-w-lg text-sm leading-6 text-brand-100/90">
                    <template v-if="status === 'accepted'">
                        Le personnel a validé votre commande. Elle est transmise en cuisine.
                    </template>
                    <template v-else-if="status === 'rejected'">
                        Le restaurant n’a pas pu accepter cette demande. Vous pouvez recommencer ou appeler sur place.
                    </template>
                    <template v-else>
                        Le personnel du restaurant a reçu votre demande. Cette page se met à jour automatiquement.
                    </template>
                </p>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <AppBadge :variant="statusVariant" dot>{{ statusLabel }}</AppBadge>
                    <AppBadge variant="neutral">{{ channelLabel }}</AppBadge>
                    <AppBadge v-if="orderRequest.table_code" variant="neutral">
                        Table {{ orderRequest.table_code }}
                    </AppBadge>
                </div>
            </div>

            <div class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-7">
                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.12em] text-muted">Référence</p>
                    <p class="mt-1 font-display text-lg font-semibold text-ink">
                        #{{ orderRequest.id }}
                    </p>
                    <p v-if="orderRequest.order_number" class="mt-1 flex items-center gap-1.5 text-xs text-emerald-700 dark:text-emerald-400">
                        <ReceiptText class="size-3.5" aria-hidden="true" />
                        Commande {{ orderRequest.order_number }}
                    </p>
                </div>

                <div class="rounded-xl border border-line px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.12em] text-muted">Paiement</p>
                    <p class="mt-1 flex items-center gap-1.5 text-[13px] font-semibold text-ink">
                        <CreditCard v-if="orderRequest.payment_method === 'online'" class="size-4 text-brand-700" aria-hidden="true" />
                        <Wallet v-else class="size-4 text-brand-700" aria-hidden="true" />
                        {{ paymentLabel }}
                    </p>
                    <p class="mt-1 text-xs text-muted">
                        {{ orderRequest.payment_status === 'unpaid'
                            ? 'À régler sur place après validation.'
                            : 'En attente de confirmation du prestataire.' }}
                    </p>
                </div>
            </div>
        </section>

        <div
            v-if="status === 'pending'"
            class="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200"
            role="status"
        >
            <Clock3 class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span v-if="kiosk">
                Votre demande est enregistrée. Présentez la référence #{{ orderRequest.id }} à la caisse pour le paiement.
            </span>
            <span v-else>Gardez cette page ouverte. Le statut change dès que le restaurant traite la demande.</span>
        </div>

        <div
            v-else-if="status === 'rejected'"
            class="flex items-start gap-2 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>{{ orderRequest.rejection_reason ?? 'Demande refusée par le personnel.' }}</span>
        </div>

        <div
            v-else
            class="flex items-start gap-2 rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-300"
            role="status"
        >
            <BadgeCheck class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>Commande acceptée. La préparation démarre selon la charge du restaurant.</span>
        </div>

        <AppCard title="Détail de la demande" padding="none">
            <div class="divide-y divide-line/80">
                <div
                    v-for="(item, index) in orderRequest.items"
                    :key="index"
                    class="flex items-start justify-between gap-3 px-5 py-3.5 sm:px-6"
                >
                    <div class="min-w-0">
                        <p class="text-[13px] font-semibold text-ink">
                            {{ item.quantity }} × {{ item.product_name }}
                        </p>
                        <p v-if="item.variant_name" class="text-[11px] text-muted">{{ item.variant_name }}</p>
                        <p v-if="item.notes" class="text-[11px] text-muted">{{ item.notes }}</p>
                    </div>
                    <p class="shrink-0 text-[13px] font-semibold tabular-nums text-ink">
                        {{ formatMinor(item.total_minor) }}
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-between border-t border-line/80 px-5 py-4 sm:px-6">
                <span class="text-sm font-medium text-muted">Total</span>
                <span class="font-display text-xl font-semibold text-ink">
                    {{ formatMinor(orderRequest.total_minor) }}
                </span>
            </div>

            <template #footer>
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs text-muted">
                    <span v-if="orderRequest.customer_name" class="inline-flex items-center gap-1.5">
                        <ChefHat class="size-3.5" aria-hidden="true" />
                        {{ orderRequest.customer_name }}
                    </span>
                    <Link :href="returnUrl" class="inline-flex items-center gap-1.5 font-semibold text-brand-700 hover:underline dark:text-brand-400">
                        <RotateCcw class="size-3.5" aria-hidden="true" />
                        {{ kiosk ? 'Nouvelle commande' : 'Commander autre chose' }}
                    </Link>
                </div>
            </template>
        </AppCard>

        <p v-if="establishment.phone" class="flex items-center justify-center gap-2 text-xs text-muted">
            <MapPin class="size-3.5" aria-hidden="true" />
            Besoin d’aide ? Appelez le {{ establishment.phone }}.
        </p>

        <div class="flex justify-center">
            <AppButton :href="returnUrl" variant="ghost" size="sm">
                {{ kiosk ? 'Terminer' : 'Retour au menu' }}
            </AppButton>
        </div>
    </div>
</template>
