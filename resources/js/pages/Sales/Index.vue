<script setup lang="ts">
import { computed } from 'vue';
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import {
    CreditCard,
    Pause,
    Play,
    Plus,
    ReceiptText,
    RotateCcw,
    Trash2,
    Wallet,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatCurrency, formatDateTime } from '@/lib/utils';

type Option = { value: string | number; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface SaleItem {
    id: number;
    product_name: string;
    quantity: number;
    total_minor: number;
}

interface SalePayment {
    id: number;
    method: string;
    amount_minor: number;
    status: string;
    provider_reference: string | null;
}

interface SaleRow {
    id: number;
    number: string;
    status: string;
    currency_code: string;
    subtotal_minor: number;
    tax_minor: number;
    discount_minor: number;
    total_minor: number;
    confirmed_minor: number;
    validated_at: string | null;
    created_at: string;
    items: SaleItem[];
    payments: SalePayment[];
    refunded_minor: number;
}

interface PaymentDraft {
    method: string;
    amount_minor: number;
    provider: string;
    provider_reference: string;
}

const props = defineProps<{
    sales: SaleRow[];
    currencyCode: string;
    methods: Array<'cash' | 'card' | 'mobile_money'>;
    can: { create: boolean; refund: boolean };
}>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['sales'] }),
    { mode: 'rest', background: 'pause' },
);

function createValidationForm(sale: SaleRow) {
    return useForm({
        payments: [{
            method: 'cash',
            amount_minor: Math.max(0, sale.total_minor - sale.discount_minor),
            provider: '',
            provider_reference: '',
        }] as PaymentDraft[],
        discount_minor: 0,
        discount_reason: '',
    });
}

function createRefundForm() {
    return useForm({
        amount_minor: 0,
        reason: '',
        payment_id: '' as string | number,
    });
}

type ValidationForm = ReturnType<typeof createValidationForm>;
type RefundForm = ReturnType<typeof createRefundForm>;

const validationForms = new Map<number, ValidationForm>();
const refundForms = new Map<number, RefundForm>();

function validationFormFor(sale: SaleRow): ValidationForm {
    let form = validationForms.get(sale.id);

    if (form === undefined) {
        form = createValidationForm(sale);
        validationForms.set(sale.id, form);
    }

    return form;
}

function refundFormFor(sale: SaleRow): RefundForm {
    let form = refundForms.get(sale.id);

    if (form === undefined) {
        form = createRefundForm();
        refundForms.set(sale.id, form);
    }

    return form;
}

const statusLabels: Record<string, string> = {
    draft: 'Brouillon',
    validated: 'Validée',
    refunded: 'Remboursée',
};

const statusVariants: Record<string, BadgeVariant> = {
    draft: 'warning',
    validated: 'success',
    refunded: 'danger',
};

const paymentStatusLabels: Record<string, string> = {
    confirmed: 'Confirmé',
    pending: 'En attente',
    refunded: 'Remboursé',
};

const paymentStatusVariants: Record<string, BadgeVariant> = {
    confirmed: 'success',
    pending: 'warning',
    refunded: 'info',
};

const methodLabels: Record<string, string> = {
    cash: 'Espèces',
    card: 'Carte',
    mobile_money: 'Mobile Money',
};

const mobileProviderOptions: Option[] = [
    { value: 'mtn', label: 'MTN' },
    { value: 'orange', label: 'Orange' },
    { value: 'moov', label: 'Moov' },
    { value: 'wave', label: 'Wave' },
];

const methodOptions = computed<Option[]>(() => props.methods.map((method) => ({
    value: method,
    label: methodLabels[method] ?? method,
})));

function statusLabel(status: string): string {
    return statusLabels[status] ?? status;
}

function methodLabel(method: string): string {
    return methodLabels[method] ?? method;
}

function paymentSum(form: ValidationForm): number {
    return form.payments.reduce((total, payment) => total + (Number(payment.amount_minor) || 0), 0);
}

