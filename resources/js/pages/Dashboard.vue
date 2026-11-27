<script setup lang="ts">
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import {
    Activity,
    ArrowRight,
    Bell,
    Building2,
    CheckCircle2,
    ChefHat,
    CircleAlert,
    KeyRound,
    LayoutGrid,
    Package,
    PackagePlus,
    Settings2,
    ShieldCheck,
    Sparkles,
    TriangleAlert,
    Users,
    UsersRound,
} from '@lucide/vue';
import type { HealthSnapshot } from '@/types';
import { formatDateTime } from '@/lib/utils';
import AppBadge from '@/components/AppBadge.vue';
import AppCard from '@/components/AppCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';

interface EstablishmentRow {
    id: number;
    name: string;
    code: string;
    type: string;
    type_label: string;
    city: string | null;
    is_active: boolean;
    members_count: number;
    roles_count: number;
    is_current: boolean;
}

interface ActivityRow {
    id: number;
    actor: string;
    action: string;
    description: string | null;
    at: string | null;
    at_label: string | null;
}

interface StockRemainingRow {
    id: number;
    name: string;
    unit_code: string;
    remaining: number;
    is_available: boolean;
    reason: string | null;
}

interface Operations {
    tables: {
        total: number;
        free: number;
        occupied: number;
    };
    open_tickets: number;
    stock_outages: number;
    stock_remaining: StockRemainingRow[];
}

interface NotificationRow {
    id: number;
    type: string;
    title: string;
    body: string | null;
    is_read: boolean;
    at_label: string | null;
}

const props = defineProps<{
    greetingName: string;
    today: string;
    stats: {
        establishments: number;
        members: number;
        roles: number;
        permissions: number;
    };
    establishments: EstablishmentRow[];
    recentActivity: ActivityRow[];
    operations: Operations;
    notifications: NotificationRow[];
    unreadNotifications: number;
    health: HealthSnapshot;
    can: {
        view_establishments: boolean;
        manage_establishments: boolean;
        view_users: boolean;
        view_audit: boolean;
        view_settings: boolean;
        manage_printers: boolean;
        view_notifications: boolean;
        view_stocks: boolean;
        manage_stocks: boolean;
    };
}>();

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
    ok: 'text-brand-600 dark:text-brand-400',
    warning: 'text-amber-600 dark:text-amber-400',
    error: 'text-rose-600 dark:text-rose-400',
};

const actionLabels: Record<string, string> = {
    'auth.login': 'Connexion',
    'auth.logout': 'Déconnexion',
    'tenant.switched': 'Changement d’entreprise',
    'establishment.switched': 'Changement d’établissement',
    'settings.updated': 'Paramètre mis à jour',
    'station.created': 'Poste créé',
    'station.updated': 'Poste mis à jour',
    'printer.created': 'Imprimante créée',
    'printer.updated': 'Imprimante mise à jour',
    'notification.read': 'Notification lue',
};
</script>

