<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Globe } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppInput from '@/components/AppInput.vue';

interface DemoAccount {
    name: string;
    email: string;
    role: string;
    password: string;
}

defineProps<{
    demoAccounts: DemoAccount[];
    canResetPassword: boolean;
    googleEnabled: boolean;
    googleUrl: string;
}>();

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

function submit(): void {
    form.post('/login', {
        preserveScroll: true,
    });
}

function fill(account: DemoAccount): void {
    form.email = account.email;
    form.password = account.password;
    form.clearErrors();
}
</script>

<template>
    <div>
        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">
            Connexion
        </p>
        <h1 class="mt-2 font-display text-[28px] font-semibold tracking-tight text-ink">
            Accéder à votre espace
        </h1>
        <p class="mt-2 text-sm leading-6 text-muted">
            Identifiez-vous pour ouvrir l’entreprise et l’établissement qui vous sont affectés.
        </p>

        <form class="mt-8 space-y-4" @submit.prevent="submit">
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
                autocomplete="current-password"
                password-toggle
                required
                :error="form.errors.password"
            />

            <label class="flex items-center gap-2 text-sm text-muted">
                <input
                    v-model="form.remember"
                    type="checkbox"
                    class="size-4 rounded border-line text-brand-700 focus:ring-brand-500"
                >
                Garder la session sur cet appareil
            </label>

            <AppButton type="submit" block size="lg" :loading="form.processing">
                Se connecter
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

        <div class="mt-4">
            <AppButton href="/register" variant="secondary" block size="lg">
                S’inscrire
            </AppButton>
            <p class="mt-3 text-center text-xs leading-5 text-muted">
                Créez votre entreprise et devenez propriétaire de votre espace.
            </p>
        </div>

        <section v-if="demoAccounts.length > 0" class="mt-8 rounded-2xl border border-line bg-muted-surface/70 p-4">
            <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-muted">
                Comptes de démonstration locaux
            </p>
            <ul class="mt-3 space-y-2">
                <li v-for="account in demoAccounts" :key="account.email">
                    <button
                        type="button"
                        class="flex w-full items-center justify-between gap-3 rounded-xl border border-line bg-raised px-3 py-2.5 text-left transition hover:border-line-strong"
                        @click="fill(account)"
                    >
                        <span>
                            <span class="block text-sm font-semibold text-ink">{{ account.name }}</span>
                            <span class="block text-xs text-muted">{{ account.role }} · {{ account.email }}</span>
                        </span>
                        <span class="text-[11px] font-semibold uppercase tracking-wide text-brand-700 dark:text-brand-400">
                            Remplir
                        </span>
                    </button>
                </li>
            </ul>
        </section>
    </div>
</template>
