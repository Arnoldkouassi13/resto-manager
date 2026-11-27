<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Bell,
    BookOpen,
    Building2,
    CalendarCheck2,
    Check,
    ChefHat,
    ChevronDown,
    ClipboardList,
    CloudOff,
    FileBarChart2,
    FileText,
    Handshake,
    LayoutDashboard,
    LogOut,
    Menu,
    Package,
    ReceiptText,
    Settings2,
    ShieldCheck,
    ShoppingCart,
    Table2,
    Truck,
    Users,
    UsersRound,
    Wallet,
    Warehouse,
    Wine,
    X,
} from '@lucide/vue';
import type { SharedPageProps } from '@/types';
import { usePermissions } from '@/composables/usePermissions';
import { cn } from '@/lib/utils';
import AppBadge from '@/components/AppBadge.vue';
import AppDropdown from '@/components/AppDropdown.vue';
import BrandMark from '@/components/BrandMark.vue';
import FlashToasts from '@/components/FlashToasts.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';

const page = usePage<SharedPageProps>();
const { can } = usePermissions();
const mobileOpen = ref(false);

const auth = computed(() => page.props.auth);
const tenant = computed(() => page.props.tenant);
const establishment = computed(() => page.props.establishment);
const tenants = computed(() => page.props.tenants ?? []);
const establishments = computed(() => page.props.establishments ?? []);

const currentPath = computed(() => page.url.split('?')[0] ?? '/');

const displayCurrency = computed(
    () => establishment.value?.currency ?? tenant.value?.currency ?? page.props.app.currency,
);
const displayTimezone = computed(
    () => establishment.value?.timezone ?? tenant.value?.timezone ?? page.props.app.timezone,
);

const sections = computed(() =>
    [
        {
            label: 'Pilotage',
            items: [
                {
                    label: 'Tableau de bord',
                    href: '/dashboard',
                    icon: LayoutDashboard,
                    permission: 'dashboard.view',
                },
                {
                    label: 'Rapports',
                    href: '/reports',
                    icon: FileBarChart2,
                    permission: 'reports.view',
                },
                {
                    label: 'Notifications',
                    href: '/notifications',
                    icon: Bell,
                    permission: 'notifications.view',
                },
                {
                    label: 'Sécurité MFA',
                    href: '/mfa/challenge',
                    icon: ShieldCheck,
                    permission: 'dashboard.view',
                },
            ],
        },
        {
            label: 'Service',
            items: [
                {
                    label: 'Plan de salle',
                    href: '/tables',
                    icon: Table2,
                    permission: 'tables.view',
                },
                {
                    label: 'Commandes',
                    href: '/orders',
                    icon: ClipboardList,
                    permission: 'orders.view',
                },
                {
                    label: 'Livraisons',
                    href: '/deliveries',
                    icon: Truck,
                    permission: 'orders.view',
                },
                {
                    label: 'Cuisine',
                    href: '/kitchen',
                    icon: ChefHat,
                    permission: 'kitchen.manage',
                },
                {
                    label: 'Bar',
                    href: '/bar',
                    icon: Wine,
                    permission: 'bar.manage',
                },
                {
                    label: 'Caisse',
                    href: '/cash',
                    icon: Wallet,
                    permission: 'cash.view',
                },
                {
                    label: 'Ventes',
                    href: '/sales',
                    icon: ReceiptText,
                    permission: 'sales.view',
                },
                {
                    label: 'Documents',
                    href: '/documents',
                    icon: FileText,
                    permission: 'documents.view',
                },
                {
                    label: 'Mode hors ligne',
                    href: '/offline',
                    icon: CloudOff,
                    permission: 'sales.create',
                },
            ],
        },
        {
            label: 'Finances',
            items: [
                {
                    label: 'Dépenses',
                    href: '/expenses',
                    icon: ReceiptText,
                    permission: 'expenses.manage',
                },
                {
                    label: 'Trésorerie',
                    href: '/treasury',
                    icon: Wallet,
                    permission: 'treasury.view',
                },
            ],
        },
        {
            label: 'Exploitation',
            items: [
                {
                    label: 'Catalogue',
                    href: '/catalog',
                    icon: Package,
                    permission: 'catalog.view',
                },
                {
                    label: 'Recettes',
                    href: '/recipes',
                    icon: BookOpen,
                    permission: 'recipes.view',
                },
                {
                    label: 'Stocks',
                    href: '/stocks',
                    icon: Warehouse,
                    permission: 'stocks.view',
                },
                {
                    label: 'Inventaires',
                    href: '/inventories',
                    icon: ClipboardList,
                    permission: 'stocks.view',
                },
                {
                    label: 'Transferts',
                    href: '/transfers',
                    icon: Truck,
                    permission: 'stocks.view',
                },
                {
                    label: 'Fournisseurs',
                    href: '/suppliers',
                    icon: Handshake,
                    permission: 'suppliers.view',
                },
                {
                    label: 'Achats',
                    href: '/purchases',
                    icon: ShoppingCart,
                    permission: 'purchases.view',
                },
            ],
        },
        {
            label: 'Organisation',
            items: [
                {
                    label: 'Établissements',
                    href: '/establishments',
                    icon: Building2,
                    permission: 'establishments.view',
                },
                {
                    label: 'Équipe & rôles',
                    href: '/team',
                    icon: Users,
                    permission: 'users.view',
                },
                {
                    label: 'Employés',
                    href: '/employees',
                    icon: UsersRound,
                    permission: 'employees.view',
                },
                {
                    label: 'Pointage',
                    href: '/attendance',
                    icon: CalendarCheck2,
                    permission: 'attendance.manage',
                },
                {
                    label: 'Paramètres',
                    href: '/settings',
                    icon: Settings2,
                    permission: 'settings.manage',
                },
            ],
        },
        {
            label: 'Système',
            items: [
                {
                    label: 'Diagnostic',
                    href: '/system',
                    icon: Activity,
                    permission: 'audit.view',
                },
            ],
        },
    ]
        .map((section) => ({
            ...section,
            items: section.items.filter((item) => can(item.permission)),
        }))
        .filter((section) => section.items.length > 0),
);

