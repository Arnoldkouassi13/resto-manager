<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Check,
    CreditCard,
    Minus,
    Plus,
    ShoppingBag,
    ShoppingCart,
    Store,
    Trash2,
    UtensilsCrossed,
    Wallet,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';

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

interface CartLine {
    key: string;
    product_id: number;
    variant_id: number | null;
    name: string;
    variant_name: string | null;
    unit_price_minor: number;
    quantity: number;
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
}>();

const cart = ref<CartLine[]>([]);
const variantChoice = reactive<Record<number, number | null>>({});
const channel = ref<'dine_in' | 'takeaway'>(props.channels[0]?.value ?? 'dine_in');
const customerName = ref('');
const customerPhone = ref('');
const notes = ref('');
const paymentMethod = ref<'counter' | 'online'>('counter');

props.menu.forEach((group) => {
    group.products.forEach((product) => {
        variantChoice[product.id] = product.variants.find((variant) => variant.is_available)?.id
            ?? product.variants[0]?.id
            ?? null;
    });
});

const activeChannel = computed<Channel>(
    () => props.channels.find((item) => item.value === channel.value) ?? props.channels[0],
);

const subtotalMinor = computed(() =>
    cart.value.reduce((total, line) => total + line.unit_price_minor * line.quantity, 0),
);

const totalQuantity = computed(() =>
    cart.value.reduce((total, line) => total + line.quantity, 0),
);

const firstError = computed<string | null>(() => {
    const itemsError = form.errors.items;

    if (typeof itemsError === 'string' && itemsError.length > 0) {
        return itemsError;
    }

    const found = Object.values(form.errors).find(
        (error) => typeof error === 'string' && error.length > 0,
    );

    return typeof found === 'string' ? found : null;
});

const form = useForm({
    channel: channel.value,
    source: activeChannel.value?.source ?? 'web',
    table_token: props.table?.token ?? '',
    customer_name: '',
    customer_phone: '',
    notes: '',
    payment_method: 'counter' as 'counter' | 'online',
    idempotency_key: createIdempotencyKey(),
    items: [] as Array<{
        product_id: number;
        variant_id: number | null;
        quantity: number;
        notes: string;
    }>,
});

function createIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return `req-${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

function formatMinor(amount: number): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${props.establishment.currency_code}`;
}

function addProduct(product: Product): void {
    if (!product.is_available) {
        return;
    }

    let variantId: number | null = null;
    let unitPrice = product.price_minor;
    let variantName: string | null = null;

    if (product.requires_variant) {
        const selected = product.variants.find((variant) => variant.id === variantChoice[product.id]);

        if (!selected || !selected.is_available) {
            return;
        }

        variantId = selected.id;
        unitPrice = selected.price_minor;
        variantName = selected.name;
    }

    const key = `${product.id}:${variantId ?? 0}`;
    const existing = cart.value.find((line) => line.key === key);

    if (existing) {
        existing.quantity = Math.min(50, existing.quantity + 1);

        return;
    }

    cart.value.push({
        key,
        product_id: product.id,
        variant_id: variantId,
        name: product.name,
        variant_name: variantName,
        unit_price_minor: unitPrice,
        quantity: 1,
    });
}

function decrement(line: CartLine): void {
    if (line.quantity <= 1) {
        removeLine(line);

        return;
    }

    line.quantity -= 1;
}

function increment(line: CartLine): void {
    line.quantity = Math.min(50, line.quantity + 1);
}

function removeLine(line: CartLine): void {
    cart.value = cart.value.filter((item) => item.key !== line.key);
}

function submit(): void {
    if (cart.value.length === 0) {
        return;
    }

    form.channel = channel.value;
    form.source = activeChannel.value?.source ?? 'web';
    form.table_token = props.table?.token ?? '';
    form.customer_name = customerName.value;
    form.customer_phone = customerPhone.value;
    form.notes = notes.value;
    form.payment_method = paymentMethod.value;
    form.items = cart.value.map((line) => ({
        product_id: line.product_id,
        variant_id: line.variant_id,
        quantity: line.quantity,
        notes: '',
    }));

    form.post(props.submitUrl, {
        preserveScroll: true,
        onError: () => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        },
    });
}
</script>