function dueMinor(sale: SaleRow, form: ValidationForm): number {
    return Math.max(0, sale.total_minor - (Number(form.discount_minor) || 0));
}

function paymentOptions(sale: SaleRow): Option[] {
    return [
        { value: '', label: 'Aucun paiement précisé' },
        ...sale.payments.map((payment) => ({
            value: payment.id,
            label: `${methodLabel(payment.method)} · ${formatCurrency(payment.amount_minor, sale.currency_code)} (#${payment.id})`,
        })),
    ];
}

function addPayment(sale: SaleRow): void {
    validationFormFor(sale).payments.push({
        method: 'cash',
        amount_minor: 0,
        provider: '',
        provider_reference: '',
    });
}

function removePayment(sale: SaleRow, index: number): void {
    const form = validationFormFor(sale);

    if (form.payments.length > 1) {
        form.payments.splice(index, 1);
    }
}

function submitValidation(sale: SaleRow): void {
    validationFormFor(sale)
        .transform((data) => ({
            payments: data.payments.map((payment) => ({
                method: payment.method,
                amount_minor: Number(payment.amount_minor) || 0,
                provider: payment.method === 'mobile_money' ? payment.provider : null,
                provider_reference: payment.method === 'cash' ? null : payment.provider_reference,
            })),
            discount_minor: Number(data.discount_minor) || 0,
            discount_reason: data.discount_reason,
        }))
        .post(`/sales/${sale.id}/validate`, { preserveScroll: true });
}

