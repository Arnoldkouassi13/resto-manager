<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { KeyRound, LockKeyhole, RefreshCw, ShieldCheck } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import PageHeader from '@/components/PageHeader.vue';

defineProps<{
    required: boolean;
    remaining: number;
    recoveryCodes: string[];
}>();

const verification = useForm({ code: '' });
const regeneration = useForm({ code: '', password: '' });
const deactivation = useForm({ code: '', password: '' });

function verify(): void {
    verification.post('/mfa/verify', { preserveScroll: true });
}

function regenerate(): void {
    regeneration.post('/mfa/recovery/regenerate', {
        preserveScroll: true,
        onSuccess: () => regeneration.reset(),
    });
}

function disable(): void {
    deactivation.post('/mfa/disable', { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Code de vérification" />

        <PageHeader
            eyebrow="Sécurité du compte"
            title="Vérification en deux étapes"
            :description="required
                ? 'Une vérification supplémentaire est obligatoire pour accéder aux opérations sensibles.'
                : 'Saisissez le code de votre application d’authentification ou un code de récupération inutilisé.'"
        />

        <AppCard title="Valider la connexion" tone="brand">
            <form class="max-w-md space-y-4" @submit.prevent="verify">
                <AppInput
                    v-model="verification.code"
                    label="Code TOTP ou code de récupération"
                    autocomplete="one-time-code"
                    inputmode="numeric"
                    maxlength="20"
                    placeholder="123456 ou ABCDE-12345"
                    required
                    :error="verification.errors.code"
                    hint="Les tirets sont facultatifs pour les codes de récupération."
                />
                <AppButton type="submit" block :loading="verification.processing">
                    <ShieldCheck class="size-4" />
                    Confirmer et continuer
                </AppButton>
            </form>
        </AppCard>

        <AppCard v-if="recoveryCodes.length > 0" title="Nouveaux codes de récupération" tone="warning">
            <p class="text-sm leading-6 text-muted">
                Chaque code ne fonctionne qu’une seule fois. Rangez-les dans un gestionnaire de mots de passe ou hors ligne.
            </p>
            <ul class="mt-4 grid gap-2 sm:grid-cols-2">
                <li v-for="code in recoveryCodes" :key="code" class="rounded-lg border border-line bg-raised px-3 py-2 font-mono text-sm font-semibold text-ink">
                    {{ code }}
                </li>
            </ul>
        </AppCard>

        <div class="grid gap-6 lg:grid-cols-2">
            <AppCard title="Régénérer les codes de récupération">
                <form class="space-y-4" @submit.prevent="regenerate">
                    <p class="text-sm leading-6 text-muted">
                        {{ remaining }} code(s) encore disponible(s). Un code TOTP actuel et le mot de passe sont requis ; la régénération invalide immédiatement tous les codes précédents.
                    </p>
                    <AppInput
                        v-model="regeneration.code"
                        label="Code TOTP actuel"
                        autocomplete="one-time-code"
                        inputmode="numeric"
                        maxlength="6"
                        required
                        :error="regeneration.errors.code"
                    />
                    <AppInput
                        v-model="regeneration.password"
                        label="Mot de passe"
                        type="password"
                        autocomplete="current-password"
                        password-toggle
                        required
                        :error="regeneration.errors.password"
                    />
                    <AppButton type="submit" variant="secondary" :loading="regeneration.processing">
                        <RefreshCw class="size-4" />
                        Régénérer les codes
                    </AppButton>
                </form>
            </AppCard>

            <AppCard title="Désactiver la vérification">
                <form class="space-y-4" @submit.prevent="disable">
                    <p class="text-sm leading-6 text-muted">
                        La désactivation supprime le secret TOTP et tous les codes de récupération. Votre mot de passe et un code valide sont nécessaires.
                    </p>
                    <AppInput
                        v-model="deactivation.code"
                        label="Code MFA actuel"
                        autocomplete="one-time-code"
                        maxlength="20"
                        required
                        :error="deactivation.errors.code"
                    />
                    <AppInput
                        v-model="deactivation.password"
                        label="Mot de passe"
                        type="password"
                        autocomplete="current-password"
                        password-toggle
                        required
                        :error="deactivation.errors.password"
                    />
                    <AppButton type="submit" variant="danger" :loading="deactivation.processing">
                        <LockKeyhole class="size-4" />
                        Désactiver
                    </AppButton>
                </form>
            </AppCard>
        </div>

        <p class="flex items-center gap-2 text-xs text-muted">
            <KeyRound class="size-4" />
            Aucun code n’est envoyé par e-mail, SMS ou notification : la vérification est entièrement locale à votre appareil.
        </p>
    </div>
</template>
