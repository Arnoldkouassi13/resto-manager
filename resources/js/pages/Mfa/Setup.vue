<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import PageHeader from '@/components/PageHeader.vue';

interface Enrollment {
    secret: string;
    uri: string;
}

defineProps<{
    enrollment: Enrollment;
    required: boolean;
    recoveryCodes: string[];
}>();

const form = useForm({ code: '', password: '' });

function submit(): void {
    form.post('/mfa/enable', { preserveScroll: true });
}

async function copySecret(secret: string): Promise<void> {
    await navigator.clipboard?.writeText(secret);
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Vérification en deux étapes" />

        <PageHeader
            eyebrow="Sécurité du compte"
            title="Activer la vérification en deux étapes"
            :description="required
                ? 'Votre rôle nécessite cette protection : saisissez un code de votre application d’authentification pour l’activer.'
                : 'Cette protection est facultative mais recommandée pour tout compte disposant d’accès sensibles.'"
        />

        <div class="grid gap-6 lg:grid-cols-2">
            <AppCard title="1. Configurer l’application" tone="brand">
                <div class="space-y-4">
                    <p class="text-sm leading-6 text-muted">
                        Ajoutez manuellement ce secret dans Google Authenticator, Authy, 1Password ou une application compatible TOTP.
                    </p>
                    <div class="rounded-xl border border-line bg-raised px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Secret</p>
                        <code class="mt-1 block break-all font-mono text-sm font-semibold text-ink">{{ enrollment.secret }}</code>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <AppButton variant="secondary" size="sm" @click="copySecret(enrollment.secret)">
                            Copier le secret
                        </AppButton>
                    </div>
                    <div class="rounded-xl border border-line bg-raised px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-muted">Lien otpauth</p>
                        <code class="mt-1 block break-all font-mono text-xs leading-5 text-muted">{{ enrollment.uri }}</code>
                    </div>
                    <p class="text-xs leading-5 text-muted">
                        Le secret est chiffré côté serveur. Les codes affichés ici ne sont plus accessibles après la validation.
                    </p>
                </div>
            </AppCard>

            <AppCard title="2. Confirmer avec un code TOTP">
                <form class="space-y-4" @submit.prevent="submit">
                    <AppInput
                        v-model="form.code"
                        label="Code à six chiffres"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="6"
                        placeholder="123456"
                        required
                        :error="form.errors.code"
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
                    <p class="text-xs leading-5 text-muted">
                        Le mot de passe et un code TOTP sont requis pour activer la protection. Une fenêtre de tolérance d’une période de 30 secondes est acceptée avant et après l’heure locale du serveur.
                    </p>
                    <AppButton type="submit" block :loading="form.processing">
                        <ShieldCheck class="size-4" />
                        Activer la vérification
                    </AppButton>
                </form>
            </AppCard>
        </div>

        <AppCard v-if="recoveryCodes.length > 0" title="Codes de récupération" tone="warning">
            <p class="text-sm leading-6 text-muted">
                Conservez ces codes hors de portée : chacun permet une seule connexion si votre application TOTP est indisponible.
            </p>
            <ul class="mt-4 grid gap-2 sm:grid-cols-2">
                <li v-for="code in recoveryCodes" :key="code" class="rounded-lg border border-line bg-raised px-3 py-2 font-mono text-sm font-semibold text-ink">
                    {{ code }}
                </li>
            </ul>
        </AppCard>
    </div>
</template>
