<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
    Activity,
    CheckCircle2,
    CircleAlert,
    Database,
    ExternalLink,
    GitBranch,
    Puzzle,
    RefreshCw,
    ServerCog,
    ShieldCheck,
    TriangleAlert,
} from '@lucide/vue';
import type { HealthSnapshot } from '@/types';
import { formatDateTime } from '@/lib/utils';
import AppBadge from '@/components/AppBadge.vue';
import AppCard from '@/components/AppCard.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';

interface SecurityRow {
    label: string;
    ok: boolean;
    value: string;
    hint: string;
}

const props = defineProps<{
    health: HealthSnapshot;
    database: {
        driver: string;
        version: string;
        name: string;
        tables_count: number;
        tables: string[];
    };
    migrations: Array<{ name: string; batch: number }>;
    security: SecurityRow[];
    extensions: Array<{ name: string; loaded: boolean }>;
    apiHealthUrl: string;
}>();

const refreshing = ref(false);

const healthTone = computed(() => {
    if (props.health.status === 'error') {
        return 'danger';
    }

    if (props.health.status === 'warning') {
        return 'warning';
    }

    return 'success';
});

const healthLabel = computed(() => {
    if (props.health.status === 'error') {
        return 'Action requise';
    }

    if (props.health.status === 'warning') {
        return 'À surveiller';
    }

    return 'Opérationnel';
});

const checkIcon = {
    ok: CheckCircle2,
    warning: TriangleAlert,
    error: CircleAlert,
};

const checkClasses = {
    ok: 'text-emerald-600 dark:text-emerald-400',
    warning: 'text-amber-600 dark:text-amber-400',
    error: 'text-rose-600 dark:text-rose-400',
};

const versionLabels: Record<string, string> = {
    php: 'PHP',
    laravel: 'Laravel',
    environment: 'Environnement',
    timezone: 'Fuseau horaire',
    currency: 'Devise',
    database_driver: 'Driver SQL',
    cache_driver: 'Cache',
    queue_driver: 'File d’attente',
    session_driver: 'Session',
};

const loadedExtensions = computed(() => props.extensions.filter((extension) => extension.loaded).length);

function refresh(): void {
    refreshing.value = true;

    router.reload({
        only: ['health', 'database', 'migrations', 'security', 'extensions'],
        onFinish: () => {
            refreshing.value = false;
        },
    });
}
</script>

