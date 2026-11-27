<script setup lang="ts">
withDefaults(
    defineProps<{
        title: string;
        description?: string;
        eyebrow?: string;
    }>(),
    {},
);
</script>

<template>
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <p v-if="eyebrow" class="mb-1.5 text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-700 dark:text-brand-400">
                {{ eyebrow }}
            </p>
            <h1 class="font-display text-2xl font-semibold tracking-tight text-ink sm:text-[28px]">
                {{ title }}
            </h1>
            <p v-if="description" class="mt-1.5 max-w-2xl text-sm leading-6 text-muted">
                {{ description }}
            </p>
        </div>

        <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
            <slot name="actions" />
        </div>
    </header>
</template>