<template>
    <Head title="Tableau de bord" />

    <div class="space-y-6">
        <PageHeader
            eyebrow="Vue d’ensemble"
            :title="`Bonjour, ${props.greetingName}.`"
            :description="`${props.today} · ${props.stats.establishments} établissement(s) actif(s) dans votre périmètre.`"
        >
            <template #actions>
                <AppBadge :variant="healthTone" dot>{{ healthLabel }}</AppBadge>
                <Link
                    v-if="props.can.view_settings"
                    href="/settings"
                    class="inline-flex h-10 items-center gap-2 rounded-xl border border-line bg-raised px-3.5 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                >
                    <Settings2 class="size-4" />
                    Paramètres
                </Link>
                <Link
                    v-if="props.can.view_audit"
                    href="/system"
                    class="inline-flex h-10 items-center gap-2 rounded-xl border border-line bg-raised px-3.5 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                >
                    <Activity class="size-4" />
                    Diagnostic
                </Link>
            </template>
        </PageHeader>

        <section
            class="relative overflow-hidden rounded-3xl border border-[#c99b5f]/40 bg-feature-gradient px-5 py-6 text-ink shadow-lift sm:px-7 sm:py-7"
        >
            <div class="absolute inset-0 bg-grid opacity-30" aria-hidden="true" />
            <div class="absolute -right-16 -top-20 size-64 rounded-full bg-white/40 blur-3xl" aria-hidden="true" />

            <div class="relative z-10 flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                <div class="max-w-2xl">
                    <p class="inline-flex items-center gap-2 rounded-full border border-black/10 bg-white/45 px-3 py-1.5 text-[10px] font-semibold uppercase tracking-[0.16em] text-brand-700">
                        <Sparkles class="size-3.5" />
                        Socle multi-entreprises opérationnel
                    </p>
                    <h2 class="mt-4 text-balance font-display text-2xl font-semibold leading-tight tracking-tight text-ink sm:text-[28px]">
                        Une base fiable avant d’accélérer.
                    </h2>
                    <p class="mt-2 max-w-xl text-[13px] leading-6 text-[#4a3f33]">
                        Isolation des données, rôles par établissement, audit des opérations sensibles et contrôles
                        de santé sont actifs. Les modules financiers s’appuieront sur ce socle.
                    </p>
                </div>

                <div class="grid shrink-0 grid-cols-3 gap-2 sm:gap-3">
                    <div class="rounded-2xl border border-black/10 bg-white/55 px-3 py-3 text-center">
                        <ShieldCheck class="mx-auto size-4 text-brand-600" />
                        <p class="mt-2 text-[10px] font-semibold uppercase tracking-wide text-[#5a4c3d]">Isolation</p>
                        <p class="mt-0.5 text-[11px] font-semibold text-ink">Serveur + SQL</p>
                    </div>
                    <div class="rounded-2xl border border-black/10 bg-white/55 px-3 py-3 text-center">
                        <UsersRound class="mx-auto size-4 text-brand-600" />
                        <p class="mt-2 text-[10px] font-semibold uppercase tracking-wide text-[#5a4c3d]">Rôles</p>
                        <p class="mt-0.5 text-[11px] font-semibold text-ink">Par établissement</p>
                    </div>
                    <div class="rounded-2xl border border-black/10 bg-white/55 px-3 py-3 text-center">
                        <Activity class="mx-auto size-4 text-brand-600" />
                        <p class="mt-2 text-[10px] font-semibold uppercase tracking-wide text-[#5a4c3d]">Audit</p>
                        <p class="mt-0.5 text-[11px] font-semibold text-ink">Immuable</p>
                    </div>
                </div>
            </div>
        </section>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
                label="Établissements actifs"
                :value="props.stats.establishments"
                hint="Points de vente ouverts"
                :icon="Building2"
                tone="brand"
            />
            <StatCard
                label="Membres actifs"
                :value="props.stats.members"
                hint="Comptes rattachés à l’entreprise"
                :icon="Users"
                tone="info"
            />
            <StatCard
                label="Rôles configurés"
                :value="props.stats.roles"
                hint="Droits appliqués côté serveur"
                :icon="UsersRound"
                tone="accent"
            />
            <StatCard
                label="Permissions"
                :value="props.stats.permissions"
                hint="Catalogue global disponible"
                :icon="KeyRound"
                tone="neutral"
            />
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <StatCard
                label="Tables libres"
                :value="props.operations.tables.free"
                :hint="`${props.operations.tables.total} table(s) dans l’établissement actif`"
                :icon="LayoutGrid"
                tone="accent"
            />
            <StatCard
                label="Tickets en cours"
                :value="props.operations.open_tickets"
                hint="Bons cuisine et bar non remis au service"
                :icon="ChefHat"
                tone="info"
            />
            <StatCard
                label="Ruptures de stock"
                :value="props.operations.stock_outages"
                hint="Niveaux sans quantité disponible"
                :icon="Package"
                :tone="props.operations.stock_outages > 0 ? 'danger' : 'neutral'"
            />
        </div>

        <AppCard title="État des stocks" description="Quantité restante dans l’établissement actif." padding="none">
            <template #actions>
                <Link
                    v-if="props.can.manage_stocks"
                    href="/stocks/receipts"
                    class="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 transition hover:text-brand-800 dark:text-brand-400"
                >
                    <PackagePlus class="size-3.5" />
                    Stocker la marchandise
                </Link>
                <Link
                    v-else-if="props.can.view_stocks"
                    href="/stocks"
                    class="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 transition hover:text-brand-800 dark:text-brand-400"
                >
                    Voir les stocks
                    <ArrowRight class="size-3.5" />
                </Link>
            </template>

            <div v-if="props.operations.stock_remaining.length > 0" class="divide-y divide-line/80">
                <div
                    v-for="row in props.operations.stock_remaining"
                    :key="row.id"
                    class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6"
                >
                    <Package class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ row.name }}</p>
                        <p class="text-[11px] text-muted">
                            {{ row.is_available ? 'Disponible à la vente' : (row.reason ?? 'Rupture de stock') }}
                        </p>
                    </div>
                    <span class="text-[13px] font-semibold text-ink">{{ row.remaining }} {{ row.unit_code }}</span>
                    <AppBadge :variant="row.is_available ? 'success' : 'danger'" dot>
                        {{ row.is_available ? 'Disponible' : 'Indisponible' }}
                    </AppBadge>
                </div>
            </div>

            <EmptyState
                v-else
                :icon="Package"
                title="Aucun produit suivi"
                description="Les produits avec suivi de stock apparaîtront ici avec leur quantité restante."
            />
        </AppCard>

        <div class="grid gap-6 xl:grid-cols-[1.55fr_1fr]">
            <AppCard title="Établissements" description="Votre périmètre actuel, sans données simulées." padding="none">
                <template v-if="props.can.view_establishments" #actions>
                    <Link
                        href="/establishments"
                        class="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 transition hover:text-brand-800 dark:text-brand-400"
                    >
                        Tout voir
                        <ArrowRight class="size-3.5" />
                    </Link>
                </template>

                <div v-if="props.establishments.length > 0" class="overflow-x-auto">
                    <table class="w-full min-w-[560px] text-left text-sm">
                        <thead>
                            <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                                <th class="px-5 py-3 font-semibold sm:px-6">Établissement</th>
                                <th class="px-4 py-3 font-semibold">Équipe</th>
                                <th class="px-4 py-3 font-semibold">Rôles</th>
                                <th class="px-5 py-3 font-semibold sm:px-6">Statut</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line/80">
                            <tr v-for="establishment in props.establishments" :key="establishment.id" class="transition hover:bg-muted-surface/35">
                                <td class="px-5 py-3.5 sm:px-6">
                                    <div class="flex items-center gap-3">
                                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-100 text-brand-700 dark:bg-brand-900/50 dark:text-brand-300">
                                            <Building2 class="size-4" />
                                        </span>
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <p class="truncate font-semibold text-ink">{{ establishment.name }}</p>
                                                <AppBadge v-if="establishment.is_current" variant="brand">Actif</AppBadge>
                                            </div>
                                            <p class="mt-0.5 text-[11px] text-muted">
                                                {{ establishment.code }} · {{ establishment.type_label }}<span v-if="establishment.city"> · {{ establishment.city }}</span>
                                            </p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5 text-[13px] text-muted">
                                    {{ establishment.members_count }} membre(s)
                                </td>
                                <td class="px-4 py-3.5 text-[13px] text-muted">
                                    {{ establishment.roles_count }}
                                </td>
                                <td class="px-5 py-3.5 sm:px-6">
                                    <AppBadge :variant="establishment.is_active ? 'success' : 'danger'" dot>
                                        {{ establishment.is_active ? 'Ouvert' : 'Inactif' }}
                                    </AppBadge>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <EmptyState
                    v-else
                    :icon="Building2"
                    title="Aucun établissement"
                    description="Votre entreprise n’a encore aucun point de vente rattaché."
                />
            </AppCard>

            <AppCard title="Activité récente" description="Journal d’audit de votre entreprise." padding="none">
                <div v-if="props.recentActivity.length > 0" class="divide-y divide-line/80">
                    <div
                        v-for="activity in props.recentActivity"
                        :key="activity.id"
                        class="flex gap-3 px-5 py-3.5 sm:px-6"
                    >
                        <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-lg bg-muted-surface text-muted">
                            <Activity class="size-3.5" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-[13px] font-medium text-ink">
                                {{ actionLabels[activity.action] ?? activity.action }}
                            </p>
                            <p class="mt-0.5 truncate text-[11px] text-muted">
                                {{ activity.actor }}<span v-if="activity.description"> · {{ activity.description }}</span>
                            </p>
                            <p class="mt-1 text-[10px] text-muted/80">{{ activity.at_label ?? '—' }}</p>
                        </div>
                    </div>
                </div>

                <EmptyState
                    v-else
                    :icon="Activity"
                    title="Aucune activité"
                    description="Les opérations sensibles apparaîtront ici dès la première action."
                />
            </AppCard>
        </div>

        <AppCard
            v-if="props.can.view_notifications"
            title="Notifications"
            :description="props.unreadNotifications > 0 ? `${props.unreadNotifications} non lue(s)` : 'Aucune notification non lue.'"
            padding="none"
        >
            <template #actions>
                <AppBadge :variant="props.unreadNotifications > 0 ? 'warning' : 'neutral'" dot>
                    {{ props.unreadNotifications }}
                </AppBadge>
            </template>

            <div v-if="props.notifications.length > 0" class="divide-y divide-line/80">
                <div
                    v-for="notification in props.notifications"
                    :key="notification.id"
                    class="flex items-start gap-3 px-5 py-3.5 sm:px-6"
                >
                    <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-lg bg-muted-surface text-muted">
                        <Bell class="size-3.5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-[13px] font-medium text-ink">{{ notification.title }}</p>
                        <p v-if="notification.body" class="mt-0.5 text-[11px] leading-5 text-muted">
                            {{ notification.body }}
                        </p>
                        <p class="mt-1 text-[10px] text-muted/80">{{ notification.at_label ?? '—' }}</p>
                    </div>
                    <Link
                        v-if="!notification.is_read"
                        :href="`/notifications/${notification.id}/read`"
                        method="post"
                        as="button"
                        preserve-scroll
                        class="shrink-0 rounded-lg border border-line px-2.5 py-1.5 text-[11px] font-semibold text-brand-700 transition hover:bg-muted-surface dark:text-brand-400"
                    >
                        Marquer lue
                    </Link>
                    <AppBadge v-else variant="neutral">Lue</AppBadge>
                </div>
            </div>

            <EmptyState
                v-else
                :icon="Bell"
                title="Aucune notification"
                description="Les alertes opérationnelles apparaîtront ici lorsqu’elles seront générées."
            />
        </AppCard>

        <AppCard title="Santé de la plateforme" description="Contrôles exécutés à l’instant, pas de statut simulé." padding="none">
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
                        <p class="mt-0.5 truncate text-[12px] text-muted">{{ check.value }}</p>
                        <p class="mt-1 text-[11px] leading-5 text-muted/80">{{ check.hint }}</p>
                    </div>
                </div>
            </div>

            <template #footer>
                <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted">
                    <span>Dernier contrôle : {{ formatDateTime(props.health.generated_at) }}</span>
                    <span v-if="props.can.view_audit">
                        <Link href="/system" class="font-semibold text-brand-700 hover:text-brand-800 dark:text-brand-400">
                            Ouvrir le diagnostic complet
                        </Link>
                    </span>
                </div>
            </template>
        </AppCard>
    </div>
</template>