function submitRefund(sale: SaleRow): void {
    refundFormFor(sale)
        .transform((data) => ({
            amount_minor: Number(data.amount_minor) || 0,
            reason: data.reason,
            payment_id: data.payment_id === '' || data.payment_id === null ? null : Number(data.payment_id),
        }))
        .post(`/sales/${sale.id}/refund`, {
            preserveScroll: true,
            onSuccess: () => refundFormFor(sale).reset(),
        });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Ventes" />

        <PageHeader
            eyebrow="Exploitation"
            title="Ventes"
            description="Validation des ventes brouillons, paiements mixtes et remboursements compensatoires."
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
            class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-300"
            role="note"
        >
            Les paiements par carte et Mobile Money restent <strong>pending</strong> : ils ne sont pas comptés comme encaissés
            et n’alimentent pas la session de caisse. Seuls les paiements en espèces confirmés sont reçus immédiatement.
        </div>

        <div v-if="props.sales.length > 0" class="grid gap-4 xl:grid-cols-2">
            <AppCard v-for="sale in props.sales" :key="sale.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ sale.number }}</h2>
                        <p class="mt-1 text-xs text-muted">
                            Créée le {{ formatDateTime(sale.created_at) }}
                            <template v-if="sale.validated_at"> · validée le {{ formatDateTime(sale.validated_at) }}</template>
                        </p>
                    </div>
                </template>
                <template #actions>
                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                        <AppBadge :variant="statusVariants[sale.status] ?? 'neutral'" dot>{{ statusLabel(sale.status) }}</AppBadge>
                        <AppBadge v-if="sale.refunded_minor > 0" variant="info">
                            Remboursé : {{ formatCurrency(sale.refunded_minor, sale.currency_code) }}
                        </AppBadge>
                    </div>
                </template>

                <div class="space-y-3">
                    <div v-if="sale.items.length > 0" class="space-y-2">
                        <div
                            v-for="item in sale.items"
                            :key="item.id"
                            class="flex flex-wrap items-center gap-2 rounded-xl border border-line px-3 py-2.5"
                        >
                            <p class="min-w-0 flex-1 truncate text-[13px] font-semibold text-ink">
                                {{ item.quantity }} × {{ item.product_name }}
                            </p>
                            <span class="text-xs font-medium text-ink">{{ formatCurrency(item.total_minor, sale.currency_code) }}</span>
                        </div>
                    </div>

                    <div class="grid gap-2 rounded-xl bg-muted-surface/60 px-3 py-3 text-[12px] sm:grid-cols-2">
                        <p class="text-muted">Sous-total : <span class="font-semibold text-ink">{{ formatCurrency(sale.subtotal_minor, sale.currency_code) }}</span></p>
                        <p class="text-muted">Taxes : <span class="font-semibold text-ink">{{ formatCurrency(sale.tax_minor, sale.currency_code) }}</span></p>
                        <p class="text-muted">Remise : <span class="font-semibold text-ink">{{ formatCurrency(sale.discount_minor, sale.currency_code) }}</span></p>
                        <p class="text-muted">Total : <span class="font-semibold text-ink">{{ formatCurrency(sale.total_minor, sale.currency_code) }}</span></p>
                        <p class="text-muted">Encaissé : <span class="font-semibold text-ink">{{ formatCurrency(sale.confirmed_minor, sale.currency_code) }}</span></p>
                    </div>

                    <div v-if="sale.payments.length > 0" class="space-y-2 border-t border-line/80 pt-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Paiements</p>
                        <div
                            v-for="payment in sale.payments"
                            :key="payment.id"
                            class="flex flex-wrap items-center gap-2 rounded-lg border border-line px-3 py-2 text-xs"
                        >
                            <span class="font-semibold text-ink">{{ methodLabel(payment.method) }}</span>
                            <span class="text-muted">{{ formatCurrency(payment.amount_minor, sale.currency_code) }}</span>
                            <AppBadge :variant="paymentStatusVariants[payment.status] ?? 'neutral'" dot>
                                {{ paymentStatusLabels[payment.status] ?? payment.status }}
                            </AppBadge>
                            <span v-if="payment.provider_reference" class="min-w-0 truncate text-[11px] text-muted">
                                {{ payment.provider_reference }}
                            </span>
                        </div>
                    </div>

                    <form
                        v-if="sale.status === 'draft' && props.can.create"
                        class="space-y-3 border-t border-line/80 pt-4"
                        @submit.prevent="submitValidation(sale)"
                    >
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Valider la vente</p>

                        <div
                            v-for="(payment, index) in validationFormFor(sale).payments"
                            :key="index"
                            class="grid items-start gap-3 rounded-xl border border-line p-3 sm:grid-cols-2"
                        >
                            <AppSelect
                                v-model="payment.method"
                                label="Méthode"
                                :options="methodOptions"
                                :error="validationFormFor(sale).errors[`payments.${index}.method`]"
                            />
                            <AppInput
                                v-model.number="payment.amount_minor"
                                type="number"
                                inputmode="numeric"
                                label="Montant (unités mineures)"
                                :error="validationFormFor(sale).errors[`payments.${index}.amount_minor`]"
                            />
                            <AppSelect
                                v-if="payment.method === 'mobile_money'"
                                v-model="payment.provider"
                                label="Opérateur"
                                :options="mobileProviderOptions"
                                :error="validationFormFor(sale).errors[`payments.${index}.provider`]"
                            />
                            <AppInput
                                v-if="payment.method === 'card'"
                                v-model="payment.provider"
                                label="Prestataire (optionnel)"
                                :error="validationFormFor(sale).errors[`payments.${index}.provider`]"
                            />
                            <AppInput
                                v-if="payment.method !== 'cash'"
                                v-model="payment.provider_reference"
                                :label="payment.method === 'mobile_money' ? 'Référence Mobile Money' : 'Référence carte (optionnelle)'"
                                :error="validationFormFor(sale).errors[`payments.${index}.provider_reference`]"
                            />
                            <AppButton
                                size="sm"
                                variant="ghost"
                                class="sm:mt-6 sm:justify-self-end"
                                :aria-label="`Retirer le paiement ${index + 1}`"
                                :disabled="validationFormFor(sale).payments.length === 1"
                                @click="removePayment(sale, index)"
                            >
                                <template #icon><Trash2 class="size-4" /></template>
                            </AppButton>
                        </div>

                        <AppButton size="sm" variant="secondary" @click="addPayment(sale)">
                            <template #icon><Plus class="size-4" /></template>
                            Ajouter un paiement
                        </AppButton>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <AppInput
                                v-model.number="validationFormFor(sale).discount_minor"
                                type="number"
                                inputmode="numeric"
                                label="Remise (unités mineures, optionnelle)"
                                :error="validationFormFor(sale).errors.discount_minor"
                            />
                            <AppInput
                                v-model="validationFormFor(sale).discount_reason"
                                label="Motif de la remise"
                                :error="validationFormFor(sale).errors.discount_reason"
                            />
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line bg-muted-surface/60 px-3 py-2.5">
                            <div class="text-xs text-muted">
                                <p>
                                    Somme des paiements :
                                    <span class="font-semibold text-ink">{{ formatCurrency(paymentSum(validationFormFor(sale)), sale.currency_code) }}</span>
                                </p>
                                <p>
                                    Montant attendu :
                                    <span class="font-semibold text-ink">{{ formatCurrency(dueMinor(sale, validationFormFor(sale)), sale.currency_code) }}</span>
                                </p>
                            </div>
                            <AppBadge
                                :variant="paymentSum(validationFormFor(sale)) === dueMinor(sale, validationFormFor(sale)) ? 'success' : 'danger'"
                                dot
                            >
                                {{ paymentSum(validationFormFor(sale)) === dueMinor(sale, validationFormFor(sale)) ? 'Total équilibré' : 'Total à corriger' }}
                            </AppBadge>
                        </div>

                        <p class="text-[11px] leading-5 text-muted">
                            La somme des paiements doit être égale au total après remise. Carte et Mobile Money restent
                            en attente et ne sont pas comptés comme encaissés ; seule la validation en espèces alimente la caisse.
                        </p>

                        <AppButton type="submit" :loading="validationFormFor(sale).processing">
                            <template #icon><CreditCard class="size-4" /></template>
                            Valider la vente
                        </AppButton>
                    </form>

                    <form
                        v-if="sale.status !== 'draft' && props.can.refund"
                        class="space-y-3 border-t border-line/80 pt-4"
                        @submit.prevent="submitRefund(sale)"
                    >
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Remboursement</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <AppInput
                                v-model.number="refundFormFor(sale).amount_minor"
                                type="number"
                                inputmode="numeric"
                                label="Montant (unités mineures)"
                                :error="refundFormFor(sale).errors.amount_minor"
                            />
                            <AppSelect
                                v-model="refundFormFor(sale).payment_id"
                                label="Paiement concerné (optionnel)"
                                :options="paymentOptions(sale)"
                                :error="refundFormFor(sale).errors.payment_id"
                            />
                        </div>
                        <AppInput
                            v-model="refundFormFor(sale).reason"
                            label="Motif du remboursement"
                            :error="refundFormFor(sale).errors.reason"
                        />
                        <p class="text-[11px] leading-5 text-muted">
                            Le remboursement est compensatoire : la vente n’est ni modifiée ni supprimée ; seules les espèces confirmées génèrent une sortie de caisse.
                        </p>
                        <AppButton type="submit" variant="danger" :loading="refundFormFor(sale).processing">
                            <template #icon><RotateCcw class="size-4" /></template>
                            Rembourser
                        </AppButton>
                    </form>
                </div>

                <template #footer>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
                        <span class="inline-flex items-center gap-1.5">
                            <ReceiptText class="size-3.5" />
                            {{ sale.items.length }} ligne(s) · {{ formatCurrency(sale.total_minor, sale.currency_code) }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <Wallet class="size-3.5" />
                            {{ formatCurrency(sale.confirmed_minor, sale.currency_code) }} encaissés
                        </span>
                    </div>
                </template>
            </AppCard>
        </div>

        <AppCard v-else title="Aucune vente" description="Les ventes issues des commandes apparaîtront ici.">
            <EmptyState
                :icon="ReceiptText"
                title="Aucune vente enregistrée"
                description="Les ventes brouillons créées depuis le service pourront être validées ici."
            />
        </AppCard>
    </div>
</template>
