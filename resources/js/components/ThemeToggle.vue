<script setup lang="ts">
import { Moon, Sun } from '@lucide/vue';
import { useTheme } from '@/composables/useTheme';

const { isDark, toggle } = useTheme();
</script>

<template>
    <button
        type="button"
        class="grid size-10 place-items-center rounded-xl border border-line bg-raised text-muted shadow-sm transition hover:border-line-strong hover:text-ink"
        :aria-label="isDark ? 'Activer le thème clair' : 'Activer le thème sombre'"
        :title="isDark ? 'Thème clair' : 'Thème sombre'"
        @click="toggle"
    >
        <Sun v-if="isDark" class="size-[18px]" />
        <Moon v-else class="size-[18px]" />
    </button>
</template>
