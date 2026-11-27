<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { cn } from '@/lib/utils';

type Variant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'accent';
type Size = 'sm' | 'md' | 'lg';

const props = withDefaults(
    defineProps<{
        variant?: Variant;
        size?: Size;
        type?: 'button' | 'submit' | 'reset';
        href?: string;
        method?: 'get' | 'post' | 'put' | 'patch' | 'delete';
        loading?: boolean;
        disabled?: boolean;
        block?: boolean;
        ariaLabel?: string;
    }>(),
    {
        variant: 'primary',
        size: 'md',
        type: 'button',
        method: 'get',
        loading: false,
        disabled: false,
        block: false,
    },
);

const variants: Record<Variant, string> = {
    primary:
        'bg-brand-700 text-white shadow-soft hover:bg-brand-800 active:bg-brand-900 dark:bg-brand-500 dark:text-brand-950 dark:hover:bg-brand-400',
    secondary:
        'border border-line bg-raised text-ink shadow-soft hover:bg-muted-surface',
    ghost: 'text-muted hover:bg-muted-surface hover:text-ink',
    danger: 'bg-rose-600 text-white shadow-soft hover:bg-rose-700 active:bg-rose-800',
    accent: 'bg-accent-400 text-accent-950 shadow-soft hover:bg-accent-300',
};

const sizes: Record<Size, string> = {
    sm: 'h-9 gap-1.5 rounded-lg px-3 text-sm',
    md: 'h-11 gap-2 rounded-xl px-4 text-sm',
    lg: 'h-12 gap-2 rounded-xl px-5 text-[15px]',
};

const classes = computed(() =>
    cn(
        'inline-flex select-none items-center justify-center font-semibold transition-all duration-150 disabled:pointer-events-none disabled:opacity-50',
        variants[props.variant],
        sizes[props.size],
        props.block && 'w-full',
    ),
);
</script>

<template>
    <Link
        v-if="href"
        :href="href"
        :method="method"
        as="button"
        :class="classes"
        :aria-label="ariaLabel"
        :disabled="disabled || loading"
        preserve-scroll
    >
        <LoaderCircle v-if="loading" class="size-4 animate-spin" />
        <slot v-else name="icon" />
        <slot />
    </Link>

    <button
        v-else
        :type="type"
        :class="classes"
        :disabled="disabled || loading"
        :aria-label="ariaLabel"
        :aria-busy="loading || undefined"
    >
        <LoaderCircle v-if="loading" class="size-4 animate-spin" />
        <slot v-else name="icon" />
        <slot />
    </button>
</template>
