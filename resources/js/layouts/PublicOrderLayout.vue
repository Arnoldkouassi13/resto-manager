<script setup lang="ts">
import BrandMark from '@/components/BrandMark.vue';

const year = new Date().getFullYear();
</script>

<template>
    <div class="flex min-h-screen flex-col bg-surface text-ink">
        <header class="border-b border-line/80 bg-raised/90 backdrop-blur">
            <div class="mx-auto flex w-full max-w-5xl items-center gap-3 px-4 py-3 sm:px-6">
                <BrandMark size="sm" />
                <div class="min-w-0">
                    <p class="truncate font-display text-sm font-semibold">Commande client</p>
                    <p class="text-[11px] text-muted">Resto Manager</p>
                </div>
                <span class="ml-auto inline-flex items-center gap-1.5 rounded-full border border-line px-2.5 py-1 text-[11px] font-medium text-muted">
                    <span class="size-1.5 rounded-full bg-emerald-500" aria-hidden="true" />
                    Menu à jour
                </span>
            </div>
        </header>

        <main class="mx-auto w-full max-w-5xl flex-1 px-4 py-6 sm:px-6 sm:py-8">
            <slot />
        </main>

        <footer class="border-t border-line/80 px-4 py-5 text-center text-[11px] leading-5 text-muted sm:px-6">
            <p>Commande transmise au restaurant puis confirmée par le personnel.</p>
            <p class="mt-1">Resto Manager · {{ year }}</p>
        </footer>
    </div>
</template>