<template>
    <Head :title="`Commander — ${establishment.name}`" />

    <div class="space-y-6">
        <section class="overflow-hidden rounded-3xl border border-line bg-raised shadow-soft">
            <div class="space-y-3 bg-brand-700 px-5 py-6 text-brand-50 sm:px-7">
                <div class="flex flex-wrap items-center gap-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-brand-100/90">
                    <UtensilsCrossed class="size-4" aria-hidden="true" />
                    <span>{{ establishment.name }}</span>
                </div>
                <h1 class="font-display text-2xl font-semibold sm:text-3xl">Choisissez vos plats</h1>
                <p class="max-w-2xl text-sm leading-6 text-brand-100/90">
                    Votre demande est transmise au personnel, qui la confirme avant l’envoi en cuisine.
                    <span v-if="establishment.city"> · {{ establishment.city }}</span>
                </p>
            </div>

            <div class="grid gap-4 px-5 py-5 sm:px-7 sm:py-6 lg:grid-cols-2">
                <div class="space-y-3">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-muted">Mode de service</p>
                    <div v-if="channels.length > 1" class="flex flex-wrap gap-2">
                        <button
                            v-for="item in channels"
                            :key="`${item.value}-${item.source}`"
                            type="button"
                            class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-[13px] font-semibold transition-colors"
                            :class="channel === item.value
                                ? 'border-brand-700 bg-brand-700 text-white'
                                : 'border-line bg-raised text-ink hover:border-brand-300'"
                            @click="channel = item.value"
                        >
                            <Store class="size-4" aria-hidden="true" />
                            {{ item.label }}
                        </button>
                    </div>
                    <div v-else class="flex items-center gap-2 text-[13px] font-semibold text-ink">
                        <Store class="size-4 text-brand-700" aria-hidden="true" />
                        {{ activeChannel?.label }}
                    </div>

                    <p v-if="table" class="text-xs leading-5 text-muted">
                        Table <span class="font-semibold text-ink">{{ table.code }}</span> — {{ table.name }}.
                        Vous commandez directement depuis votre place.
                    </p>
                    <p v-else class="text-xs leading-5 text-muted">
                        Commande au comptoir : présentez votre numéro de demande à la caisse.
                    </p>
                </div>

                <div class="space-y-3">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-muted">Paiement</p>
                    <div class="space-y-2">
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-line px-3.5 py-3 text-sm">
                            <input
                                v-model="paymentMethod"
                                type="radio"
                                value="counter"
                                class="mt-0.5 size-4 text-brand-700"
                            />
                            <span class="min-w-0">
                                <span class="flex items-center gap-2 font-semibold text-ink">
                                    <Wallet class="size-4 text-brand-700" aria-hidden="true" />
                                    Au comptoir
                                </span>
                                <span class="mt-0.5 block text-xs leading-5 text-muted">
                                    Vous réglez sur place après validation de la commande.
                                </span>
                            </span>
                        </label>

                        <label
                            class="flex items-start gap-3 rounded-xl border px-3.5 py-3 text-sm"
                            :class="settings.online_payment_enabled && onlinePaymentReady
                                ? 'cursor-pointer border-line'
                                : 'border-dashed border-line/80 opacity-70'"
                        >
                            <input
                                v-model="paymentMethod"
                                type="radio"
                                value="online"
                                class="mt-0.5 size-4 text-brand-700"
                                :disabled="!settings.online_payment_enabled || !onlinePaymentReady"
                            />
                            <span class="min-w-0">
                                <span class="flex items-center gap-2 font-semibold text-ink">
                                    <CreditCard class="size-4 text-brand-700" aria-hidden="true" />
                                    En ligne
                                    <AppBadge v-if="!onlinePaymentReady" variant="neutral">Bientôt</AppBadge>
                                </span>
                                <span class="mt-0.5 block text-xs leading-5 text-muted">
                                    Le paiement mobile est en cours d’activation. En attendant, choisissez le comptoir.
                                </span>
                            </span>
                        </label>
                    </div>
                </div>
            </div>

            <p
                v-if="settings.notice"
                class="border-t border-line/80 bg-amber-50/70 px-5 py-3 text-xs leading-5 text-amber-900 sm:px-7 dark:bg-amber-950/20 dark:text-amber-200"
            >
                {{ settings.notice }}
            </p>
        </section>

        <div
            v-if="firstError"
            class="flex items-start gap-2 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            <AlertTriangle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>{{ firstError }}</span>
        </div>

        <div class="grid items-start gap-6 lg:grid-cols-[1.55fr_1fr]">
            <div class="space-y-6">
                <AppCard
                    v-for="group in menu"
                    :key="group.id ?? group.slug"
                    :title="group.name"
                    :description="`${group.products.length} produit(s)`"
                    padding="none"
                >
                    <div class="divide-y divide-line/80">
                        <article
                            v-for="product in group.products"
                            :key="product.id"
                            class="flex items-start gap-3 px-5 py-4 sm:px-6"
                        >
                            <img
                                v-if="product.image_url"
                                :src="product.image_url"
                                :alt="product.name"
                                class="size-20 shrink-0 rounded-xl object-cover ring-1 ring-line"
                                loading="lazy"
                            />
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-[14px] font-semibold text-ink">{{ product.name }}</h3>
                                    <AppBadge v-if="!product.is_available" variant="danger">Indisponible</AppBadge>
                                </div>
                                <p v-if="product.description" class="text-xs leading-5 text-muted">
                                    {{ product.description }}
                                </p>
                                <p v-if="!product.is_available && product.reason" class="text-xs leading-5 text-rose-600 dark:text-rose-400">
                                    {{ product.reason }}
                                </p>
                                <p class="text-[13px] font-semibold text-brand-700 dark:text-brand-400">
                                    {{ formatMinor(product.price_minor) }}
                                </p>

                                <div v-if="product.requires_variant && product.variants.length > 0" class="pt-1">
                                    <select
                                        v-model="variantChoice[product.id]"
                                        class="w-full max-w-xs rounded-lg border border-line bg-raised px-2.5 py-1.5 text-xs text-ink"
                                        :disabled="!product.is_available"
                                    >
                                        <option
                                            v-for="variant in product.variants"
                                            :key="variant.id"
                                            :value="variant.id"
                                            :disabled="!variant.is_available"
                                        >
                                            {{ variant.name }} · {{ formatMinor(variant.price_minor) }}
                                        </option>
                                    </select>
                                </div>
                            </div>

                            <div class="flex items-start justify-end">
                                <AppButton
                                    size="sm"
                                    variant="secondary"
                                    :disabled="!product.is_available"
                                    @click="addProduct(product)"
                                >
                                    <template #icon><Plus class="size-4" /></template>
                                    Ajouter
                                </AppButton>
                            </div>
                        </article>
                    </div>
                </AppCard>

                <AppCard v-if="menu.length === 0" title="Menu indisponible" description="Aucun produit commandable pour le moment.">
                    <p class="text-sm text-muted">Le restaurant n’a pas encore publié de produit avec un prix actif.</p>
                </AppCard>
            </div>

            <aside class="space-y-4 lg:sticky lg:top-4">
                <AppCard title="Votre panier" :description="totalQuantity === 0 ? 'Aucun article' : `${totalQuantity} article(s)`" padding="none">
                    <div v-if="cart.length === 0" class="px-5 py-10 text-center sm:px-6">
                        <span class="mx-auto grid size-12 place-items-center rounded-2xl bg-muted-surface text-muted">
                            <ShoppingBag class="size-5" aria-hidden="true" />
                        </span>
                        <p class="mt-3 text-sm font-semibold text-ink">Panier vide</p>
                        <p class="mt-1 text-xs leading-5 text-muted">Ajoutez un plat depuis le menu pour commencer.</p>
                    </div>

                    <div v-else class="divide-y divide-line/80">
                        <div v-for="line in cart" :key="line.key" class="flex items-start gap-3 px-5 py-3.5 sm:px-6">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[13px] font-semibold text-ink">{{ line.name }}</p>
                                <p v-if="line.variant_name" class="text-[11px] text-muted">{{ line.variant_name }}</p>
                                <p class="text-[11px] text-muted">{{ formatMinor(line.unit_price_minor) }} / unité</p>
                            </div>

                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    class="grid size-7 place-items-center rounded-lg border border-line text-ink hover:bg-muted-surface"
                                    :aria-label="`Diminuer ${line.name}`"
                                    @click="decrement(line)"
                                >
                                    <Minus class="size-3.5" />
                                </button>
                                <span class="w-6 text-center text-[13px] font-semibold tabular-nums">{{ line.quantity }}</span>
                                <button
                                    type="button"
                                    class="grid size-7 place-items-center rounded-lg border border-line text-ink hover:bg-muted-surface"
                                    :aria-label="`Augmenter ${line.name}`"
                                    @click="increment(line)"
                                >
                                    <Plus class="size-3.5" />
                                </button>
                                <button
                                    type="button"
                                    class="ml-1 grid size-7 place-items-center rounded-lg text-muted hover:text-rose-600"
                                    :aria-label="`Retirer ${line.name}`"
                                    @click="removeLine(line)"
                                >
                                    <Trash2 class="size-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="space-y-4 border-t border-line/80 px-5 py-4 sm:px-6">
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted">Total</span>
                            <span class="font-display text-lg font-semibold text-ink">{{ formatMinor(subtotalMinor) }}</span>
                        </div>

                        <div class="space-y-2.5">
                            <AppInput v-model="customerName" label="Votre nom (optionnel)" :error="form.errors.customer_name" placeholder="Ex. Aya" />
                            <AppInput
                                v-model="customerPhone"
                                type="tel"
                                label="Téléphone (optionnel)"
                                :error="form.errors.customer_phone"
                                placeholder="Pour vous joindre si besoin"
                            />
                            <div>
                                <label for="order-notes" class="mb-1.5 block text-[13px] font-semibold text-ink">
                                    Instructions
                                </label>
                                <textarea
                                    id="order-notes"
                                    v-model="notes"
                                    rows="2"
                                    maxlength="1000"
                                    class="w-full rounded-xl border border-line bg-raised px-3 py-2 text-sm text-ink placeholder:text-muted/70 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20"
                                    placeholder="Allergies, sans piment, etc."
                                />
                                <p v-if="form.errors.notes" class="mt-1 text-xs text-rose-600">{{ form.errors.notes }}</p>
                            </div>
                        </div>

                        <AppButton
                            block
                            :loading="form.processing"
                            :disabled="cart.length === 0 || form.processing"
                            @click="submit"
                        >
                            <template #icon><ShoppingCart class="size-4" /></template>
                            Envoyer la demande
                        </AppButton>

                        <p class="flex items-start gap-1.5 text-[11px] leading-5 text-muted">
                            <Check class="mt-0.5 size-3.5 shrink-0 text-emerald-600" aria-hidden="true" />
                            Aucun paiement n’est débité maintenant. Le personnel confirme la commande avant préparation.
                        </p>
                    </div>
                </AppCard>
            </aside>
        </div>
    </div>
</template>
