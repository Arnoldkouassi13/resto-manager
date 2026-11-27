<script setup lang="ts">
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Menu, X } from '@lucide/vue';
import BrandMark from '@/components/BrandMark.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';

defineProps<{
    trialUrl: string;
    loginUrl: string;
}>();

const navigation = [
    { href: '#applications', label: 'Applications' },
    { href: '#fonctions', label: 'Fonctionnalités' },
    { href: '#local', label: 'Nos atouts' },
    { href: '#boutique', label: 'Boutique' },
    { href: '#tarifs', label: 'Tarifs' },
    { href: '#demarrage', label: 'Démarrage' },
];

const menuOpen = ref(false);
</script>

<template>
    <div class="min-h-screen bg-surface text-ink">
        <header class="sticky top-0 z-40 border-b border-line/80 bg-surface/90 backdrop-blur-md">
            <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-4 px-5 sm:px-8">
                <Link href="/" class="flex items-center gap-2.5" aria-label="Resto Manager — accueil">
                    <BrandMark size="sm" />
                    <span class="font-display text-[15px] font-semibold tracking-tight text-ink">Resto Manager</span>
                </Link>

                <nav class="hidden items-center gap-6 lg:flex" aria-label="Navigation principale">
                    <a
                        v-for="item in navigation"
                        :key="item.href"
                        :href="item.href"
                        class="text-[13px] font-medium text-muted transition hover:text-ink"
                    >
                        {{ item.label }}
                    </a>
                </nav>

                <div class="flex items-center gap-2">
                    <ThemeToggle />
                    <Link
                        :href="loginUrl"
                        class="hidden px-2 text-[13px] font-semibold text-ink transition hover:text-brand-700 sm:inline-flex dark:hover:text-brand-400"
                    >
                        Connexion
                    </Link>
                    <Link
                        :href="trialUrl"
                        class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-brand-700 px-3.5 text-[13px] font-semibold text-white shadow-soft transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950 dark:hover:bg-brand-400"
                    >
                        Essai gratuit
                        <ArrowRight class="size-3.5" />
                    </Link>
                    <button
                        type="button"
                        class="inline-grid size-9 place-items-center rounded-xl border border-line bg-raised text-ink lg:hidden"
                        :aria-expanded="menuOpen"
                        aria-label="Afficher le menu"
                        @click="menuOpen = !menuOpen"
                    >
                        <X v-if="menuOpen" class="size-4" />
                        <Menu v-else class="size-4" />
                    </button>
                </div>
            </div>

            <nav
                v-if="menuOpen"
                class="border-t border-line/80 bg-raised px-5 py-3 lg:hidden"
                aria-label="Navigation mobile"
            >
                <a
                    v-for="item in navigation"
                    :key="item.href"
                    :href="item.href"
                    class="block rounded-lg px-3 py-2 text-sm font-medium text-muted transition hover:bg-muted-surface hover:text-ink"
                    @click="menuOpen = false"
                >
                    {{ item.label }}
                </a>
                <Link
                    :href="loginUrl"
                    class="mt-2 block rounded-lg border-t border-line px-3 py-2 text-sm font-semibold text-ink"
                >
                    Se connecter
                </Link>
            </nav>
        </header>

        <slot />

        <footer class="border-t border-line/80 bg-raised">
            <div class="mx-auto max-w-7xl px-5 py-12 sm:px-8">
                <div class="flex flex-col gap-8 md:flex-row md:items-start md:justify-between">
                    <div class="max-w-sm">
                        <div class="flex items-center gap-2.5">
                            <BrandMark size="sm" />
                            <span class="font-display text-[15px] font-semibold tracking-tight text-ink">Resto Manager</span>
                        </div>
                        <p class="mt-4 text-sm leading-6 text-muted">
                            Ventes, stock, livraisons et trésorerie réunis dans une seule plateforme pour les
                            établissements de Côte d’Ivoire.
                        </p>
                    </div>

                    <div class="grid grid-cols-2 gap-x-10 gap-y-2 sm:grid-cols-3">
                        <a
                            v-for="item in navigation"
                            :key="item.href"
                            :href="item.href"
                            class="text-[13px] text-muted transition hover:text-ink"
                        >
                            {{ item.label }}
                        </a>
                    </div>
                </div>

                <div class="mt-10 flex flex-wrap items-center justify-between gap-3 border-t border-line/80 pt-6 text-[11px] text-muted">
                    <span>© 2026 Resto Manager</span>
                    <div class="flex flex-wrap items-center gap-4">
                        <Link :href="loginUrl" class="transition hover:text-ink">Connexion</Link>
                        <Link :href="trialUrl" class="transition hover:text-ink">Créer un compte</Link>
                        <span>En français · Montants en FCFA</span>
                    </div>
                </div>
            </div>
        </footer>
    </div>
</template>
