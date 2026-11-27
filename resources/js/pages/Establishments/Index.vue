<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Building2,
    Check,
    CircleSlash,
    Clock,
    Mail,
    MapPin,
    Phone,
    Search,
    ShieldCheck,
    Users,
} from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';
import { formatDate } from '@/lib/utils';

interface EstablishmentRow {
    id: number;
    name: string;
    slug: string;
    code: string;
    type: string;
    type_label: string;
    address: string | null;
    city: string | null;
    phone: string | null;
    email: string | null;
    timezone: string;
    currency: string;
    is_active: boolean;
    opened_at: string | null;
    members_count: number;
    roles_count: number;
    is_current: boolean;
}

const props = defineProps<{
    establishments: EstablishmentRow[];
    summary: {
        total: number;
        active: number;
        inactive: number;
        plan_limit: number;
        plan_label: string;
    };
    canManage: boolean;
}>();

const search = ref('');
const statusFilter = ref<'all' | 'active' | 'inactive'>('all');
const switchingId = ref<number | null>(null);

const statusFilters = [
    { value: 'all', label: 'Tous' },
    { value: 'active', label: 'Actifs' },
    { value: 'inactive', label: 'Inactifs' },
] as const;

const filtered = computed(() => {
    const term = search.value.trim().toLowerCase();

    return props.establishments.filter((establishment) => {
        if (statusFilter.value === 'active' && !establishment.is_active) {
            return false;
        }

        if (statusFilter.value === 'inactive' && establishment.is_active) {
            return false;
        }

        if (term === '') {
            return true;
        }

        return [establishment.name, establishment.code, establishment.city, establishment.type_label]
            .filter((value): value is string => Boolean(value))
            .some((value) => value.toLowerCase().includes(term));
    });
});

const usagePercent = computed(() => {
    if (props.summary.plan_limit <= 0) {
        return 0;
    }

    return Math.min(100, Math.round((props.summary.total / props.summary.plan_limit) * 100));
});

const planReached = computed(() => props.summary.total >= props.summary.plan_limit);

function activate(establishment: EstablishmentRow): void {
    if (establishment.is_current) {
        return;
    }

    switchingId.value = establishment.id;

    router.post(
        '/switch/establishment',
        { establishment_id: establishment.id },
        {
            preserveScroll: true,
            onFinish: () => {
                switchingId.value = null;
            },
        },
    );
}

function resetFilters(): void {
    search.value = '';
    statusFilter.value = 'all';
}
</script>

