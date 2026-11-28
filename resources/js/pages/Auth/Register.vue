<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Globe } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppInput from '@/components/AppInput.vue';

defineProps<{
    googleEnabled: boolean;
    googleUrl: string;
}>();

const form = useForm({
    name: '',
    company_name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

function submit(): void {
    form.post('/register', {
        preserveScroll: true,
        onSuccess: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <div>
        <Head title="Créer un compte" />

        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">
            Inscription
        </p>
        <h1 class="mt-2 font-display text-[28px] font-semibold tracking-tight text-ink">
            Créez votre entreprise
        </h1>
        <p class="mt-2 text-sm leading-6 text-muted">
            Un compte propriétaire, une entreprise et un premier établissement sont créés immédiatement.
        </p>

        <form class="mt-8 space-y-4" @submit.prevent="submit">
            <AppInput
                v-model="form.name"
                label="Nom complet"
                autocomplete="name"
                required
                :error="form.errors.name"
                placeholder="Awa Koné"
            />

            <AppInput
                v-model="form.company_name"
                label="Nom de l’entreprise"
                autocomplete="organization"
                required
                :error="form.errors.company_name"
                placeholder="Le Baobab Restauration"
            />

            <AppInput
                v-model="form.email"
                label="Adresse e-mail"
                type="email"
                autocomplete="username"
                inputmode="email"
                required
                :error="form.errors.email"
                placeholder="vous@etablissement.com"
            />

            <AppInput
                v-model="form.password"
                label="Mot de passe"
                type="password"
                autocomplete="new-password"
                password-toggle
                hint="Au moins 8 caractères."
                required
                :error="form.errors.password"
            />

            <AppInput
                v-model="form.password_confirmation"
                label="Confirmer le mot de passe"
                type="password"
                autocomplete="new-password"
                password-toggle
                required
                :error="form.errors.password_confirmation"
            />

            <AppButton type="submit" block size="lg" :loading="form.processing">
                Créer mon compte
            </AppButton>
        </form>

        <a
            v-if="googleEnabled"
            :href="googleUrl"
            class="mt-4 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-line bg-raised text-sm font-semibold text-ink shadow-soft transition hover:bg-muted-surface"
        >
            <Globe class="size-4" />
            Continuer avec Google
        </a>

        <p class="mt-6 text-center text-sm text-muted">
            Vous avez déjà un compte ?
            <AppButton href="/login" variant="ghost" size="sm">Se connecter</AppButton>
        </p>
    </div>
</template>
