<script setup lang="ts">
import { Boxes, ChartNoAxesCombined, ShieldCheck, WifiOff } from '@lucide/vue';
import BrandMark from '@/components/BrandMark.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';

const pillars = [
    {
        icon: ShieldCheck,
        title: 'Isolation stricte par entreprise',
        text: 'Chaque requête est filtrée côté serveur, avec des contraintes relationnelles en base.',
    },
    {
        icon: Boxes,
        title: 'Stock fiable, ventes protégées',
        text: 'Transactions atomiques, verrous et interdiction absolue du stock négatif.',
    },
    {
        icon: WifiOff,
        title: 'Caisse hors connexion',
        text: 'Les ventes locales restent provisoires jusqu’à la revérification serveur.',
    },
    {
        icon: ChartNoAxesCombined,
        title: 'Pilotage sans angle mort',
        text: 'Ventes, marges, pertes et trésorerie réunis dans une lecture unique.',
    },
];
</script>

<template>
    <div class="min-h-screen bg-surface lg:grid lg:grid-cols-[1.04fr_1fr]">
        <section class="relative hidden overflow-hidden bg-sidebar text-sidebar-ink lg:flex lg:flex-col lg:justify-between">
            <div class="absolute inset-0 bg-grid opacity-70" aria-hidden="true" />
            <div
                class="absolute -right-28 top-1/4 size-96 rounded-full bg-brand-500/10 blur-3xl"
                aria-hidden="true"
            />
            <div
                class="absolute -bottom-32 -left-20 size-96 rounded-full bg-accent-500/10 blur-3xl"
                aria-hidden="true"
            />

            <div class="relative z-10 p-10 xl:p-14">
                <div class="flex items-center gap-3">
                    <BrandMark size="lg" />
                    <div>
                        <p class="font-display text-xl font-semibold tracking-tight text-white">Resto Manager</p>
                        <p class="text-[10px] font-semibold uppercase tracking-[0.22em] text-sidebar-muted">
                            Restaurant OS · V1
                        </p>
                    </div>
                </div>

                <div class="mt-16 max-w-xl">
                    <p class="mb-4 inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/[0.06] px-3 py-1.5 text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-300">
                        <span class="size-1.5 rounded-full bg-brand-400" />
                        Conçu pour les métiers de la table
                    </p>
                    <h1 class="text-balance font-display text-4xl font-semibold leading-[1.12] tracking-tight text-white xl:text-[46px]">
                        La gestion de votre établissement, sans angle mort.
                    </h1>
                    <p class="mt-5 max-w-lg text-[15px] leading-7 text-sidebar-muted">
                        Restaurants, maquis, bars, lounges et fast-foods : une plateforme unique pour le stock,
                        la caisse, les équipes et la performance — avec des chiffres qui tiennent.
                    </p>
                </div>

                <div class="mt-12 grid max-w-xl gap-3 sm:grid-cols-2">
                    <div
                        v-for="pillar in pillars"
                        :key="pillar.title"
                        class="rounded-2xl border border-white/10 bg-white/[0.045] p-4 backdrop-blur-sm"
                    >
                        <component :is="pillar.icon" class="size-[18px] text-brand-300" />
                        <p class="mt-3 text-[13px] font-semibold text-white">{{ pillar.title }}</p>
                        <p class="mt-1 text-[12px] leading-5 text-sidebar-muted">{{ pillar.text }}</p>
                    </div>
                </div>
            </div>

            <div class="relative z-10 border-t border-white/10 px-10 py-5 text-[11px] text-sidebar-muted xl:px-14">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Devise XOF · Africa/Abidjan par défaut</span>
                    <span>Chiffres confirmés et opérations en attente clairement distingués</span>
                </div>
            </div>
        </section>

        <section class="relative flex min-h-screen flex-col">
            <div class="flex items-center justify-between px-5 py-5 sm:px-8 lg:px-10">
                <div class="flex items-center gap-2.5 lg:invisible">
                    <BrandMark size="sm" />
                    <span class="font-display text-sm font-semibold text-ink">Resto Manager</span>
                </div>
                <ThemeToggle />
            </div>

            <div class="flex flex-1 items-center justify-center px-5 pb-10 sm:px-8 lg:px-10">
                <div class="w-full max-w-[420px] animate-rise">
                    <slot />
                </div>
            </div>

            <footer class="px-5 pb-6 text-center text-[11px] text-muted sm:px-8">
                Accès sécurisé · Sessions chiffrées · Journalisation des opérations sensibles
            </footer>
        </section>
    </div>
</template>
