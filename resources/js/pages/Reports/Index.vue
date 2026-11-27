<script setup lang="ts">
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { FileBarChart2, FileText, Link2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';
import { formatCurrency, formatDateTime, formatNumber } from '@/lib/utils';

interface Option {
    value: string;
    label: string;
}

interface ReportLine {
    label: string;
    quantity?: string;
    total_minor: number | string | null;
}

interface ReportResult {
    id: number;
    number: string;
    report_type: string;
    from: string;
    to: string;
    currency_code: string;
    lines: ReportLine[];
    totals: Record<string, number | string>;
    sources: string[];
    issued_at: string | null;
}

interface ReportDocument {
    id: number;
    number: string;
    report_type: string;
    from: string;
    to: string;
    issued_at: string | null;
}

const props = defineProps<{
    types: Option[];
    documents: ReportDocument[];
    result: ReportResult | null;
    filters: { type: string; from: string; to: string };
    can: { generate: boolean };
}>();

const form = useForm({
    type: props.filters.type,
    from: props.filters.from,
    to: props.filters.to,
});

const typeLabels = computed<Record<string, string>>(() =>
    Object.fromEntries(props.types.map((option) => [option.value, option.label])),
);

const currency = computed(() => props.result?.currency_code ?? 'XOF');

const totalLabels: Record<string, string> = {
    sales: 'Ventes',
    refunds: 'Remboursements',
    total_minor: 'Total',
    gross_minor: 'Brut',
    net_minor: 'Net',
    confirmed_minor: 'Encaissé confirmé',
    pending_minor: 'En attente prestataire',
    declared_minor: 'Déclaré',
    refunded_minor: 'Remboursé',
    revenue_minor: 'Chiffre d’affaires',
    cost_minor: 'Coût',
    margin_minor: 'Marge',
    in_minor: 'Entrées',
    out_minor: 'Sorties',
    difference_minor: 'Écarts',
    purchases_minor: 'Achats',
    expenses_minor: 'Dépenses engagées',
    paid_minor: 'Dépenses réglées',
    balance_minor: 'Solde reconstruit',
    transactions: 'Mouvements',
    expenses: 'Dépenses',
};

const quantityLabels: Record<string, string> = {
    in_quantity: 'Entrées',
    out_quantity: 'Sorties',
    net_quantity: 'Net',
};

function isMinorLabel(label: string): boolean {
    return label.endsWith('_minor');
}

function displayAmount(value: number | string | null | undefined): string {
    if (value === null || value === undefined) {
        return 'Non calculable / pièce manquante';
    }

    const numeric = typeof value === 'string' ? Number(value) : value;

    if (!Number.isFinite(numeric)) {
        return 'Non calculable / pièce manquante';
    }

    return formatCurrency(numeric, currency.value);
}

function displayQuantity(value: number | string | undefined): string {
    if (value === undefined) {
        return '—';
    }

    const numeric = typeof value === 'string' ? Number(value) : value;

    return Number.isFinite(numeric) ? formatNumber(numeric) : '—';
}

function typeLabel(type: string): string {
    return typeLabels.value[type] ?? type;
}

function submit(): void {
    form.post('/reports/generate', { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Rapports" />

        <PageHeader
            eyebrow="Pilotage"
            title="Rapports traçables"
            description="Chaque chiffre est reconstruit depuis une pièce horodatée puis matérialisé dans un document PDF immuable."
        >
            <template #actions>
                <AppBadge variant="brand" dot>Pièces immuables</AppBadge>
            </template>
        </PageHeader>

        <div
            class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-300"
            role="note"
        >
            Aucun chiffre n’est recalculé depuis un état mutable (stocks, soldes de caisse ou coûts de recette).
            Les lignes sans instantané de recette sont signalées « Marge non calculable / pièce manquante ».
        </div>

        <AppCard title="Générer un rapport" description="La période et le type déterminent les pièces consultées.">
            <form class="space-y-5" @submit.prevent="submit">
                <div class="grid gap-4 sm:grid-cols-3">
                    <AppSelect v-model="form.type" label="Type de rapport" :options="props.types" required :error="form.errors.type" />
                    <AppInput v-model="form.from" label="Du" type="date" required :error="form.errors.from" />
                    <AppInput v-model="form.to" label="Au" type="date" required :error="form.errors.to" />
                </div>

                <AppButton type="submit" :loading="form.processing" :disabled="!props.can.generate">
                    <template #icon><FileBarChart2 class="size-4" /></template>
                    Générer et matérialiser
                </AppButton>
            </form>
        </AppCard>

        <template v-if="props.result">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard label="Document" :value="props.result.number" tone="brand" :icon="FileText" />
                <StatCard label="Type" :value="typeLabel(props.result.report_type)" />
                <StatCard label="Période" :value="`${props.result.from} → ${props.result.to}`" tone="info" />
                <StatCard label="Total" :value="displayAmount(props.result.totals.total_minor)" tone="accent" />
            </div>

            <AppCard
                :title="`Résultat — ${typeLabel(props.result.report_type)}`"
                :description="`Document ${props.result.number} émis le ${formatDateTime(props.result.issued_at)}.`"
            >
                <template #actions>
                    <AppButton :href="`/documents/${props.result.id}/pdf`" size="sm" variant="secondary">
                        <template #icon><FileText class="size-4" /></template>
                        Télécharger le PDF
                    </AppButton>
                </template>

                <div class="space-y-6">
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <div
                            v-for="(value, label) in props.result.totals"
                            :key="label"
                            class="rounded-xl border border-line bg-muted-surface/40 px-4 py-3"
                        >
                            <p class="text-[11px] uppercase tracking-[0.1em] text-muted">
                                {{ totalLabels[label] ?? label }}
                            </p>
                            <p class="mt-1 font-semibold text-ink">
                                {{ isMinorLabel(label) ? displayAmount(value) : displayQuantity(value as number | string) }}
                            </p>
                        </div>
                    </div>

                    <div>
                        <h3 class="mb-2 text-sm font-semibold text-ink">Lignes reconstruites</h3>
                        <EmptyState
                            v-if="props.result.lines.length === 0"
                            :icon="FileBarChart2"
                            title="Aucune pièce sur la période"
                            description="Le rapport est vide mais reste matérialisé et traçable."
                        />
                        <div v-else class="overflow-x-auto rounded-xl border border-line">
                            <table class="w-full min-w-[600px] text-left text-sm">
                                <thead>
                                    <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                                        <th class="px-4 py-3 font-semibold">Libellé</th>
                                        <th class="px-4 py-3 font-semibold">Quantité</th>
                                        <th class="px-4 py-3 text-right font-semibold">Montant</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line/70">
                                    <tr v-for="(line, index) in props.result.lines" :key="`${line.label}-${index}`">
                                        <td class="px-4 py-3 text-ink">{{ line.label }}</td>
                                        <td class="px-4 py-3 text-muted">{{ line.quantity ?? '—' }}</td>
                                        <td class="px-4 py-3 text-right font-medium text-ink">{{ displayAmount(line.total_minor) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div>
                        <h3 class="mb-2 flex items-center gap-2 text-sm font-semibold text-ink">
                            <Link2 class="size-4 text-brand-700 dark:text-brand-400" />
                            Sources horodatées
                        </h3>
                        <div v-if="props.result.sources.length === 0" class="text-sm text-muted">Aucune source sur la période.</div>
                        <div v-else class="flex flex-wrap gap-2">
                            <AppBadge v-for="(source, index) in props.result.sources" :key="`${source}-${index}`" variant="neutral">
                                {{ source }}
                            </AppBadge>
                        </div>
                    </div>
                </div>
            </AppCard>
        </template>

        <EmptyState
            v-else
            :icon="FileBarChart2"
            title="Aucun rapport affiché"
            description="Choisissez un type et une période, puis générez un rapport pour afficher les pièces et les totaux."
        />

        <AppCard title="Rapports matérialisés" description="Documents RPT de l’établissement actif." padding="none">
            <EmptyState v-if="props.documents.length === 0" :icon="FileText" title="Aucun rapport émis" description="Les rapports générés apparaîtront ici." />
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Numéro</th>
                            <th class="px-4 py-3 font-semibold">Type</th>
                            <th class="px-4 py-3 font-semibold">Période</th>
                            <th class="px-4 py-3 font-semibold">Émission</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        <tr v-for="document in props.documents" :key="document.id">
                            <td class="px-5 py-3 font-semibold text-ink sm:px-6">{{ document.number }}</td>
                            <td class="px-4 py-3 text-muted">{{ typeLabel(document.report_type) }}</td>
                            <td class="px-4 py-3 text-muted">{{ document.from }} → {{ document.to }}</td>
                            <td class="px-4 py-3 text-muted">{{ formatDateTime(document.issued_at) }}</td>
                            <td class="px-5 py-3 text-right sm:px-6">
                                <AppButton :href="`/documents/${document.id}/pdf`" size="sm" variant="secondary">
                                    <template #icon><FileText class="size-4" /></template>
                                    PDF
                                </AppButton>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppCard>
    </div>
</template>
