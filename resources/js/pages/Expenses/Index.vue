<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { CircleDollarSign, FileBarChart2, Plus, ReceiptText, Wallet, X } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';
import type { SharedPageProps } from '@/types';

type Option = { value: string | number; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface ExpenseRow {
    id: number;
    reference: string;
    description: string;
    amountMinor: number;
    currencyCode: string;
    status: string;
    expenseDate: string;
    createdAt: string;
    categoryName: string | null;
    supplierName: string | null;
}

interface Category {
    id: number;
    name: string;
    slug: string;
}

interface Supplier {
    id: number;
    name: string;
}

interface TreasuryAccount {
    id: number;
    name: string;
    code: string;
    currencyCode: string;
    currentBalanceMinor: number;
}

const props = defineProps<{
    expenses: ExpenseRow[];
    categories: Category[];
    suppliers: Supplier[];
    accounts: TreasuryAccount[];
    totals: { pendingMinor: number; paidMinor: number; engagedMinor: number };
    currencyCode: string;
    can: { manage: boolean; viewTreasury: boolean; viewReports: boolean };
}>();

const page = usePage<SharedPageProps>();

const today = new Date().toISOString().slice(0, 10);

const categoryForm = useForm({
    name: '',
    slug: '',
    description: '',
});

const expenseForm = useForm({
    expense_category_id: '' as string | number,
    supplier_id: '' as string | number,
    description: '',
    amount_minor: '' as string | number,
    expense_date: today,
});

const paymentAccounts = ref<Record<number, string | number>>({});
const cancelReasons = ref<Record<number, string>>({});

const statusLabels: Record<string, string> = {
    pending: 'En attente',
    paid: 'Réglée',
    cancelled: 'Annulée',
};

const statusVariants: Record<string, BadgeVariant> = {
    pending: 'warning',
    paid: 'success',
    cancelled: 'danger',
};

const categoryOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir une catégorie' },
    ...props.categories.map((category) => ({ value: category.id, label: category.name })),
]);

const supplierOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucun fournisseur' },
    ...props.suppliers.map((supplier) => ({ value: supplier.id, label: supplier.name })),
]);

const firstError = computed<string | null>(() => {
    const forms = [categoryForm, expenseForm];
    for (const form of forms) {
        const message = Object.values(form.errors).find((value) => typeof value === 'string' && value.length > 0);
        if (typeof message === 'string' && message.length > 0) {
            return message;
        }
    }

    const shared = Object.values(page.props.errors).find((value) => typeof value === 'string' && value.length > 0);

    return typeof shared === 'string' && shared.length > 0 ? shared : null;
});

function formatMinor(amount: number, currencyCode: string = props.currencyCode): string {
    return `${new Intl.NumberFormat('fr-FR').format(amount)} ${currencyCode}`;
}

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-FR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).format(new Date(`${value}T12:00:00`));
}

function statusVariant(status: string): BadgeVariant {
    return statusVariants[status] ?? 'neutral';
}

function submitCategory(): void {
    categoryForm.post('/expenses/categories', {
        preserveScroll: true,
        onSuccess: () => {
            categoryForm.reset();
        },
    });
}

function submitExpense(): void {
    expenseForm.post('/expenses', {
        preserveScroll: true,
        onSuccess: () => {
            expenseForm.reset('supplier_id', 'description', 'amount_minor');
        },
    });
}

function payExpense(expense: ExpenseRow): void {
    const accountId = paymentAccounts.value[expense.id];

    if (accountId === undefined || accountId === '') {
        return;
    }

    router.post(`/expenses/${expense.id}/pay`, { treasury_account_id: accountId }, { preserveScroll: true });
}

