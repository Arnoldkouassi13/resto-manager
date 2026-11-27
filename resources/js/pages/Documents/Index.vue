<script setup lang="ts">
import { computed } from 'vue';
import { Head, useForm, usePoll } from '@inertiajs/vue3';
import {
    ExternalLink,
    FileText,
    Pause,
    Play,
    Printer,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatDateTime } from '@/lib/utils';

type Option = { value: string | number; label: string };
type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface DocumentRow {
    id: number;
    type: string;
    number: string;
    status: string;
    source_type: string | null;
    source_id: number | null;
    issued_at: string | null;
    created_at: string;
}

interface PrintJob {
    id: number;
    document_id: number;
    status: string;
    attempts: number;
    error_message: string | null;
    printed_at: string | null;
    created_at: string;
    printer_name: string;
    paper_size: string;
}

interface Printer {
    id: number;
    name: string;
    paper_size: string;
}

const props = defineProps<{
    documents: DocumentRow[];
    jobs: PrintJob[];
    printers: Printer[];
    can: { print: boolean; managePrinters: boolean };
}>();

const { polling, start, stop } = usePoll(
    5000,
    () => ({ only: ['documents', 'jobs'] }),
    { mode: 'rest', background: 'pause' },
);

function createPrintForm() {
    return useForm({
        printer_id: '' as string | number,
    });
}

type PrintForm = ReturnType<typeof createPrintForm>;

const printForms = new Map<number, PrintForm>();

function printFormFor(document: DocumentRow): PrintForm {
    let form = printForms.get(document.id);

    if (form === undefined) {
        form = createPrintForm();
        printForms.set(document.id, form);
    }

    return form;
}

const documentTypes: Record<string, string> = {
    receipt: 'Reçu',
    invoice: 'Facture',
    report: 'Rapport',
};

const documentStatusLabels: Record<string, string> = {
    issued: 'Émis',
    draft: 'Brouillon',
    cancelled: 'Annulé',
};

const jobStatusLabels: Record<string, string> = {
    queued: 'En file',
    printing: 'En impression',
    printed: 'Imprimé',
    failed: 'Échec',
};

const jobStatusVariants: Record<string, BadgeVariant> = {
    queued: 'warning',
    printing: 'info',
    printed: 'success',
    failed: 'danger',
};

const printerOptions = computed<Option[]>(() => [
    { value: '', label: 'Imprimante par défaut' },
    ...props.printers.map((printer) => ({
        value: printer.id,
        label: `${printer.name} · ${printer.paper_size}`,
    })),
]);

const documentNumbers = computed(() => new Map(props.documents.map((document) => [document.id, document.number])));

function documentTypeLabel(type: string): string {
    return documentTypes[type] ?? type;
}

function documentStatusLabel(status: string): string {
    return documentStatusLabels[status] ?? status;
}

function documentStatusVariant(status: string): BadgeVariant {
    if (status === 'issued') {
        return 'success';
    }

    if (status === 'cancelled') {
        return 'danger';
    }

    return 'neutral';
}

function jobStatusLabel(status: string): string {
    return jobStatusLabels[status] ?? status;
}

