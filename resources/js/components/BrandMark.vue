<script setup lang="ts">
withDefaults(defineProps<{ size?: 'sm' | 'md' | 'lg' }>(), { size: 'md' });

const sizes = {
    sm: 'size-9 rounded-xl',
    md: 'size-11 rounded-2xl',
    lg: 'size-14 rounded-2xl',
};
</script>

<template>
    <span
        class="inline-grid shrink-0 place-items-center bg-brand-700 text-brand-50 shadow-soft ring-1 ring-inset ring-white/15 dark:bg-brand-500 dark:text-brand-950"
        :class="sizes[size]"
        aria-hidden="true"
    >
        <svg viewBox="0 0 32 32" fill="none" class="size-[62%]">
            <path
                d="M9 6v7.5a3.5 3.5 0 0 0 7 0V6M12.5 13.5V26"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <path
                d="M23 6c-2.6 1.8-4 4.3-4 7.3 0 2.3 1.3 3.8 3.4 4.3L23 26"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <path
                d="M23 6v7.2"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
            />
        </svg>
    </span>
</template>
