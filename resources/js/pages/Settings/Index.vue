<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Check, ChefHat, Plus, Printer, Settings2 } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

type Option = { value: string; label: string };

interface SettingRow {
    key: string;
    label: string;
    description: string;
    group: string;
    type: string;
    scopes: string[];
    value: string | number | boolean;
    source: string;
    options?: Option[];
}

interface StationRow {
    id: number;
    code: string;
    name: string;
    kind: string;
    is_active: boolean;
}

interface PrinterRow {
    id: number;
    station_id: number | null;
    station_name: string | null;
    name: string;
    driver: string;
    connection: string | null;
    paper_size: string;
    is_active: boolean;
}

const props = defineProps<{
    settings: SettingRow[];
    catalog: {
        scopes: Option[];
        currencies: Option[];
        timezones: Option[];
    };
    stations: StationRow[];
    printers: PrinterRow[];
    scopeDefault: string;
    can: {
        manage_settings: boolean;
        manage_printers: boolean;
    };
    context: {
        tenant_name: string;
        establishment_name: string;
    };
}>();

const sourceLabels: Record<string, string> = {
    global: 'Global',
    tenant: 'Entreprise',
    establishment: 'Établissement',
};

const groupLabels: Record<string, { title: string; description: string }> = {
    general: {
        title: 'Général',
        description: 'Devise, fuseau horaire et langue appliqués au contexte courant.',
    },
    printing: {
        title: 'Impression',
        description: 'Options d’impression automatique et format des bons.',
    },
};

const draft = reactive<Record<string, { value: string | number; scope: string }>>(
    Object.fromEntries(
        props.settings.map((setting) => [
            setting.key,
            {
                value: typeof setting.value === 'boolean' ? (setting.value ? 'true' : 'false') : setting.value,
                scope: setting.source === 'tenant' || setting.source === 'establishment'
                    ? setting.source
                    : props.scopeDefault,
            },
        ]),
    ),
);

const groups = computed(() =>
    Object.entries(groupLabels)
        .map(([key, labels]) => ({
            key,
            ...labels,
            settings: props.settings.filter((setting) => setting.group === key),
        }))
        .filter((group) => group.settings.length > 0),
);

const stationOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucun poste' },
    ...props.stations.map((station) => ({ value: String(station.id), label: station.name })),
]);

function optionsFor(setting: SettingRow): Option[] {
    if (setting.key === 'currency') {
        return props.catalog.currencies;
    }

    if (setting.key === 'timezone') {
        return props.catalog.timezones;
    }

    return setting.options ?? [];
}

function scopesFor(setting: SettingRow): Option[] {
    return props.catalog.scopes.filter((option) => setting.scopes.includes(option.value));
}

const settingForm = useForm({ scope: '', key: '', value: '' as string | number | boolean });
const stationForm = useForm({ name: '', code: '', kind: 'kitchen', is_active: true });
const printerForm = useForm({
    name: '',
    station_id: '' as string,
    driver: 'escpos',
    connection: '' as string,
    paper_size: '80mm',
    is_active: true,
});

const editingStationId = ref<number | null>(null);
const editingPrinterId = ref<number | null>(null);

function saveSetting(key: string): void {
    const setting = props.settings.find((item) => item.key === key);
    const entry = draft[key];

    settingForm.scope = entry.scope;
    settingForm.key = key;
    settingForm.value = setting?.type === 'boolean'
        ? String(entry.value) === 'true'
        : entry.value;
    settingForm.put('/settings', { preserveScroll: true });
}

function editStation(station: StationRow): void {
    editingStationId.value = station.id;
    stationForm.name = station.name;
    stationForm.code = station.code;
    stationForm.kind = station.kind;
    stationForm.is_active = station.is_active;
}

function resetStation(): void {
    editingStationId.value = null;
    stationForm.reset();
}

function submitStation(): void {
    if (editingStationId.value !== null) {
        stationForm.put(`/settings/stations/${editingStationId.value}`, {
            preserveScroll: true,
            onSuccess: () => resetStation(),
        });
        return;
    }

    stationForm.post('/settings/stations', {
        preserveScroll: true,
        onSuccess: () => resetStation(),
    });
}

function editPrinter(printer: PrinterRow): void {
    editingPrinterId.value = printer.id;
    printerForm.name = printer.name;
    printerForm.station_id = printer.station_id === null ? '' : String(printer.station_id);
    printerForm.driver = printer.driver;
    printerForm.connection = printer.connection ?? '';
    printerForm.paper_size = printer.paper_size;
    printerForm.is_active = printer.is_active;
}

function resetPrinter(): void {
    editingPrinterId.value = null;
    printerForm.reset();
}

