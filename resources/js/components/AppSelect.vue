<script setup lang="ts">
import { computed, useId } from 'vue';
import { ChevronDown } from '@lucide/vue';
import { cn } from '@/lib/utils';

const model = defineModel<string | number | null>();

type Option = { value: string | number; label: string; disabled?: boolean };

const props = withDefaults(
    defineProps<{
        label?: string;
        options: Option[];
        error?: string;
        hint?: string;
        id?: string;
        placeholder?: string;
        disabled?: boolean;
        required?: boolean;
    }>(),
    { required: false, disabled: false },
);

const generatedId = useId();
const selectId = computed(() => props.id ?? `select-${generatedId}`);
</script>

<template>
    <div>
        <label v-if="label" :for="selectId" class="mb-1.5 block text-[13px] font-semibold text-ink">
            {{ label }}
            <span v-if="required" class="text-rose-500" aria-hidden="true">*</span>
        </label>

        <div class="relative">
            <select
                :id="selectId"
                v-model="model"
                :disabled="disabled"
                :required="required"
                :aria-invalid="error ? 'true' : undefined"
                :class="
                    cn(
                        'h-11 w-full appearance-none rounded-xl border bg-raised px-3.5 pr-10 text-sm text-ink shadow-sm outline-none transition disabled:cursor-not-allowed disabled:opacity-60',
                        error
                            ? 'border-rose-400 focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10'
                            : 'border-line hover:border-line-strong focus:border-brand-500 focus:ring-4 focus:ring-brand-500/10',
                    )
                "
            >
                <option v-if="placeholder" value="" disabled>{{ placeholder }}</option>
                <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled ?? false">
                    {{ option.label }}
                </option>
            </select>

            <ChevronDown class="pointer-events-none absolute right-3.5 top-1/2 size-4 -translate-y-1/2 text-muted" />
        </div>

        <p v-if="error" class="mt-1.5 text-xs font-medium text-rose-600 dark:text-rose-400">{{ error }}</p>
        <p v-else-if="hint" class="mt-1.5 text-xs leading-5 text-muted">{{ hint }}</p>
    </div>
</template>