<template>
    <Head title="Établissements" />

    <div class="space-y-6">
        <PageHeader
            eyebrow="Organisation"
            title="Établissements"
            description="Chaque point de vente dispose de son équipe, de ses rôles et de son propre périmètre de données."
        >
            <template #actions>
                <AppBadge variant="brand">{{ props.summary.plan_label }}</AppBadge>
                <AppBadge :variant="props.summary.active > 0 ? 'success' : 'warning'" dot>
                    {{ props.summary.active }} actif(s)
                </AppBadge>
            </template>
        </PageHeader>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
                label="Établissements"
                :value="props.summary.total"
                hint="Rattachés à votre entreprise"
                :icon="Building2"
                tone="brand"
            />
            <StatCard
                label="Actifs"
                :value="props.summary.active"
                hint="Ouverts à l’exploitation"
                :icon="Check"
                tone="info"
            />
            <StatCard
                label="Inactifs"
                :value="props.summary.inactive"
                hint="Conservés mais fermés"
                :icon="CircleSlash"
                tone="neutral"
            />
            <StatCard
                label="Limite du plan"
                :value="`${props.summary.total} / ${props.summary.plan_limit}`"
                :hint="planReached ? 'Limite atteinte pour ce plan' : 'Places encore disponibles'"
                :icon="ShieldCheck"
                :tone="planReached ? 'danger' : 'accent'"
            />
        </div>

        <AppCard
            title="Utilisation du plan"
            :description="`${props.summary.plan_label} · ${props.summary.total} établissement(s) sur ${props.summary.plan_limit}.`"
        >
            <div class="flex items-center gap-4">
                <div class="h-2 flex-1 overflow-hidden rounded-full bg-muted-surface">
                    <div
                        class="h-full rounded-full transition-all duration-300"
                        :class="planReached ? 'bg-rose-500' : 'bg-brand-600 dark:bg-brand-400'"
                        :style="{ width: `${usagePercent}%` }"
                        role="progressbar"
                        :aria-valuenow="props.summary.total"
                        :aria-valuemin="0"
                        :aria-valuemax="props.summary.plan_limit"
                        :aria-label="`Établissements utilisés : ${props.summary.total} sur ${props.summary.plan_limit}`"
                    />
                </div>
                <span class="text-sm font-semibold text-ink">{{ usagePercent }}%</span>
            </div>
            <p v-if="planReached" class="mt-3 text-xs leading-5 text-rose-600 dark:text-rose-400">
                La limite de votre plan est atteinte. La création d’un nouvel établissement sera bloquée côté serveur.
            </p>
            <p v-else class="mt-3 text-xs leading-5 text-muted">
                Les créations et modifications seront soumises à la permission
                <span class="font-semibold text-ink">establishments.manage</span>.
            </p>
        </AppCard>

        <AppCard padding="none">
            <template #header>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="font-display text-[15px] font-semibold tracking-tight text-ink">
                            Périmètre accessible
                        </h2>
                        <p class="mt-1 text-sm text-muted">
                            {{ filtered.length }} établissement(s) affiché(s) sur {{ props.establishments.length }}.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="flex rounded-xl border border-line bg-muted-surface/60 p-1">
                            <button
                                v-for="filter in statusFilters"
                                :key="filter.value"
                                type="button"
                                class="rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                                :class="
                                    statusFilter === filter.value
                                        ? 'bg-raised text-ink shadow-sm'
                                        : 'text-muted hover:text-ink'
                                "
                                :aria-pressed="statusFilter === filter.value"
                                @click="statusFilter = filter.value"
                            >
                                {{ filter.label }}
                            </button>
                        </div>
                    </div>
                </div>
            </template>

            <div class="border-b border-line/80 px-5 py-4 sm:px-6">
                <AppInput
                    v-model="search"
                    type="search"
                    inputmode="search"
                    placeholder="Rechercher par nom, code, ville ou type…"
                    aria-label="Rechercher un établissement"
                >
                    <template #leading>
                        <Search class="size-4" />
                    </template>
                </AppInput>
            </div>

            <div v-if="filtered.length > 0" class="grid gap-4 p-5 sm:grid-cols-2 sm:p-6 xl:grid-cols-3">
                <article
                    v-for="establishment in filtered"
                    :key="establishment.id"
                    class="flex flex-col rounded-2xl border bg-raised p-5 transition"
                    :class="
                        establishment.is_current
                            ? 'border-brand-300 ring-1 ring-brand-500/20 dark:border-brand-800'
                            : 'border-line hover:border-line-strong'
                    "
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex min-w-0 items-start gap-3">
                            <span
                                class="grid size-10 shrink-0 place-items-center rounded-xl"
                                :class="
                                    establishment.is_active
                                        ? 'bg-brand-100 text-brand-700 dark:bg-brand-900/50 dark:text-brand-300'
                                        : 'bg-muted-surface text-muted'
                                "
                                aria-hidden="true"
                            >
                                <Building2 class="size-[18px]" />
                            </span>
                            <div class="min-w-0">
                                <h3 class="truncate font-display text-[15px] font-semibold text-ink">
                                    {{ establishment.name }}
                                </h3>
                                <p class="mt-0.5 truncate text-[11px] text-muted">
                                    {{ establishment.code }} · {{ establishment.type_label }}
                                </p>
                            </div>
                        </div>

                        <AppBadge :variant="establishment.is_active ? 'success' : 'danger'" dot>
                            {{ establishment.is_active ? 'Ouvert' : 'Inactif' }}
                        </AppBadge>
                    </div>

                    <div class="mt-4 space-y-1.5 text-[12px] text-muted">
                        <p v-if="establishment.address || establishment.city" class="flex items-start gap-2">
                            <MapPin class="mt-0.5 size-3.5 shrink-0" />
                            <span class="min-w-0">
                                {{ establishment.address ?? 'Adresse non renseignée' }}
                                <span v-if="establishment.city"> · {{ establishment.city }}</span>
                            </span>
                        </p>
                        <p v-if="establishment.phone" class="flex items-center gap-2">
                            <Phone class="size-3.5 shrink-0" />
                            <span>{{ establishment.phone }}</span>
                        </p>
                        <p v-if="establishment.email" class="flex items-center gap-2">
                            <Mail class="size-3.5 shrink-0" />
                            <span class="truncate">{{ establishment.email }}</span>
                        </p>
                        <p class="flex items-center gap-2">
                            <Clock class="size-3.5 shrink-0" />
                            <span>{{ establishment.timezone }} · {{ establishment.currency }}</span>
                        </p>
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <div class="rounded-xl border border-line bg-muted-surface/40 px-3 py-2">
                            <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">Équipe</p>
                            <p class="mt-0.5 text-sm font-semibold text-ink">
                                {{ establishment.members_count }} membre(s)
                            </p>
                        </div>
                        <div class="rounded-xl border border-line bg-muted-surface/40 px-3 py-2">
                            <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">Rôles</p>
                            <p class="mt-0.5 text-sm font-semibold text-ink">
                                {{ establishment.roles_count }} affecté(s)
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 flex items-center justify-between gap-3 border-t border-line/80 pt-4">
                        <p class="text-[11px] text-muted">
                            <span class="inline-flex items-center gap-1.5">
                                <Users class="size-3.5" />
                                Depuis {{ formatDate(establishment.opened_at, establishment.timezone) }}
                            </span>
                        </p>

                        <button
                            v-if="establishment.is_current"
                            type="button"
                            class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-brand-200 bg-brand-50 px-3 text-xs font-semibold text-brand-800 dark:border-brand-900/60 dark:bg-brand-950/40 dark:text-brand-300"
                            disabled
                        >
                            <Check class="size-3.5" />
                            Courant
                        </button>
                        <button
                            v-else
                            type="button"
                            class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-line bg-raised px-3 text-xs font-semibold text-ink transition hover:bg-muted-surface disabled:opacity-50"
                            :disabled="switchingId === establishment.id"
                            @click="activate(establishment)"
                        >
                            {{ switchingId === establishment.id ? 'Activation…' : 'Activer' }}
                        </button>
                    </div>
                </article>
            </div>

            <EmptyState
                v-else
                :icon="Building2"
                title="Aucun établissement ne correspond"
                description="Ajustez votre recherche ou réinitialisez les filtres pour retrouver votre périmètre complet."
            >
                <template #action>
                    <button
                        type="button"
                        class="inline-flex h-10 items-center gap-2 rounded-xl border border-line bg-raised px-4 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                        @click="resetFilters"
                    >
                        Réinitialiser les filtres
                    </button>
                </template>
            </EmptyState>

            <template v-if="props.canManage" #footer>
                <p class="text-[11px] leading-5 text-muted">
                    Vous disposez de la permission <span class="font-semibold text-ink">establishments.manage</span>.
                    La création et la modification seront activées avec le module Organisation de la Phase 2.
                </p>
            </template>
        </AppCard>

        <p class="text-[11px] leading-5 text-muted">
            Besoin de rattacher des collaborateurs ?
            <Link href="/team" class="font-semibold text-brand-700 hover:text-brand-800 dark:text-brand-400">
                Consulter l’équipe et les rôles
            </Link>
            .
        </p>
    </div>
</template>
