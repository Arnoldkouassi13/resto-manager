<script setup lang="ts">
import type { Component } from 'vue';

withDefaults(
    defineProps<{
        icon?: Component;
        title: string;
        description?: string;
    }>(),
    {},
);
</script>

<template>
    <div class="flex flex-col items-center justify-center px-6 py-14 text-center">
        <div
            v-if="icon"
            class="mb-4 grid size-12 place-items-center rounded-2xl border border-line bg-muted-surface text-muted"
        >
            <component :is="icon" class="size-5" />
        </div>
        <h3 class="font-display text-base font-semibold text-ink">{{ title }}</h3>
        <p v-if="description" class="mt-1.5 max-w-sm text-sm leading-6 text-muted">{{ description }}</p>
        <div v-if="$slots.action" class="mt-5">
            <slot name="action" />
        </div>
    </div>
</template>