function isActive(href: string): boolean {
    return currentPath.value === href || currentPath.value.startsWith(`${href}/`);
}

function switchTenant(id: number, close: () => void): void {
    if (id === tenant.value?.id) {
        close();
        return;
    }

    router.post('/switch/tenant', { tenant_id: id }, {
        preserveScroll: true,
        onSuccess: () => close(),
    });
}

function switchEstablishment(id: number, close: () => void): void {
    if (id === establishment.value?.id) {
        close();
        return;
    }

    router.post('/switch/establishment', { establishment_id: id }, {
        preserveScroll: true,
        onSuccess: () => close(),
    });
}

function logout(): void {
    router.post('/logout');
}

watch(
    () => page.url,
    () => {
        mobileOpen.value = false;
    },
);
</script>

<template>
    <div class="min-h-screen bg-surface">
        <a
            href="#main-content"
            class="sr-only z-[200] rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white focus:not-sr-only focus:fixed focus:left-4 focus:top-4"
        >
            Aller au contenu
        </a>

        <FlashToasts />

        <div
            v-if="mobileOpen"
            class="fixed inset-0 z-40 bg-slate-950/55 backdrop-blur-sm lg:hidden"
            aria-hidden="true"
            @click="mobileOpen = false"
        />

        <aside
            class="fixed inset-y-0 left-0 z-50 flex w-72 max-w-[86vw] flex-col border-r border-nav-ink/10 bg-nav text-nav-ink transition-transform duration-200 ease-out lg:translate-x-0"
            :class="mobileOpen ? 'translate-x-0 shadow-2xl' : '-translate-x-full'"
        >
            <div class="shrink-0 px-5 pb-5 pt-5">
                <div class="flex items-center justify-between">
                    <Link href="/dashboard" class="flex items-center gap-3" aria-label="Resto Manager — tableau de bord">
                        <BrandMark size="md" />
                        <span class="min-w-0">
                            <span class="block font-display text-[17px] font-semibold tracking-tight text-nav-ink">
                                Resto Manager
                            </span>
                            <span class="mt-0.5 block text-[10px] font-semibold uppercase tracking-[0.18em] text-nav-muted">
                                Restaurant OS
                            </span>
                        </span>
                    </Link>

                    <button
                        type="button"
                        class="grid size-9 place-items-center rounded-lg text-nav-muted transition hover:bg-white/55 hover:text-nav-ink lg:hidden"
                        aria-label="Fermer le menu"
                        @click="mobileOpen = false"
                    >
                        <X class="size-5" />
                    </button>
                </div>

                <AppDropdown v-if="tenant" class="mt-5" align="left" panel-class="w-[17rem]">
                    <template #trigger="{ toggle, open }">
                        <button
                            type="button"
                            class="flex w-full items-center gap-3 rounded-2xl border border-nav-ink/10 bg-white/45 p-3 text-left transition hover:bg-white/65"
                            :aria-expanded="open"
                            @click="toggle"
                        >
                            <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-600/15 text-brand-700 dark:text-brand-300">
                                <Building2 class="size-[18px]" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-nav-ink">{{ tenant.name }}</span>
                                <span class="mt-0.5 block text-[11px] text-nav-muted">
                                    {{ tenant.plan_label }} · {{ tenant.status_label }}
                                </span>
                            </span>
                            <ChevronDown class="size-4 shrink-0 text-nav-muted" />
                        </button>
                    </template>

                    <template #content="{ close }">
                        <p class="px-2.5 pb-1.5 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-muted">
                            Entreprises
                        </p>
                        <button
                            v-for="option in tenants"
                            :key="option.id"
                            type="button"
                            class="flex w-full items-center gap-2 rounded-xl px-2.5 py-2 text-left text-sm transition hover:bg-muted-surface"
                            @click="switchTenant(option.id, close)"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium text-ink">{{ option.name }}</span>
                                <span class="block text-[11px] text-muted">{{ option.plan_label }}</span>
                            </span>
                            <Check v-if="option.id === tenant.id" class="size-4 shrink-0 text-brand-600 dark:text-brand-400" />
                        </button>
                    </template>
                </AppDropdown>

                <div v-else class="mt-5 rounded-2xl border border-nav-ink/10 bg-white/40 p-3 text-xs text-nav-muted">
                    Aucune entreprise active.
                </div>
            </div>

            <nav class="scrollbar-thin flex-1 overflow-y-auto px-3 pb-4" aria-label="Navigation principale">
                <div v-for="section in sections" :key="section.label" class="mb-5">
                    <p class="mb-1.5 px-3 text-[10px] font-semibold uppercase tracking-[0.16em] text-nav-muted/70">
                        {{ section.label }}
                    </p>
                    <div class="space-y-1">
                        <Link
                            v-for="item in section.items"
                            :key="item.href"
                            :href="item.href"
                            class="group relative flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition"
                            :class="
                                isActive(item.href)
                                    ? 'bg-white/65 text-nav-ink'
                                    : 'text-nav-muted hover:bg-white/45 hover:text-nav-ink'
                            "
                            :aria-current="isActive(item.href) ? 'page' : undefined"
                        >
                            <span
                                v-if="isActive(item.href)"
                                class="absolute inset-y-2 left-0 w-0.5 rounded-full bg-brand-600"
                                aria-hidden="true"
                            />
                            <component :is="item.icon" class="size-[18px] shrink-0" />
                            <span>{{ item.label }}</span>
                        </Link>
                    </div>
                </div>
            </nav>

            <div class="shrink-0 border-t border-nav-ink/10 p-4">
                <div v-if="auth" class="flex items-center gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-600/15 text-sm font-semibold text-brand-700 dark:text-brand-300">
                        {{ auth.user.initials }}
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-nav-ink">{{ auth.user.name }}</p>
                        <p class="truncate text-[11px] text-nav-muted">{{ auth.user.email }}</p>
                    </div>
                    <button
                        type="button"
                        class="grid size-9 place-items-center rounded-lg text-nav-muted transition hover:bg-white/55 hover:text-nav-ink"
                        aria-label="Se déconnecter"
                        title="Se déconnecter"
                        @click="logout"
                    >
                        <LogOut class="size-[17px]" />
                    </button>
                </div>

                <div class="mt-3 flex items-center justify-between text-[10px] uppercase tracking-[0.14em] text-nav-muted/70">
                    <span>v{{ page.props.app.version }}</span>
                    <span>{{ page.props.app.environment }}</span>
                </div>
            </div>
        </aside>

        <div class="flex min-h-screen flex-col lg:pl-72">
            <header
                class="sticky top-0 z-30 flex h-16 items-center gap-3 border-b border-line bg-surface/85 px-4 backdrop-blur-xl sm:px-6 lg:px-8"
            >
                <button
                    type="button"
                    class="grid size-10 place-items-center rounded-xl border border-line bg-raised text-muted shadow-sm transition hover:text-ink lg:hidden"
                    aria-label="Ouvrir le menu"
                    @click="mobileOpen = true"
                >
                    <Menu class="size-5" />
                </button>

                <AppDropdown v-if="establishment" align="left" panel-class="w-72">
                    <template #trigger="{ toggle, open }">
                        <button
                            type="button"
                            class="flex min-w-0 items-center gap-2.5 rounded-xl border border-line bg-raised px-3 py-2 text-left shadow-sm transition hover:border-line-strong"
                            :aria-expanded="open"
                            @click="toggle"
                        >
                            <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-brand-100 text-brand-700 dark:bg-brand-900/50 dark:text-brand-300">
                                <Building2 class="size-4" />
                            </span>
                            <span class="min-w-0">
                                <span class="block max-w-[42vw] truncate text-[13px] font-semibold text-ink sm:max-w-none">
                                    {{ establishment.name }}
                                </span>
                                <span class="block text-[10px] font-medium uppercase tracking-wide text-muted">
                                    {{ establishment.code }} · {{ establishment.type_label }}
                                </span>
                            </span>
                            <ChevronDown class="size-4 shrink-0 text-muted" />
                        </button>
                    </template>

                    <template #content="{ close }">
                        <p class="px-2.5 pb-1.5 pt-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-muted">
                            Établissements accessibles
                        </p>
                        <button
                            v-for="option in establishments"
                            :key="option.id"
                            type="button"
                            class="flex w-full items-center gap-2 rounded-xl px-2.5 py-2 text-left text-sm transition hover:bg-muted-surface"
                            @click="switchEstablishment(option.id, close)"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium text-ink">{{ option.name }}</span>
                                <span class="block text-[11px] text-muted">{{ option.code }} · {{ option.type_label }}</span>
                            </span>
                            <span v-if="!option.is_active" class="text-[10px] font-semibold uppercase text-rose-500">Inactif</span>
                            <Check v-if="option.id === establishment.id" class="size-4 shrink-0 text-brand-600 dark:text-brand-400" />
                        </button>
                    </template>
                </AppDropdown>

                <div class="ml-auto flex items-center gap-2">
                    <AppBadge v-if="tenant" variant="brand" class="hidden sm:inline-flex" dot>
                        {{ tenant.plan_label }}
                    </AppBadge>

                    <ThemeToggle />

                    <AppDropdown v-if="auth" align="right" panel-class="w-64">
                        <template #trigger="{ toggle, open }">
                            <button
                                type="button"
                                class="grid size-10 place-items-center rounded-xl bg-brand-700 text-xs font-semibold text-white shadow-sm transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950"
                                :aria-expanded="open"
                                aria-label="Menu utilisateur"
                                @click="toggle"
                            >
                                {{ auth.user.initials }}
                            </button>
                        </template>

                        <template #content="{ close }">
                            <div class="px-3 py-2.5">
                                <p class="truncate text-sm font-semibold text-ink">{{ auth.user.name }}</p>
                                <p class="truncate text-xs text-muted">{{ auth.user.email }}</p>
                            </div>
                            <div class="my-1 h-px bg-line" />
                            <button
                                type="button"
                                class="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-sm text-muted transition hover:bg-muted-surface hover:text-ink"
                                @click="close(); logout()"
                            >
                                <LogOut class="size-4" />
                                Se déconnecter
                            </button>
                        </template>
                    </AppDropdown>
                </div>
            </header>

            <main id="main-content" class="mx-auto w-full max-w-[1440px] flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
                <slot />
            </main>

            <footer class="mx-auto flex w-full max-w-[1440px] flex-wrap items-center justify-between gap-2 px-4 pb-6 text-[11px] text-muted sm:px-6 lg:px-8">
                <p>Resto Manager · {{ displayCurrency }} · {{ displayTimezone }}</p>
                <p>Données isolées par entreprise · Audit actif</p>
            </footer>
        </div>
    </div>
</template>
