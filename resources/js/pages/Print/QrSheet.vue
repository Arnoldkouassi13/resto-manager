<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ArrowLeft, Printer, QrCode } from '@lucide/vue';

interface PrintableTable {
    id: number;
    code: string;
    name: string;
    zone_name: string | null;
    url: string;
    qr: string;
}

const props = defineProps<{
    establishment: {
        name: string;
        tenant_name: string;
    };
    tables: PrintableTable[];
    publicUrl: string;
    backUrl: string;
}>();

function printSheet(): void {
    window.print();
}
</script>

<template>
    <Head title="QR de table" />

    <div class="mx-auto w-full max-w-[210mm] px-5 py-6 print:max-w-none print:p-0">
        <div class="mb-6 flex flex-wrap items-center gap-3 print:hidden">
            <a
                :href="props.backUrl"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
            >
                <ArrowLeft class="size-3.5" aria-hidden="true" />
                Paramètres
            </a>
            <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                @click="printSheet"
            >
                <Printer class="size-3.5" aria-hidden="true" />
                Imprimer la planche
            </button>
            <p class="text-[11px] leading-5 text-slate-500">
                Choisissez « Enregistrer au format PDF » pour archiver la planche.
            </p>
        </div>

        <header class="border-b border-slate-300 pb-4">
            <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">
                {{ props.establishment.tenant_name }}
            </p>
            <h1 class="mt-1 font-display text-2xl font-bold text-slate-900">
                QR de commande à table
            </h1>
            <p class="mt-1 text-sm text-slate-600">
                {{ props.establishment.name }} · Scannez le QR de votre table pour consulter le menu et commander.
            </p>
        </header>

        <div
            v-if="props.tables.length > 0"
            class="mt-6 grid grid-cols-2 gap-4 print:grid-cols-3 print:gap-3"
        >
            <article
                v-for="table in props.tables"
                :key="table.id"
                class="break-inside-avoid rounded-2xl border border-slate-300 bg-white p-4 text-center [print-color-adjust:exact]"
            >
                <p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-500">
                    {{ props.establishment.name }}
                </p>
                <img
                    :src="table.qr"
                    :alt="`QR de commande de la table ${table.code}`"
                    class="mx-auto mt-2 w-full max-w-[46mm]"
                />
                <p class="mt-2 font-display text-2xl font-bold leading-tight text-slate-900">
                    Table {{ table.code }}
                </p>
                <p class="text-[11px] leading-4 text-slate-600">
                    {{ table.name }}<span v-if="table.zone_name"> · {{ table.zone_name }}</span>
                </p>
                <p class="mt-2 border-t border-dashed border-slate-300 pt-2 text-[11px] leading-4 text-slate-700">
                    Scannez pour voir le menu et commander.
                </p>
            </article>
        </div>

        <p v-else class="mt-10 rounded-xl border border-dashed border-slate-300 px-4 py-10 text-center text-sm text-slate-600">
            <QrCode class="mx-auto mb-2 size-6 text-slate-400" aria-hidden="true" />
            Aucune table active : créez une table dans le plan de salle pour générer sa planche QR.
        </p>

        <footer class="mt-6 flex flex-wrap items-center justify-between gap-2 border-t border-slate-300 pt-3 text-[10px] text-slate-500">
            <span>{{ props.tables.length }} table(s) · {{ props.publicUrl }}</span>
            <span>Généré par Resto Manager</span>
        </footer>
    </div>
</template>