function submitPrint(document: DocumentRow): void {
    printFormFor(document)
        .transform((data) => ({
            printer_id: data.printer_id === '' || data.printer_id === null ? null : Number(data.printer_id),
        }))
        .post(`/documents/${document.id}/print`, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Documents" />

        <PageHeader
            eyebrow="Exploitation"
            title="Documents"
            description="Documents émis, téléchargement des PDF et suivi de la file d’impression."
        >
            <template #actions>
                <AppBadge v-if="props.can.managePrinters" variant="info" dot>Gestion des imprimantes autorisée</AppBadge>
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
            Sans pilote d’impression réel, les tâches restent <strong>queued</strong> et ne sont pas envoyées à une imprimante.
            Le PDF reste le mode de sortie de secours : utilisez le lien « PDF » pour récupérer le document.
        </div>

        <AppCard title="Documents émis" description="Reçus et rapports générés par l’établissement actif." padding="none">
            <div v-if="props.documents.length > 0" class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Numéro</th>
                            <th class="px-4 py-3 font-semibold">Type</th>
                            <th class="px-4 py-3 font-semibold">Statut</th>
                            <th class="px-4 py-3 font-semibold">Source</th>
                            <th class="px-4 py-3 font-semibold">Émission</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/80">
                        <tr
                            v-for="document in props.documents"
                            :key="document.id"
                            class="align-top transition hover:bg-muted-surface/35"
                        >
                            <td class="px-5 py-4 sm:px-6">
                                <p class="font-semibold text-ink">{{ document.number }}</p>
                                <p class="mt-0.5 text-[11px] text-muted">{{ formatDateTime(document.created_at) }}</p>
                            </td>
                            <td class="px-4 py-4 text-[13px] text-ink">{{ documentTypeLabel(document.type) }}</td>
                            <td class="px-4 py-4">
                                <AppBadge :variant="documentStatusVariant(document.status)" dot>
                                    {{ documentStatusLabel(document.status) }}
                                </AppBadge>
                            </td>
                            <td class="px-4 py-4 text-[12px] text-muted">
                                <template v-if="document.source_type">
                                    {{ document.source_type }}
                                    <span v-if="document.source_id"> #{{ document.source_id }}</span>
                                </template>
                                <span v-else>—</span>
                            </td>
                            <td class="px-4 py-4 text-[12px] text-muted">{{ formatDateTime(document.issued_at) }}</td>
                            <td class="px-5 py-4 sm:px-6">
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    <a
                                        :href="`/documents/${document.id}/pdf`"
                                        target="_blank"
                                        rel="noopener"
                                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-line bg-raised px-3 text-xs font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                                    >
                                        <ExternalLink class="size-3.5" />
                                        PDF
                                    </a>

                                    <form
                                        v-if="props.can.print"
                                        class="flex flex-wrap items-end justify-end gap-2"
                                        @submit.prevent="submitPrint(document)"
                                    >
                                        <AppSelect
                                            v-model="printFormFor(document).printer_id"
                                            label="Imprimante"
                                            :options="printerOptions"
                                            :error="printFormFor(document).errors.printer_id"
                                        />
                                        <AppButton
                                            type="submit"
                                            size="sm"
                                            variant="secondary"
                                            :loading="printFormFor(document).processing"
                                        >
                                            <template #icon><Printer class="size-3.5" /></template>
                                            Imprimer
                                        </AppButton>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-else
                :icon="FileText"
                title="Aucun document"
                description="Les reçus générés lors de la validation des ventes apparaîtront ici."
            />
        </AppCard>

        <AppCard title="File d’impression" description="Tâches d’impression récentes, avec leur état réel." padding="none">
            <div v-if="props.jobs.length > 0" class="overflow-x-auto">
                <table class="w-full min-w-[780px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Document</th>
                            <th class="px-4 py-3 font-semibold">Imprimante</th>
                            <th class="px-4 py-3 font-semibold">Statut</th>
                            <th class="px-4 py-3 font-semibold">Tentatives</th>
                            <th class="px-4 py-3 font-semibold">Détail</th>
                            <th class="px-5 py-3 font-semibold sm:px-6">Créée le</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/80">
                        <tr v-for="job in props.jobs" :key="job.id" class="align-top transition hover:bg-muted-surface/35">
                            <td class="px-5 py-3.5 font-semibold text-ink sm:px-6">
                                {{ documentNumbers.get(job.document_id) ?? `#${job.document_id}` }}
                            </td>
                            <td class="px-4 py-3.5 text-[12px] text-ink">
                                {{ job.printer_name }}
                                <span class="text-muted"> · {{ job.paper_size }}</span>
                            </td>
                            <td class="px-4 py-3.5">
                                <AppBadge :variant="jobStatusVariants[job.status] ?? 'neutral'" dot>
                                    {{ jobStatusLabel(job.status) }}
                                </AppBadge>
                            </td>
                            <td class="px-4 py-3.5 text-[12px] text-muted">{{ job.attempts }}</td>
                            <td class="px-4 py-3.5 text-[12px] text-muted">
                                <span v-if="job.error_message" class="text-rose-600 dark:text-rose-400">{{ job.error_message }}</span>
                                <span v-else-if="job.printed_at">Imprimée le {{ formatDateTime(job.printed_at) }}</span>
                                <span v-else>Aucune impression réelle (pilote absent).</span>
                            </td>
                            <td class="px-5 py-3.5 text-[12px] text-muted sm:px-6">{{ formatDateTime(job.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-else
                :icon="Printer"
                title="Aucune tâche d’impression"
                description="Les demandes d’impression envoyées depuis cette page apparaîtront ici."
            />
            <template #footer>
                <p class="text-xs leading-5 text-muted">
                    Une tâche sans pilote reste en attente ; le PDF associé reste disponible en téléchargement immédiat.
                </p>
            </template>
        </AppCard>
    </div>
</template>
