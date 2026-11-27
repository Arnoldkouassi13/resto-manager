<script setup lang="ts">
import { computed } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { ArrowDownLeft, ArrowUpRight, FileBarChart2, Landmark, Plus, Wallet } from '@lucide/vue';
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

interface TreasuryAccount {
    id: number;
    name: string;
    code: string;
    currencyCode: string;
    openingBalanceMinor: number;
    currentBalanceMinor: number;
    isActive: boolean;
    isGlobal: boolean;
}

interface TreasuryTransaction {
    id: number;
    number: string;
    direction: string;
    amountMinor: number;
    currencyCode: string;
    sourceType: string | null;
    sourceId: number | null;
    description: string;
    transactionDate: string;
    accountCode: string;
    accountName: string;
}

const props = defineProps<{
    accounts: TreasuryAccount[];
    transactions: TreasuryTransaction[];
    totals: { inMinor: number; outMinor: number; netMinor: number; balanceMinor: number };
    currencyCode: string;
    can: { view: boolean; manage: boolean; viewReports: boolean };
}>();

const page = usePage<SharedPageProps>();

const today = new Date().toISOString().slice(0, 10);

const accountForm = useForm({
    name: '',
    code: '',
    currency_code: props.currencyCode,
    opening_balance_minor: '0' as string | number,
    is_global: false,
});

const transactionForm = useForm({
    treasury_account_id: '' as string | number,
    direction: 'in' as string,
    amount_minor: '' as string | number,
    description: '',
    transaction_date: today,
});

const directionOptions: Option[] = [
    { value: 'in', label: 'Entrée' },
    { value: 'out', label: 'Sortie' },
];

const accountOptions = computed<Option[]>(() => [
    { value: '', label: 'Choisir un compte' },
    ...props.accounts
        .filter((account) => account.isActive)
        .map((account) => ({ value: account.id, label: `${account.code} · ${account.name}` })),
]);

