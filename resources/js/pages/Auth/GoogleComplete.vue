<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AppButton from '@/components/AppButton.vue';
import AppInput from '@/components/AppInput.vue';

const props = defineProps<{
    email: string;
    name: string;
}>();

const form = useForm({
    name: props.name,
    company_name: '',
});

function submit(): void {
    form.post('/auth/google/complete', { preserveScroll: true });
}
</script>

<template>
    <div>
        <Head title="Finaliser avec Google" />

        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">
            Connexion Google
        </p>
        <h1 class="mt-2 font-display text-[28px] font-semibold tracking-tight text-ink">
            Un dernier détail
        </h1>
        <p class="mt-2 text-sm leading-6 text-muted">
            Votre adresse <span class="font-semibold text-ink">{{ props.email }}</span> est confirmée.
            Indiquez le nom de votre entreprise pour créer votre espace.
        </p>

        <form class="mt-8 space-y-4" @submit.prevent="submit">
            <AppInput v-model="form.name" label="Votre nom complet" autocomplete="name" required :error="form.errors.name" />
            <AppInput
                v-model="form.company_name"
                label="Nom de l’entreprise"
                autocomplete="organization"
                required
                :error="form.errors.company_name"
                placeholder="Le Baobab Restauration"
            />

            <AppButton type="submit" block size="lg" :loading="form.processing">
                Créer mon espace
            </AppButton>
        </form>
    </div>
</template>
