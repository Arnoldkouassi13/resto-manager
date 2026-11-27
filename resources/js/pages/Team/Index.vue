<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    CalendarClock,
    KeyRound,
    Search,
    ShieldCheck,
    UserRoundCheck,
    Users,
    UsersRound,
} from '@lucide/vue';
import type { Paginated } from '@/types';
import { formatDate, formatDateTime } from '@/lib/utils';
import AppBadge from '@/components/AppBadge.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';

interface AssignmentRow {
    establishment_id: number;
    establishment: string | null;
    role: string | null;
    role_slug: string | null;
}

interface MemberRow {
    id: number;
    user_id: number;
    name: string;
    email: string;
    initials: string;
    status: string;
    is_owner: boolean;
    joined_at: string | null;
    last_login_at: string | null;
    assignments: AssignmentRow[];
}

interface RoleRow {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    level: number;
    permissions_count: number;
    is_system: boolean;
}

const props = defineProps<{
    members: Paginated<MemberRow>;
    roles: RoleRow[];
    filters: { q: string };
    summary: {
        members: number;
        assignments: number;
        roles: number;
    };
    canManage: boolean;
}>();

const search = ref(props.filters.q);

const statusLabels: Record<string, string> = {
    active: 'Actif',
    invited: 'Invité',
    suspended: 'Suspendu',
};

const statusVariants: Record<string, 'success' | 'warning' | 'danger'> = {
    active: 'success',
    invited: 'warning',
    suspended: 'danger',
};