const firstError = computed<string | null>(() => {
    const forms = [accountForm, transactionForm];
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

function directionVariant(direction: string): BadgeVariant {
    return direction === 'in' ? 'success' : 'warning';
}

function submitAccount(): void {
    accountForm.post('/treasury/accounts', {
        preserveScroll: true,
        onSuccess: () => {
            accountForm.reset('name', 'code', 'opening_balance_minor', 'is_global');
        },
    });
}

function submitTransaction(): void {
    transactionForm.post('/treasury/transactions', {
        preserveScroll: true,
        onSuccess: () => {
            transactionForm.reset('amount_minor', 'description');
        },
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Trésorerie" />

        <PageHeader
            eyebrow="Finances"
            title="Trésorerie"
            description="Suivez les comptes de l’établissement et chaque mouvement signé. Une sortie refusée si elle rendrait le solde négatif."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Soldes verrouillés</AppBadge>
                <AppButton v-if="props.can.viewReports" size="sm" variant="secondary" href="/reports?type=treasury">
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

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatCard label="Solde disponible" :value="formatMinor(props.totals.balanceMinor)" tone="brand" :icon="Landmark" />
            <StatCard label="Entrées" :value="formatMinor(props.totals.inMinor)" tone="info" :icon="ArrowDownLeft" />
            <StatCard label="Sorties" :value="formatMinor(props.totals.outMinor)" tone="accent" :icon="ArrowUpRight" />
            <StatCard label="Net" :value="formatMinor(props.totals.netMinor)" tone="neutral" :icon="Wallet" />
        </div>

        <div v-if="props.can.manage" class="grid gap-4 xl:grid-cols-2">
            <AppCard title="Nouveau compte" description="Un compte global est partagé par tous les établissements du tenant." padding="none">
                <form class="grid gap-4 p-5 sm:p-6" @submit.prevent="submitAccount">
                    <AppInput v-model="accountForm.name" label="Nom" :error="accountForm.errors.name" required />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="accountForm.code" label="Code" :error="accountForm.errors.code" required />
                        <AppInput v-model="accountForm.currency_code" label="Devise" :error="accountForm.errors.currency_code" required />
                    </div>
                    <AppInput v-model="accountForm.opening_balance_minor" label="Solde d’ouverture (plus petit unité)" type="number" min="0" :error="accountForm.errors.opening_balance_minor" />
                    <label class="flex items-center gap-2 text-sm text-ink">
                        <input v-model="accountForm.is_global" type="checkbox" class="size-4 rounded border-line" />
                        Compte global du tenant
                    </label>
                    <div>
                        <AppButton type="submit" size="sm" :loading="accountForm.processing">
                            <template #icon><Plus class="size-4" /></template>
                            Créer le compte
                        </AppButton>
                    </div>
                </form>
            </AppCard>

            <AppCard title="Nouveau mouvement" description="Les écritures manuelles complètent les règlements de dépenses." padding="none">
                <form class="grid gap-4 p-5 sm:p-6" @submit.prevent="submitTransaction">
                    <AppSelect v-model="transactionForm.treasury_account_id" label="Compte" :options="accountOptions" :error="transactionForm.errors.treasury_account_id" required />
                    <AppSelect v-model="transactionForm.direction" label="Sens" :options="directionOptions" :error="transactionForm.errors.direction" required />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="transactionForm.amount_minor" label="Montant (plus petit unité)" type="number" min="1" :error="transactionForm.errors.amount_minor" required />
                        <AppInput v-model="transactionForm.transaction_date" label="Date" type="date" :error="transactionForm.errors.transaction_date" required />
                    </div>
                    <AppInput v-model="transactionForm.description" label="Description" :error="transactionForm.errors.description" required />
                    <div>
                        <AppButton type="submit" size="sm" :loading="transactionForm.processing" :disabled="props.accounts.length === 0">
                            <template #icon><Plus class="size-4" /></template>
                            Enregistrer le mouvement
                        </AppButton>
                    </div>
                </form>
            </AppCard>
        </div>

        <div v-if="props.accounts.length > 0" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <AppCard v-for="account in props.accounts" :key="account.id" padding="none">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">{{ account.code }}</h2>
                        <p class="mt-1 text-xs text-muted">{{ account.name }}</p>
                    </div>
                </template>
                <template #actions>
                    <AppBadge :variant="account.isActive ? 'success' : 'danger'" dot>
                        {{ account.isActive ? 'Actif' : 'Inactif' }}
                    </AppBadge>
                </template>
                <div class="space-y-2">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Solde courant</p>
                    <p class="font-display text-lg font-semibold text-ink">{{ formatMinor(account.currentBalanceMinor, account.currencyCode) }}</p>
                    <p class="text-xs text-muted">Ouverture · {{ formatMinor(account.openingBalanceMinor, account.currencyCode) }}</p>
                    <AppBadge v-if="account.isGlobal" variant="info">Global</AppBadge>
                </div>
            </AppCard>
        </div>

        <AppCard title="Mouvements" description="Écritures horodatées des comptes accessibles à l’établissement actif." padding="none">
            <EmptyState
                v-if="props.transactions.length === 0"
                :icon="Wallet"
                title="Aucun mouvement"
                description="Les entrées, sorties et règlements de dépenses apparaîtront ici."
            />
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Numéro</th>
                            <th class="px-4 py-3 font-semibold">Date</th>
                            <th class="px-4 py-3 font-semibold">Compte</th>
                            <th class="px-4 py-3 font-semibold">Description</th>
                            <th class="px-4 py-3 font-semibold">Sens</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Montant</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        <tr v-for="transaction in props.transactions" :key="transaction.id">
                            <td class="px-5 py-3 font-semibold text-ink sm:px-6">{{ transaction.number }}</td>
                            <td class="px-4 py-3 text-muted">{{ formatDate(transaction.transactionDate) }}</td>
                            <td class="px-4 py-3 text-muted">{{ transaction.accountCode }} · {{ transaction.accountName }}</td>
                            <td class="px-4 py-3 text-ink">
                                {{ transaction.description }}
                                <span v-if="transaction.sourceType === 'expense'" class="text-xs text-muted">(dépense)</span>
                            </td>
                            <td class="px-4 py-3">
                                <AppBadge :variant="directionVariant(transaction.direction)" dot>
                                    {{ transaction.direction === 'in' ? 'Entrée' : 'Sortie' }}
                                </AppBadge>
                            </td>
                            <td class="px-5 py-3 text-right font-medium text-ink sm:px-6">
                                {{ transaction.direction === 'out' ? '−' : '' }}{{ formatMinor(transaction.amountMinor, transaction.currencyCode) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppCard>
    </div>
</template>
