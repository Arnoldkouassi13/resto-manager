<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { RotateCcw, UtensilsCrossed } from '@lucide/vue';
import Order from '@/pages/Public/Order.vue';
import OrderConfirmation from '@/pages/Public/OrderConfirmation.vue';

interface Variant {
    id: number;
    name: string;
    price_minor: number;
    is_available: boolean;
    reason: string | null;
}

interface Product {
    id: number;
    category_id: number | null;
    category_name: string;
    name: string;
    description: string | null;
    image_url: string | null;
    unit_code: string;
    price_minor: number;
    requires_variant: boolean;
    is_available: boolean;
    reason: string | null;
    variants: Variant[];
}

interface MenuGroup {
    id: number | null;
    name: string;
    slug: string;
    products: Product[];
}

interface DiningTable {
    id: number;
    code: string;
    name: string;
    status: string;
    current_order_id: number | null;
    token: string;
}

interface Channel {
    value: 'dine_in' | 'takeaway';
    label: string;
    source: 'qr' | 'kiosk' | 'web';
}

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

const props = defineProps<{
    establishment: {
        uuid: string;
        name: string;
        address: string | null;
        city: string | null;
        phone: string | null;
        currency_code: string;
    };
    settings: {
        is_enabled: boolean;
        table_ordering_enabled: boolean;
        counter_ordering_enabled: boolean;
        takeaway_ordering_enabled: boolean;
        online_payment_enabled: boolean;
        notice: string | null;
    };
    table: DiningTable | null;
    channels: Channel[];
    menu: MenuGroup[];
    onlinePaymentReady: boolean;
    submitUrl: string;
    kioskUrl: string;
    orderRequest: OrderRequestView | null;
    autoReturnSeconds: number;
}>();

const IDLE_RESET_MS = 120_000;

const started = ref(false);
const sessionKey = ref(0);
let idleTimer: ReturnType<typeof setTimeout> | null = null;

function clearIdleTimer(): void {
    if (idleTimer !== null) {
        clearTimeout(idleTimer);
        idleTimer = null;
    }
}

function resetToWelcome(): void {
    clearIdleTimer();
    started.value = false;
    sessionKey.value += 1;
}

function armIdleTimer(): void {
    clearIdleTimer();

    if (!started.value) {
        return;
    }

    idleTimer = setTimeout(resetToWelcome, IDLE_RESET_MS);
}

function begin(): void {
    started.value = true;
    sessionKey.value += 1;
    armIdleTimer();
}

function handleActivity(): void {
    if (started.value) {
        armIdleTimer();
    }
}

onMounted(() => {
    window.addEventListener('pointerdown', handleActivity, { passive: true });
    window.addEventListener('keydown', handleActivity);
});

onUnmounted(() => {
    window.removeEventListener('pointerdown', handleActivity);
    window.removeEventListener('keydown', handleActivity);
    clearIdleTimer();
});
</script>

<template>
    <Head :title="props.orderRequest ? `Suivi de commande — ${establishment.name}` : `Borne — ${establishment.name}`" />

    <OrderConfirmation
        v-if="props.orderRequest"
        :establishment="props.establishment"
        :order-request="props.orderRequest"
        :menu-url="props.kioskUrl"
        :online-payment-ready="props.onlinePaymentReady"
        kiosk
        :kiosk-url="props.kioskUrl"
        :auto-return-seconds="props.autoReturnSeconds"
    />

    <section
        v-else-if="!started"
        class="relative flex min-h-screen flex-col items-center justify-center overflow-hidden bg-brand-800 px-6 py-12 text-center text-brand-50"
    >
        <div class="pointer-events-none absolute -left-24 -top-24 size-80 rounded-full bg-brand-500/25 blur-3xl" aria-hidden="true" />
        <div class="pointer-events-none absolute -bottom-28 -right-20 size-80 rounded-full bg-emerald-400/20 blur-3xl" aria-hidden="true" />

        <div class="relative z-10 flex max-w-2xl flex-col items-center">
            <span class="rounded-full border border-white/25 px-4 py-1.5 text-[11px] font-semibold uppercase tracking-[0.18em] text-brand-100">
                Borne de commande
            </span>
            <h1 class="mt-6 font-display text-4xl font-bold leading-tight sm:text-6xl">
                {{ establishment.name }}
            </h1>
            <p class="mt-4 max-w-lg text-base leading-7 text-brand-100 sm:text-lg">
                Commandez sur place ou à emporter. Réglez au comptoir en récupérant votre commande.
            </p>

            <button
                type="button"
                class="mt-10 inline-flex items-center gap-3 rounded-2xl bg-white px-10 py-6 text-lg font-bold text-brand-900 shadow-2xl transition-transform hover:scale-[1.02] active:scale-[0.98]"
                @click="begin"
            >
                <UtensilsCrossed class="size-6" aria-hidden="true" />
                Touchez pour commencer
            </button>

            <p class="mt-6 text-xs leading-5 text-brand-200">
                Un membre du personnel reste disponible si besoin.
            </p>
        </div>
    </section>

    <div v-else class="flex min-h-screen flex-col">
        <header class="sticky top-0 z-20 border-b border-line bg-raised/95 backdrop-blur">
            <div class="mx-auto flex w-full max-w-6xl items-center gap-3 px-4 py-3 sm:px-6">
                <span class="rounded-full bg-brand-700 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.12em] text-white">
                    Borne
                </span>
                <p class="min-w-0 truncate font-display text-sm font-semibold text-ink">
                    {{ establishment.name }}
                </p>
                <p class="ml-auto hidden text-[11px] text-muted sm:block">
                    Commande au comptoir
                </p>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-line px-3 py-1.5 text-xs font-semibold text-ink hover:bg-muted-surface"
                    @click="resetToWelcome"
                >
                    <RotateCcw class="size-3.5" aria-hidden="true" />
                    Annuler
                </button>
            </div>
        </header>

        <main class="mx-auto w-full max-w-6xl flex-1 px-4 py-6 sm:px-6">
            <Order
                :key="sessionKey"
                :establishment="props.establishment"
                :settings="props.settings"
                :table="props.table"
                :channels="props.channels"
                :menu="props.menu"
                :online-payment-ready="props.onlinePaymentReady"
                :submit-url="props.submitUrl"
            />
        </main>
    </div>
</template>
