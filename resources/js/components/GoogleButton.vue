<script setup lang="ts">
import { computed } from 'vue';
import GoogleLogo from '@/components/GoogleLogo.vue';
import { cn } from '@/lib/utils';

const props = withDefaults(
    defineProps<{
        href: string;
        enabled: boolean;
        compact?: boolean;
    }>(),
    {
        compact: false,
    },
);

const emit = defineEmits<{
    (event: 'click', payload: MouseEvent): void;
}>();

const classes = computed(() =>
    cn(
        'inline-flex w-full items-center justify-center gap-2.5 rounded-xl border border-line font-semibold shadow-soft transition',
        props.compact ? 'h-11 text-[14px]' : 'h-12 text-sm',
        props.enabled
            ? 'bg-raised text-ink hover:bg-muted-surface'
            : 'cursor-not-allowed bg-raised text-muted opacity-70',
    ),
);
</script>

<template>
    <div>
        <a
            v-if="enabled"
            :href="href"
            :class="classes"
            @click="emit('click', $event)"
        >
            <GoogleLogo class="size-5" />
            Continuer avec Google
        </a>

        <button
            v-else
            type="button"
            disabled
            aria-disabled="true"
            :class="classes"
        >
            <GoogleLogo class="size-5 opacity-70" />
            Continuer avec Google
        </button>

        <p v-if="!enabled" class="mt-2 text-center text-[11px] leading-5 text-muted">
            La connexion Google sera bientôt disponible. En attendant, utilisez votre adresse e-mail.
        </p>
    </div>
</template>