function submitPrinter(): void {
    if (editingPrinterId.value !== null) {
        printerForm.put(`/settings/printers/${editingPrinterId.value}`, {
            preserveScroll: true,
            onSuccess: () => resetPrinter(),
        });
        return;
    }

    printerForm.post('/settings/printers', {
        preserveScroll: true,
        onSuccess: () => resetPrinter(),
    });
}

const firstError = computed(() => {
    const errors = [
        ...Object.values(settingForm.errors),
        ...Object.values(stationForm.errors),
        ...Object.values(printerForm.errors),
    ].filter((error): error is string => typeof error === 'string' && error.length > 0);

    return errors[0] ?? null;
});
</script>

<template>
    <Head title="Paramètres" />

    <div class="space-y-6">
        <PageHeader
            eyebrow="Organisation"
            title="Paramètres"
            :description="`${props.context.tenant_name} · ${props.context.establishment_name}. Chaque modification est persistée et auditée.`"
        >
            <template #actions>
                <AppBadge variant="brand" dot>Chaîne établissement → entreprise → global</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard
            v-for="group in groups"
            :key="group.key"
            :title="group.title"
            :description="group.description"
            padding="none"
        >
            <div class="divide-y divide-line/80">
                <div
                    v-for="setting in group.settings"
                    :key="setting.key"
                    class="grid gap-4 px-5 py-5 sm:px-6 lg:grid-cols-[1.4fr_1fr_0.9fr_auto]"
                >
                    <div>
                        <p class="text-[13px] font-semibold text-ink">{{ setting.label }}</p>
                        <p class="mt-1 text-xs leading-5 text-muted">{{ setting.description }}</p>
                        <p class="mt-2 text-[11px] text-muted/80">
                            Valeur effective : {{ sourceLabels[setting.source] ?? setting.source }}
                        </p>
                    </div>

                    <AppSelect
                        v-if="setting.type === 'boolean' || optionsFor(setting).length > 0"
                        v-model="draft[setting.key].value"
                        :label="setting.type === 'boolean' ? 'Valeur' : setting.label"
                        :options="
                            setting.type === 'boolean'
                                ? [
                                      { value: 'true', label: 'Activé' },
                                      { value: 'false', label: 'Désactivé' },
                                  ]
                                : optionsFor(setting)
                        "
                    />
                    <AppInput
                        v-else
                        v-model="draft[setting.key].value"
                        label="Valeur"
                        :placeholder="setting.label"
                    />

                    <AppSelect
                        v-model="draft[setting.key].scope"
                        label="Niveau"
                        :options="scopesFor(setting)"
                    />

                    <div class="flex items-end">
                        <AppButton
                            size="sm"
                            variant="secondary"
                            :loading="settingForm.processing && settingForm.key === setting.key"
                            :disabled="!props.can.manage_settings"
                            @click="saveSetting(setting.key)"
                        >
                            <template #icon><Check class="size-4" /></template>
                            Enregistrer
                        </AppButton>
                    </div>
                </div>
            </div>
        </AppCard>

        <div class="grid gap-6 xl:grid-cols-2">
            <AppCard title="Postes de préparation" description="Routing des tickets vers la cuisine, le bar ou un autre poste." padding="none">
                <div class="space-y-4 border-b border-line/80 p-5 sm:p-6">
                    <AppInput v-model="stationForm.name" label="Nom du poste" :error="stationForm.errors.name" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="stationForm.code" label="Code" :error="stationForm.errors.code" hint="Lettres, chiffres, tirets et underscores." />
                        <AppSelect
                            v-model="stationForm.kind"
                            label="Type"
                            :options="[
                                { value: 'kitchen', label: 'Cuisine' },
                                { value: 'bar', label: 'Bar' },
                                { value: 'other', label: 'Autre' },
                            ]"
                            :error="stationForm.errors.kind"
                        />
                    </div>
                    <label class="flex items-center gap-2 text-[13px] font-medium text-ink">
                        <input v-model="stationForm.is_active" type="checkbox" class="size-4 rounded border-line" />
                        Poste actif
                    </label>
                    <div class="flex gap-2">
                        <AppButton size="sm" :loading="stationForm.processing" :disabled="!props.can.manage_settings" @click="submitStation">
                            <template #icon>
                                <Check v-if="editingStationId !== null" class="size-4" />
                                <Plus v-else class="size-4" />
                            </template>
                            {{ editingStationId !== null ? 'Mettre à jour' : 'Ajouter le poste' }}
                        </AppButton>
                        <AppButton v-if="editingStationId !== null" size="sm" variant="ghost" @click="resetStation">
                            Annuler
                        </AppButton>
                    </div>
                </div>

                <div v-if="props.stations.length > 0" class="divide-y divide-line/80">
                    <div v-for="station in props.stations" :key="station.id" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                        <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-muted-surface text-muted">
                            <ChefHat class="size-4" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ station.name }}</p>
                            <p class="text-[11px] text-muted">{{ station.code }} · {{ station.kind }}</p>
                        </div>
                        <AppBadge :variant="station.is_active ? 'success' : 'neutral'" dot>
                            {{ station.is_active ? 'Actif' : 'Inactif' }}
                        </AppBadge>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage_settings" @click="editStation(station)">
                            Modifier
                        </AppButton>
                    </div>
                </div>
                <EmptyState v-else :icon="ChefHat" title="Aucun poste" description="Créez un poste pour acheminer les tickets de préparation." />
            </AppCard>

            <AppCard title="Imprimantes" description="Imprimantes configurées pour l’établissement actif." padding="none">
                <div class="space-y-4 border-b border-line/80 p-5 sm:p-6">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppInput v-model="printerForm.name" label="Nom" :error="printerForm.errors.name" />
                        <AppSelect
                            v-model="printerForm.station_id"
                            label="Poste associé"
                            :options="stationOptions"
                            :error="printerForm.errors.station_id"
                        />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <AppSelect
                            v-model="printerForm.driver"
                            label="Pilote"
                            :options="[
                                { value: 'escpos', label: 'ESC/POS' },
                                { value: 'network', label: 'Réseau' },
                                { value: 'pdf', label: 'PDF' },
                            ]"
                            :error="printerForm.errors.driver"
                        />
                        <AppSelect
                            v-model="printerForm.paper_size"
                            label="Papier"
                            :options="[
                                { value: '58mm', label: '58 mm' },
                                { value: '80mm', label: '80 mm' },
                            ]"
                            :error="printerForm.errors.paper_size"
                        />
                    </div>
                    <AppInput
                        v-model="printerForm.connection"
                        label="Connexion"
                        :error="printerForm.errors.connection"
                        hint="Identifiant ou canal configuré côté poste de travail."
                    />
                    <label class="flex items-center gap-2 text-[13px] font-medium text-ink">
                        <input v-model="printerForm.is_active" type="checkbox" class="size-4 rounded border-line" />
                        Imprimante active
                    </label>
                    <div class="flex gap-2">
                        <AppButton size="sm" :loading="printerForm.processing" :disabled="!props.can.manage_printers" @click="submitPrinter">
                            <template #icon>
                                <Check v-if="editingPrinterId !== null" class="size-4" />
                                <Plus v-else class="size-4" />
                            </template>
                            {{ editingPrinterId !== null ? 'Mettre à jour' : 'Ajouter l’imprimante' }}
                        </AppButton>
                        <AppButton v-if="editingPrinterId !== null" size="sm" variant="ghost" @click="resetPrinter">
                            Annuler
                        </AppButton>
                    </div>
                </div>

                <div v-if="props.printers.length > 0" class="divide-y divide-line/80">
                    <div v-for="printer in props.printers" :key="printer.id" class="flex items-center gap-3 px-5 py-3 sm:px-6">
                        <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-muted-surface text-muted">
                            <Printer class="size-4" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[13px] font-semibold text-ink">{{ printer.name }}</p>
                            <p class="text-[11px] text-muted">
                                {{ printer.driver }} · {{ printer.paper_size }}<span v-if="printer.station_name"> · {{ printer.station_name }}</span>
                            </p>
                        </div>
                        <AppBadge :variant="printer.is_active ? 'success' : 'neutral'" dot>
                            {{ printer.is_active ? 'Active' : 'Inactive' }}
                        </AppBadge>
                        <AppButton size="sm" variant="ghost" :disabled="!props.can.manage_printers" @click="editPrinter(printer)">
                            Modifier
                        </AppButton>
                    </div>
                </div>
                <EmptyState v-else :icon="Printer" title="Aucune imprimante" description="Les travaux d’impression seront envoyés aux imprimantes actives." />
            </AppCard>
        </div>

        <AppCard title="Portée de la configuration" :description="`${props.context.tenant_name} · ${props.context.establishment_name}`" tone="brand">
            <div class="flex flex-wrap gap-3 text-[12px] text-muted">
                <span class="inline-flex items-center gap-1.5"><Settings2 class="size-4" /> Résolution côté serveur</span>
                <span class="inline-flex items-center gap-1.5"><Check class="size-4" /> Audit immuable des modifications</span>
                <span class="inline-flex items-center gap-1.5"><Printer class="size-4" /> Files d’impression prêtes à l’emploi</span>
            </div>
        </AppCard>
    </div>
</template>