<template>
    <Head title="Diagnostic système" />

    <div class="space-y-6">
        <PageHeader
            eyebrow="Système"
            title="Diagnostic"
            description="Contrôles réels exécutés à la demande : base de données, cache, file, stockage, configuration et sécurité."
        >
            <template #actions>
                <AppBadge :variant="healthTone" dot>{{ healthLabel }}</AppBadge>
                <button
                    type="button"
                    class="inline-flex h-10 items-center gap-2 rounded-xl border border-line bg-raised px-3.5 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface disabled:opacity-60"
                    :disabled="refreshing"
                    @click="refresh"
                >
                    <RefreshCw class="size-4" :class="refreshing && 'animate-spin'" />
                    {{ refreshing ? 'Actualisation…' : 'Actualiser' }}
                </button>
            </template>
        </PageHeader>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
                label="Contrôles"
                :value="props.health.checks.length"
                hint="Exécutés à l’instant"
                :icon="Activity"
                :tone="healthTone === 'danger' ? 'danger' : 'brand'"
            />
            <StatCard
                label="Tables SQL"
                :value="props.database.tables_count"
                hint="Schéma courant"
                :icon="Database"
                tone="info"
            />
            <StatCard
                label="Migrations"
                :value="props.migrations.length"
                hint="Dernières exécutions"
                :icon="GitBranch"
                tone="accent"
            />
            <StatCard
                label="Extensions PHP"
                :value="`${loadedExtensions} / ${props.extensions.length}`"
                hint="Chargées par le runtime"
                :icon="Puzzle"
                tone="neutral"
            />
        </div>

        <AppCard title="État des services" description="Aucun statut n’est simulé : chaque ligne provoque un test réel." padding="none">
            <template #actions>
                <AppBadge :variant="healthTone" dot>{{ healthLabel }}</AppBadge>
            </template>

            <div class="grid gap-px bg-line/70 sm:grid-cols-2 xl:grid-cols-3">
                <div
                    v-for="check in props.health.checks"
                    :key="check.key"
                    class="flex items-start gap-3 bg-raised px-5 py-4 sm:px-6"
                >
                    <component
                        :is="checkIcon[check.status]"
                        class="mt-0.5 size-[18px] shrink-0"
                        :class="checkClasses[check.status]"
                    />
                    <div class="min-w-0">
                        <p class="text-[13px] font-semibold text-ink">{{ check.label }}</p>
                        <p class="mt-0.5 break-words text-[12px] text-muted">{{ check.value }}</p>
                        <p class="mt-1 text-[11px] leading-5 text-muted/80">{{ check.hint }}</p>
                    </div>
                </div>
            </div>

            <template #footer>
                <p class="text-[11px] text-muted">
                    Dernier contrôle : {{ formatDateTime(props.health.generated_at, props.health.versions.timezone) }}
                </p>
            </template>
        </AppCard>

        <div class="grid gap-6 xl:grid-cols-2">
            <AppCard title="Environnement d’exécution" description="Versions et drivers réellement chargés.">
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div
                        v-for="(value, key) in props.health.versions"
                        :key="key"
                        class="rounded-xl border border-line bg-muted-surface/40 px-3.5 py-2.5"
                    >
                        <dt class="text-[10px] font-semibold uppercase tracking-wide text-muted">
                            {{ versionLabels[key] ?? key }}
                        </dt>
                        <dd class="mt-0.5 break-words text-[13px] font-semibold text-ink">{{ value }}</dd>
                    </div>
                </dl>
            </AppCard>

            <AppCard title="Checklist de sécurité" description="Vérifications de configuration de l’instance." padding="none">
                <ul class="divide-y divide-line/80">
                    <li
                        v-for="item in props.security"
                        :key="item.label"
                        class="flex items-start gap-3 px-5 py-3.5 sm:px-6"
                    >
                        <span
                            class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg"
                            :class="
                                item.ok
                                    ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'
                                    : 'bg-rose-50 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300'
                            "
                            aria-hidden="true"
                        >
                            <CheckCircle2 v-if="item.ok" class="size-4" />
                            <CircleAlert v-else class="size-4" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-[13px] font-semibold text-ink">{{ item.label }}</p>
                                <AppBadge :variant="item.ok ? 'success' : 'danger'">{{ item.value }}</AppBadge>
                            </div>
                            <p class="mt-1 text-[11px] leading-5 text-muted">{{ item.hint }}</p>
                        </div>
                    </li>
                </ul>
            </AppCard>
        </div>

        <div class="grid gap-6 xl:grid-cols-[1.15fr_1fr]">
            <AppCard title="Base de données" description="Connexion SQL active et tables du schéma." padding="none">
                <template #actions>
                    <AppBadge variant="info" dot>{{ props.database.driver }}</AppBadge>
                </template>

                <div class="grid gap-px bg-line/70 sm:grid-cols-3">
                    <div class="bg-raised px-5 py-4">
                        <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">Serveur</p>
                        <p class="mt-1 text-[13px] font-semibold text-ink">{{ props.database.version }}</p>
                    </div>
                    <div class="bg-raised px-5 py-4">
                        <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">Base</p>
                        <p class="mt-1 truncate text-[13px] font-semibold text-ink">{{ props.database.name }}</p>
                    </div>
                    <div class="bg-raised px-5 py-4">
                        <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">Tables</p>
                        <p class="mt-1 text-[13px] font-semibold text-ink">{{ props.database.tables_count }}</p>
                    </div>
                </div>

                <div class="border-t border-line/80 px-5 py-4 sm:px-6">
                    <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-muted">
                        Tables ({{ Math.min(props.database.tables.length, 40) }} premières)
                    </p>
                    <div class="flex max-h-56 flex-wrap gap-1.5 overflow-y-auto pr-1">
                        <span
                            v-for="table in props.database.tables"
                            :key="table"
                            class="rounded-md border border-line bg-muted-surface/60 px-2 py-0.5 font-mono text-[10px] text-muted"
                        >
                            {{ table }}
                        </span>
                    </div>
                </div>

                <template #footer>
                    <a
                        :href="props.apiHealthUrl"
                        target="_blank"
                        rel="noreferrer"
                        class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-brand-700 hover:text-brand-800 dark:text-brand-400"
                    >
                        <ServerCog class="size-3.5" />
                        Ouvrir l’API de santé JSON
                        <ExternalLink class="size-3" />
                    </a>
                </template>
            </AppCard>

            <AppCard title="Dernières migrations" description="Traçabilité du schéma appliqué." padding="none">
                <div v-if="props.migrations.length > 0" class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                                <th class="px-5 py-3 font-semibold sm:px-6">Migration</th>
                                <th class="px-5 py-3 text-right font-semibold sm:px-6">Lot</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line/80">
                            <tr v-for="migration in props.migrations" :key="migration.name">
                                <td class="px-5 py-2.5 font-mono text-[11px] text-ink sm:px-6">
                                    {{ migration.name }}
                                </td>
                                <td class="px-5 py-2.5 text-right text-[12px] text-muted sm:px-6">
                                    {{ migration.batch }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-else class="px-5 py-8 text-center text-sm text-muted sm:px-6">
                    Aucune migration enregistrée.
                </p>
            </AppCard>
        </div>

        <AppCard title="Extensions PHP" description="Modules requis par le socle et les imports." padding="none">
            <div class="flex flex-wrap gap-2 px-5 py-5 sm:px-6">
                <span
                    v-for="extension in props.extensions"
                    :key="extension.name"
                    class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-[11px] font-semibold"
                    :class="
                        extension.loaded
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300'
                            : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300'
                    "
                >
                    <CheckCircle2 v-if="extension.loaded" class="size-3.5" />
                    <CircleAlert v-else class="size-3.5" />
                    {{ extension.name }}
                </span>
            </div>

            <template #footer>
                <p class="flex items-center gap-1.5 text-[11px] text-muted">
                    <ShieldCheck class="size-3.5" />
                    Le diagnostic ne modifie aucune donnée métier ; les tests de stockage créent puis suppriment un fichier temporaire.
                </p>
            </template>
        </AppCard>
    </div>
</template>
