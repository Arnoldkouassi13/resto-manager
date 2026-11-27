<script setup lang="ts">
import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { AlertCircle, CheckCircle2, Info, X } from '@lucide/vue';
import type { SharedPageProps } from '@/types';

type ToastKind = 'success' | 'error' | 'info';

interface Toast {
    id: number;
    kind: ToastKind;
    message: string;
}

const page = usePage<SharedPageProps>();
const toasts = ref<Toast[]>([]);
let sequence = 0;

const styles: Record<ToastKind, string> = {
    success: 'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-900/60 dark:bg-emerald-950/90 dark:text-emerald-100',
    error: 'border-rose-200 bg-rose-50 text-rose-950 dark:border-rose-900/60 dark:bg-rose-950/90 dark:text-rose-100',
    info: 'border-sky-200 bg-sky-50 text-sky-950 dark:border-sky-900/60 dark:bg-sky-950/90 dark:text-sky-100',
};

const icons = {
    success: CheckCircle2,
    error: AlertCircle,
    info: Info,
};

function push(kind: ToastKind, message: string | null | undefined): void {
    if (!message) {
        return;
    }

    const id = ++sequence;
    toasts.value.push({ id, kind, message });

    window.setTimeout(() => dismiss(id), 5200);
}

function dismiss(id: number): void {
    toasts.value = toasts.value.filter((toast) => toast.id !== id);
}

watch(
    () => page.props.flash,
    (flash) => {
        push('success', flash?.success);
        push('error', flash?.error);
        push('info', flash?.info);
    },
    { immediate: true, deep: true },
);
</script>

<template>
    <div
        class="pointer-events-none fixed inset-x-3 top-3 z-[100] flex flex-col items-end gap-2 sm:inset-x-auto sm:right-4 sm:top-4"
        aria-live="polite"
        aria-atomic="false"
    >
        <TransitionGroup
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="translate-y-1 opacity-0"
            enter-to-class="translate-y-0 opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="translate-y-0 opacity-100"
            leave-to-class="translate-y-1 opacity-0"
        >
            <div
                v-for="toast in toasts"
                :key="toast.id"
                class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border px-4 py-3 shadow-lift"
                :class="styles[toast.kind]"
                role="status"
            >
                <component :is="icons[toast.kind]" class="mt-0.5 size-[18px] shrink-0" />
                <p class="min-w-0 flex-1 text-sm leading-5">{{ toast.message }}</p>
                <button
                    type="button"
                    class="shrink-0 rounded-md p-0.5 opacity-60 transition hover:opacity-100"
                    aria-label="Fermer la notification"
                    @click="dismiss(toast.id)"
                >
                    <X class="size-4" />
                </button>
            </div>
        </TransitionGroup>
    </div>
</template>
