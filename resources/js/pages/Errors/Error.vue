<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, LayoutDashboard, LogIn } from '@lucide/vue';
import type { SharedPageProps } from '@/types';
import BrandMark from '@/components/BrandMark.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';

defineProps<{
    status: number;
    title: string;
    message: string;
}>();

const page = usePage<SharedPageProps>();
const authenticated = computed(() => page.props.auth !== null);
</script>

<template>
    <div class="relative flex min-h-screen flex-col bg-surface">
        <div class="absolute inset-0 bg-dots opacity-40" aria-hidden="true" />
        <header class="relative z-10 flex items-center justify-between px-5 py-5 sm:px-8">
            <Link href="/" class="flex items-center gap-3">
                <BrandMark size="sm" />
                <span class="font-display text-sm font-semibold text-ink">Resto Manager</span>
            </Link>
            <ThemeToggle />
        </header>

        <main class="relative z-10 flex flex-1 items-center justify-center px-5 pb-16">
            <div class="w-full max-w-md animate-rise text-center">
                <p class="font-display text-[64px] font-semibold leading-none tracking-tight text-brand-700/20 dark:text-brand-300/20">
                    {{ status }}
                </p>
                <h1 class="mt-3 font-display text-2xl font-semibold tracking-tight text-ink">{{ title }}</h1>
                <p class="mt-2 text-sm leading-6 text-muted">{{ message }}</p>

                <div class="mt-7 flex flex-wrap items-center justify-center gap-2">
                    <Link
                        v-if="authenticated"
                        href="/dashboard"
                        class="inline-flex h-11 items-center gap-2 rounded-xl bg-brand-700 px-4 text-sm font-semibold text-white shadow-soft transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950"
                    >
                        <LayoutDashboard class="size-4" />
                        Retour au tableau de bord
                    </Link>
                    <Link
                        v-else
                        href="/login"
                        class="inline-flex h-11 items-center gap-2 rounded-xl bg-brand-700 px-4 text-sm font-semibold text-white shadow-soft transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950"
                    >
                        <LogIn class="size-4" />
                        Se connecter
                    </Link>
                    <Link
                        href="/"
                        class="inline-flex h-11 items-center gap-2 rounded-xl border border-line bg-raised px-4 text-sm font-semibold text-ink shadow-sm transition hover:bg-muted-surface"
                    >
                        <ArrowLeft class="size-4" />
                        Accueil
                    </Link>
                </div>
            </div>
        </main>
    </div>
</template>
