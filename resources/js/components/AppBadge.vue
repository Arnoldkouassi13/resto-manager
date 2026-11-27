<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '@/lib/utils';

type Variant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

const props = withDefaults(
    defineProps<{
        variant?: Variant;
        dot?: boolean;
    }>(),
    { variant: 'neutral', dot: false },
);

const variants: Record<Variant, string> = {
    neutral: 'border-line bg-muted-surface text-muted',
    success:
        'border-brand-200 bg-brand-50 text-brand-800 dark:border-brand-900/60 dark:bg-brand-950/40 dark:text-brand-300',
    warning:
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-300',
    danger:
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300',
    info: 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-300',
    brand:
        'border-brand-200 bg-brand-50 text-brand-800 dark:border-brand-800 dark:bg-brand-950/50 dark:text-brand-300',
};

const dotColors: Record<Variant, string> = {
    neutral: 'bg-muted',
    success: 'bg-brand-500',
    warning: 'bg-amber-500',
    danger: 'bg-rose-500',
    info: 'bg-sky-500',
    brand: 'bg-brand-500',
};

const classes = computed(() =>
    cn(
        'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-semibold leading-none tracking-wide',
        variants[props.variant],
    ),
);
</script>

<template>
    <span :class="classes">
        <span v-if="dot" class="size-1.5 rounded-full" :class="dotColors[variant]" aria-hidden="true" />
        <slot />
    </span>
</template>