function submitSearch(): void {
    router.get(
        '/team',
        { q: search.value.trim() || undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function clearSearch(): void {
    search.value = '';
    submitSearch();
}
</script>

<template>
    <Head title="Équipe & rôles" />

    <div class="space-y-6">
        <PageHeader
            eyebrow="Organisation"
            title="Équipe & rôles"
            description="Les droits sont attribués par établissement et contrôlés côté serveur à chaque requête."
        >
            <template #actions>
                <AppBadge variant="brand">{{ props.summary.roles }} rôle(s)</AppBadge>
                <AppBadge variant="info" dot>{{ props.summary.assignments }} affectation(s)</AppBadge>
            </template>
        </PageHeader>

        <div class="grid gap-4 sm:grid-cols-3">
            <StatCard
                label="Membres actifs"
                :value="props.summary.members"
                hint="Comptes rattachés à l’entreprise"
                :icon="Users"
                tone="brand"
            />
            <StatCard
                label="Affectations"
                :value="props.summary.assignments"
                hint="Couples utilisateur · établissement · rôle"
                :icon="UserRoundCheck"
                tone="info"
            />
            <StatCard
                label="Rôles configurés"
                :value="props.summary.roles"
                hint="Catalogue propre à l’entreprise"
                :icon="ShieldCheck"
                tone="accent"
            />
        </div>

        <AppCard title="Membres de l’entreprise" description="Recherche serveur, résultats paginés." padding="none">
            <template #actions>
                <form class="flex items-center gap-2" @submit.prevent="submitSearch">
                    <AppInput
                        v-model="search"
                        type="search"
                        inputmode="search"
                        placeholder="Nom ou e-mail…"
                        aria-label="Rechercher un membre"
                    >
                        <template #leading>
                            <Search class="size-4" />
                        </template>
                    </AppInput>
                    <button
                        type="submit"
                        class="inline-flex h-11 shrink-0 items-center gap-2 rounded-xl bg-brand-700 px-4 text-sm font-semibold text-white shadow-soft transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950 dark:hover:bg-brand-400"
                    >
                        Rechercher
                    </button>
                </form>
            </template>

            <div v-if="props.members.data.length > 0" class="overflow-x-auto">
                <table class="w-full min-w-[780px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Membre</th>
                            <th class="px-4 py-3 font-semibold">Statut</th>
                            <th class="px-4 py-3 font-semibold">Affectations</th>
                            <th class="px-5 py-3 font-semibold sm:px-6">Dernière connexion</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/80">
                        <tr
                            v-for="member in props.members.data"
                            :key="member.id"
                            class="align-top transition hover:bg-muted-surface/35"
                        >
                            <td class="px-5 py-4 sm:px-6">
                                <div class="flex items-start gap-3">
                                    <span
                                        class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-100 text-xs font-semibold text-brand-800 dark:bg-brand-900/50 dark:text-brand-300"
                                        aria-hidden="true"
                                    >
                                        {{ member.initials }}
                                    </span>
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="font-semibold text-ink">{{ member.name }}</p>
                                            <AppBadge v-if="member.is_owner" variant="brand">Propriétaire</AppBadge>
                                        </div>
                                        <p class="mt-0.5 truncate text-[11px] text-muted">{{ member.email }}</p>
                                        <p class="mt-1 text-[10px] text-muted/80">
                                            Membre depuis {{ formatDate(member.joined_at) }}
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-4">
                                <AppBadge :variant="statusVariants[member.status] ?? 'neutral'" dot>
                                    {{ statusLabels[member.status] ?? member.status }}
                                </AppBadge>
                            </td>
                            <td class="px-4 py-4">
                                <div v-if="member.assignments.length > 0" class="flex flex-wrap gap-1.5">
                                    <span
                                        v-for="assignment in member.assignments"
                                        :key="`${assignment.establishment_id}-${assignment.role_slug}`"
                                        class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-muted-surface/60 px-2 py-1 text-[11px] text-ink"
                                    >
                                        <span class="font-semibold">{{ assignment.role ?? 'Rôle supprimé' }}</span>
                                        <span class="text-muted">·</span>
                                        <span class="text-muted">{{ assignment.establishment ?? 'Établissement supprimé' }}</span>
                                    </span>
                                </div>
                                <p v-else class="text-[11px] text-muted">Aucune affectation</p>
                            </td>
                            <td class="px-5 py-4 text-[12px] text-muted sm:px-6">
                                <span class="inline-flex items-center gap-1.5">
                                    <CalendarClock class="size-3.5 shrink-0" />
                                    {{ formatDateTime(member.last_login_at) }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <EmptyState
                v-else
                :icon="Users"
                title="Aucun membre trouvé"
                :description="
                    props.filters.q
                        ? `Aucun résultat pour « ${props.filters.q} ».`
                        : 'Aucun membre n’est encore rattaché à cette entreprise.'
                "
            >
                <template #action>
                    <button
                        v-if="props.filters.q"
                        type="button"
                        class="inline-flex h-10 items-center gap-2 rounded-xl border border-line bg-raised px-4 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                        @click="clearSearch"
                    >
                        Effacer la recherche
                    </button>
                </template>
            </EmptyState>

            <template #footer>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-[11px] text-muted">
                        <template v-if="props.members.total > 0">
                            {{ props.members.from }}–{{ props.members.to }} sur {{ props.members.total }} membre(s)
                        </template>
                        <template v-else>0 membre</template>
                    </p>

                    <nav class="flex items-center gap-2" aria-label="Pagination des membres">
                        <Link
                            v-if="props.members.prev_page_url"
                            :href="props.members.prev_page_url"
                            preserve-scroll
                            class="inline-flex h-9 items-center rounded-lg border border-line bg-raised px-3 text-xs font-semibold text-ink transition hover:bg-muted-surface"
                        >
                            Précédent
                        </Link>
                        <span
                            v-else
                            class="inline-flex h-9 cursor-not-allowed items-center rounded-lg border border-line bg-muted-surface/50 px-3 text-xs font-semibold text-muted/60"
                        >
                            Précédent
                        </span>

                        <span class="px-1 text-[11px] font-semibold text-muted">
                            Page {{ props.members.current_page }} / {{ props.members.last_page }}
                        </span>

                        <Link
                            v-if="props.members.next_page_url"
                            :href="props.members.next_page_url"
                            preserve-scroll
                            class="inline-flex h-9 items-center rounded-lg border border-line bg-raised px-3 text-xs font-semibold text-ink transition hover:bg-muted-surface"
                        >
                            Suivant
                        </Link>
                        <span
                            v-else
                            class="inline-flex h-9 cursor-not-allowed items-center rounded-lg border border-line bg-muted-surface/50 px-3 text-xs font-semibold text-muted/60"
                        >
                            Suivant
                        </span>
                    </nav>
                </div>
            </template>
        </AppCard>

        <AppCard
            title="Rôles et permissions"
            description="Chaque rôle est propre à l’entreprise ; les affectations le relient à un établissement précis."
            padding="none"
        >
            <div v-if="props.roles.length > 0" class="grid gap-px bg-line/70 sm:grid-cols-2 xl:grid-cols-3">
                <article v-for="role in props.roles" :key="role.id" class="bg-raised p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-display text-sm font-semibold text-ink">{{ role.name }}</h3>
                                <AppBadge v-if="role.is_system" variant="neutral">Système</AppBadge>
                            </div>
                            <p class="mt-0.5 text-[11px] font-medium uppercase tracking-wide text-muted">
                                {{ role.slug }} · niveau {{ role.level }}
                            </p>
                        </div>
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-muted-surface text-muted">
                            <KeyRound class="size-4" />
                        </span>
                    </div>

                    <p class="mt-3 line-clamp-2 min-h-10 text-[12px] leading-5 text-muted">
                        {{ role.description ?? 'Aucune description fournie.' }}
                    </p>

                    <p class="mt-3 inline-flex items-center gap-1.5 rounded-lg border border-line bg-muted-surface/50 px-2 py-1 text-[11px] font-semibold text-ink">
                        <UsersRound class="size-3.5" />
                        {{ role.permissions_count }} permission(s)
                    </p>
                </article>
            </div>

            <EmptyState
                v-else
                :icon="ShieldCheck"
                title="Aucun rôle"
                description="Les rôles système sont créés à l’initialisation de l’entreprise."
            />

            <template v-if="props.canManage" #footer>
                <p class="text-[11px] leading-5 text-muted">
                    Vous disposez de la permission <span class="font-semibold text-ink">users.manage</span>.
                    L’invitation et la modification des affectations seront activées avec le module Équipe de la Phase 2.
                </p>
            </template>
        </AppCard>
    </div>
</template>