function cancelExpense(expense: ExpenseRow): void {
    router.post(
        `/expenses/${expense.id}/cancel`,
        { reason: cancelReasons.value[expense.id] || 'Dépense annulée' },
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Dépenses" />

        <PageHeader
            eyebrow="Finances"
            title="Dépenses"
            description="Engagez une dépense, puis réglez-la depuis un compte de trésorerie. Chaque règlement produit une écriture unique et traçable."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Pièces traçables</AppBadge>
                <AppButton v-if="props.can.viewTreasury" size="sm" variant="secondary" href="/treasury">
                    <template #icon><Wallet class="size-4" /></template>
                    Trésorerie
                </AppButton>
                <AppButton v-if="props.can.viewReports" size="sm" variant="secondary" href="/reports?type=expenses">
                    <template #icon><FileBarChart2 class="size-4" /></template>
                    Rapport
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

        <div class="grid gap-4 sm:grid-cols-3">
            <StatCard label="Engagé" :value="formatMinor(props.totals.engagedMinor)" tone="brand" :icon="ReceiptText" />
            <StatCard label="En attente" :value="formatMinor(props.totals.pendingMinor)" tone="accent" :icon="CircleDollarSign" />
            <StatCard label="Réglé" :value="formatMinor(props.totals.paidMinor)" tone="info" :icon="Wallet" />
        </div>

        <div v-if="props.can.manage" class="grid gap-4 xl:grid-cols-2">
            <AppCard title="Nouvelle catégorie" description="Une catégorie active est nécessaire pour engager une dépense." padding="none">
                <form class="grid gap-4 p-5 sm:p-6" @submit.prevent="submitCategory">
                    <AppInput v-model="categoryForm.name" label="Nom" :error="categoryForm.errors.name" required />
                    <AppInput v-model="categoryForm.slug" label="Libellé technique" placeholder="ex. fournitures" :error="categoryForm.errors.slug" required />
                    <AppInput v-model="categoryForm.description" label="Description" :error="categoryForm.errors.description" />
                    <div>
                        <AppButton type="submit" size="sm" :loading="categoryForm.processing">
                            <template #icon><Plus class="size-4" /></template>
                            Créer la catégorie
                        </AppButton>
                    </div>
                </form>
            </AppCard>

            <AppCard title="Nouvelle dépense" description="La référence DEP est générée à l’enregistrement." padding="none">
                <form class="grid gap-4 p-5 sm:p-6" @submit.prevent="submitExpense">
                    <AppSelect v-model="expenseForm.expense_category_id" label="Catégorie" :options="categoryOptions" :error="expenseForm.errors.expense_category_id" required />
                    <AppSelect v-model="expenseForm.supplier_id" label="Fournisseur" :options="supplierOptions" :error="expenseForm.errors.supplier_id" />
                    <AppInput v-model="expenseForm.description" label="Description" :error="expenseForm.errors.description" required />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="expenseForm.amount_minor" label="Montant (plus petit unité)" type="number" min="1" :error="expenseForm.errors.amount_minor" required />
                        <AppInput v-model="expenseForm.expense_date" label="Date" type="date" :error="expenseForm.errors.expense_date" required />
                    </div>
                    <div>
                        <AppButton type="submit" size="sm" :loading="expenseForm.processing" :disabled="props.categories.length === 0">
                            <template #icon><Plus class="size-4" /></template>
                            Engager la dépense
                        </AppButton>
                    </div>
                </form>
            </AppCard>
        </div>

        <div v-if="props.expenses.length > 0" class="grid gap-4 xl:grid-cols-2">
            <AppCard v-for="expense in props.expenses" :key="expense.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ expense.reference }}</h2>
                        <p class="mt-1 text-xs text-muted">{{ expense.description }}</p>
                    </div>
                </template>
                <template #actions>
                    <AppBadge :variant="statusVariant(expense.status)" dot>
                        {{ statusLabels[expense.status] ?? expense.status }}
                    </AppBadge>
                </template>

                <div class="space-y-3">
                    <div class="rounded-xl border border-line bg-muted-surface/40 px-3 py-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Montant</p>
                        <p class="mt-1 font-display text-lg font-semibold text-ink">
                            {{ formatMinor(expense.amountMinor, expense.currencyCode) }}
                        </p>
                    </div>

                    <div class="grid gap-2 text-xs text-muted">
                        <p v-if="expense.categoryName">Catégorie · {{ expense.categoryName }}</p>
                        <p v-if="expense.supplierName">Fournisseur · {{ expense.supplierName }}</p>
                        <p>Date · {{ formatDate(expense.expenseDate) }}</p>
                    </div>

                    <div v-if="props.can.manage && expense.status === 'pending'" class="space-y-2 border-t border-line/80 pt-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Compte de règlement</p>
                        <select
                            class="h-9 w-full rounded-lg border border-line bg-raised px-2 text-xs text-ink shadow-sm outline-none focus:border-brand-500"
                            :value="paymentAccounts[expense.id] ?? ''"
                            :aria-label="`Compte de règlement de ${expense.reference}`"
                            @change="paymentAccounts[expense.id] = ($event.target as HTMLSelectElement).value"
                        >
                            <option value="">Choisir un compte</option>
                            <option v-for="account in props.accounts" :key="account.id" :value="account.id">
                                {{ account.code }} · {{ formatMinor(account.currentBalanceMinor, account.currencyCode) }}
                            </option>
                        </select>
                        <div class="flex flex-wrap items-center gap-2">
                            <AppButton size="sm" :disabled="paymentAccounts[expense.id] === undefined || paymentAccounts[expense.id] === ''" @click="payExpense(expense)">
                                <template #icon><Wallet class="size-4" /></template>
                                Régler
                            </AppButton>
                            <AppInput
                                v-model="cancelReasons[expense.id]"
                                placeholder="Motif d’annulation"
                                :aria-label="`Motif d’annulation de ${expense.reference}`"
                            />
                            <AppButton size="sm" variant="danger" @click="cancelExpense(expense)">
                                <template #icon><X class="size-4" /></template>
                                Annuler
                            </AppButton>
                        </div>
                    </div>
                </div>
            </AppCard>
        </div>

        <AppCard v-else title="Aucune dépense" description="Les dépenses de l’établissement actif apparaîtront ici.">
            <EmptyState
                :icon="ReceiptText"
                title="Aucune dépense enregistrée"
                description="Créez une catégorie, puis engagez une dépense pour la régler depuis la trésorerie."
            />
        </AppCard>
    </div>
</template>
