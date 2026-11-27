<script setup lang="ts">
import { computed, type Component } from 'vue';
import { cn } from '@/lib/utils';

type Tone = 'brand' | 'accent' | 'info' | 'danger' | 'neutral';

const props = withDefaults(
    defineProps<{
        label: string;
        value: string | number;
        hint?: string;
        icon?: Component;
        tone?: Tone;
    }>(),
    { tone: 'brand' },
);

const tones: Record<Tone, string> = {
    brand: 'bg-brand-100 text-brand-800 dark:bg-brand-900/50 dark:text-brand-300',
    accent: 'bg-accent-100 text-accent-800 dark:bg-accent-900/40 dark:text-accent-300',
    info: 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-300',
    danger: 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300',
    neutral: 'bg-muted-surface text-muted',
};

const toneClass = computed(() => tones[props.tone]);
</script>

<template>
    <article
        class="group relative overflow-hidden rounded-2xl border border-line bg-raised p-5 shadow-soft transition-all duration-200 hover:-translate-y-0.5 hover:shadow-lift"
    >
        <div class="flex items-start justify-between gap-4">
            <p class="text-[13px] font-medium text-muted">{{ label }}</p>
            <span
                v-if="icon"
                :class="cn('grid size-9 place-items-center rounded-xl', toneClass)"
                aria-hidden="true"
            >
                <component :is="icon" class="size-[18px]" />
            </span>
        </div>

        <p class="mt-4 font-display text-3xl font-semibold tracking-tight text-ink">
            {{ value }}
        </p>

        <p v-if="hint" class="mt-1.5 text-xs leading-5 text-muted">{{ hint }}</p>

        <span
            class="pointer-events-none absolute -bottom-8 -right-8 size-24 rounded-full bg-brand-500/5 transition-transform duration-300 group-hover:scale-125 dark:bg-brand-400/5"
            aria-hidden="true"
        />
    </article>
</template>
