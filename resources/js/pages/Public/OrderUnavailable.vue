<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Clock3, UtensilsCrossed } from '@lucide/vue';
import AppCard from '@/components/AppCard.vue';

defineProps<{
    establishment: {
        name: string;
        city: string | null;
    };
    message: string;
}>();
</script>

<template>
    <Head :title="`Commande indisponible — ${establishment.name}`" />

    <div class="mx-auto max-w-xl">
        <AppCard padding="lg">
            <div class="flex flex-col items-center text-center">
                <span class="grid size-14 place-items-center rounded-2xl bg-amber-50 text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">
                    <Clock3 class="size-6" aria-hidden="true" />
                </span>
                <h1 class="mt-4 font-display text-xl font-semibold text-ink">Commande indisponible</h1>
                <p class="mt-2 text-sm leading-6 text-muted">{{ message }}</p>
                <p class="mt-4 inline-flex items-center gap-2 rounded-full border border-line px-3 py-1.5 text-xs font-medium text-ink">
                    <UtensilsCrossed class="size-3.5 text-brand-700" aria-hidden="true" />
                    {{ establishment.name }}<span v-if="establishment.city"> · {{ establishment.city }}</span>
                </p>
                <p class="mt-5 text-xs leading-5 text-muted">
                    Adressez-vous directement au personnel du restaurant pour commander.
                </p>
            </div>
        </AppCard>
    </div>
</template>
