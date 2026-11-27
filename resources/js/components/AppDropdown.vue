<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { cn } from '@/lib/utils';

withDefaults(
    defineProps<{
        align?: 'left' | 'right';
        panelClass?: string;
    }>(),
    { align: 'right' },
);

const open = ref(false);
const root = ref<HTMLElement | null>(null);

function toggle(): void {
    open.value = !open.value;
}

function close(): void {
    open.value = false;
}

function onDocumentClick(event: MouseEvent): void {
    if (!root.value?.contains(event.target as Node)) {
        close();
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        close();
    }
}

onMounted(() => {
    document.addEventListener('click', onDocumentClick);
    document.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <div ref="root" class="relative">
        <slot name="trigger" :open="open" :toggle="toggle" />

        <Transition
            enter-active-class="transition duration-150 ease-out"
            enter-from-class="translate-y-1 opacity-0"
            enter-to-class="translate-y-0 opacity-100"
            leave-active-class="transition duration-100 ease-in"
            leave-from-class="translate-y-0 opacity-100"
            leave-to-class="translate-y-1 opacity-0"
        >
            <div
                v-if="open"
                :class="
                    cn(
                        'absolute z-50 mt-2 min-w-56 overflow-hidden rounded-2xl border border-line bg-raised p-1.5 shadow-lift',
                        align === 'right' ? 'right-0' : 'left-0',
                        panelClass,
                    )
                "
                role="menu"
            >
                <slot name="content" :close="close" />
            </div>
        </Transition>
    </div>
</template>
