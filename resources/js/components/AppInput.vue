<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { Eye, EyeOff } from '@lucide/vue';
import { cn } from '@/lib/utils';

const model = defineModel<string | number | null>();

const props = withDefaults(
    defineProps<{
        label?: string;
        type?: string;
        error?: string;
        hint?: string;
        id?: string;
        placeholder?: string;
        autocomplete?: string;
        required?: boolean;
        disabled?: boolean;
        passwordToggle?: boolean;
        inputmode?: 'text' | 'numeric' | 'decimal' | 'email' | 'tel' | 'search';
    }>(),
    {
        type: 'text',
        required: false,
        disabled: false,
        passwordToggle: false,
    },
);

const generatedId = useId();
const inputId = computed(() => props.id ?? `field-${generatedId}`);
const reveal = ref(false);
const effectiveType = computed(() => {
    if (props.type !== 'password' || !props.passwordToggle) {
        return props.type;
    }

    return reveal.value ? 'text' : 'password';
});

const describedBy = computed(() => {
    if (props.error) {
        return `${inputId.value}-error`;
    }

    if (props.hint) {
        return `${inputId.value}-hint`;
    }

    return undefined;
});
</script>

<template>
    <div>
        <label v-if="label" :for="inputId" class="mb-1.5 block text-[13px] font-semibold text-ink">
            {{ label }}
            <span v-if="required" class="text-rose-500" aria-hidden="true">*</span>
        </label>

        <div class="relative">
            <div v-if="$slots.leading" class="pointer-events-none absolute inset-y-0 left-0 grid w-10 place-items-center text-muted">
                <slot name="leading" />
            </div>

            <input
                :id="inputId"
                v-model="model"
                :type="effectiveType"
                :placeholder="placeholder"
                :autocomplete="autocomplete"
                :required="required"
                :disabled="disabled"
                :inputmode="inputmode"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="describedBy"
                :class="
                    cn(
                        'h-11 w-full rounded-xl border bg-raised px-3.5 text-sm text-ink shadow-sm outline-none transition placeholder:text-muted/70 disabled:cursor-not-allowed disabled:opacity-60',
                        $slots.leading && 'pl-10',
                        passwordToggle && 'pr-11',
                        error
                            ? 'border-rose-400 focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10'
                            : 'border-line hover:border-line-strong focus:border-brand-500 focus:ring-4 focus:ring-brand-500/10',
                    )
                "
            >

            <button
                v-if="passwordToggle && type === 'password'"
                type="button"
                class="absolute inset-y-0 right-0 grid w-11 place-items-center rounded-r-xl text-muted transition hover:text-ink"
                :aria-label="reveal ? 'Masquer le mot de passe' : 'Afficher le mot de passe'"
                @click="reveal = !reveal"
            >
                <EyeOff v-if="reveal" class="size-[18px]" />
                <Eye v-else class="size-[18px]" />
            </button>
        </div>

        <p v-if="error" :id="`${inputId}-error`" class="mt-1.5 text-xs font-medium text-rose-600 dark:text-rose-400">
            {{ error }}
        </p>
        <p v-else-if="hint" :id="`${inputId}-hint`" class="mt-1.5 text-xs leading-5 text-muted">
            {{ hint }}
        </p>
    </div>
</template>
