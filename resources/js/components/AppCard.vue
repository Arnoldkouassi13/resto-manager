<script setup lang="ts">
import { cn } from '@/lib/utils';

withDefaults(
    defineProps<{
        title?: string;
        description?: string;
        padding?: 'none' | 'sm' | 'md' | 'lg';
        tone?: 'default' | 'brand' | 'warning';
    }>(),
    { padding: 'md', tone: 'default' },
);

const paddings = {
    none: '',
    sm: 'p-4',
    md: 'p-5 sm:p-6',
    lg: 'p-6 sm:p-8',
};

const tones = {
    default: 'border-line bg-raised',
    brand: 'border-brand-200/70 bg-brand-50/60 dark:border-brand-900/60 dark:bg-brand-950/20',
    warning: 'border-amber-200/80 bg-amber-50/70 dark:border-amber-900/60 dark:bg-amber-950/20',
};
</script>

<template>
    <section
        :class="
            cn(
                'rounded-2xl border shadow-soft transition-colors',
                tones[tone],
            )
        "
    >
        <header
            v-if="title || $slots.header || $slots.actions"
            class="flex flex-wrap items-start justify-between gap-3 border-b border-line/80 px-5 py-4 sm:px-6"
        >
            <slot name="header">
                <div>
                    <h2 v-if="title" class="font-display text-[15px] font-semibold tracking-tight text-ink">
                        {{ title }}
                    </h2>
                    <p v-if="description" class="mt-1 text-sm leading-6 text-muted">
                        {{ description }}
                    </p>
                </div>
            </slot>
            <div v-if="$slots.actions" class="flex shrink-0 items-center gap-2">
                <slot name="actions" />
            </div>
        </header>

        <div :class="paddings[padding]">
            <slot />
        </div>

        <footer v-if="$slots.footer" class="border-t border-line/80 px-5 py-3.5 sm:px-6">
            <slot name="footer" />
        </footer>
    </section>
</template>
