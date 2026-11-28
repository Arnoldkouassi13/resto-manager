<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { ArrowRight, Globe, Plus, ShieldCheck, Sparkles, Trash2 } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import {
    clearTrialDraft,
    getTrialDraft,
    saveTrialDraft,
    type TrialDraft,
    type TrialDraftProduct,
} from '@/offline/database';

type Option = { value: string; label: string };

const props = defineProps<{
    trialUrl: string;
    loginUrl: string;
    registerUrl: string;
    prepareUrl: string;
    googleUrl: string;
    googleEnabled: boolean;
    units: Option[];
    currencies: Option[];
    timezones: Option[];
    defaultCurrency: string;
    defaultTimezone: string;
}>();

interface DraftState {
    company_name: string;
    owner_name: string;
    email: string;
    currency_code: string;
    timezone: string;
    locale: string;
    products: TrialDraftProduct[];
    settings: Record<string, string | boolean>;
}

const draft = ref<DraftState>({
    company_name: '',
    owner_name: '',
    email: '',
    currency_code: props.defaultCurrency,
    timezone: props.defaultTimezone,
    locale: 'fr',
    products: [],
    settings: {
        auto_print_kitchen: false,
        auto_print_bar: false,
        auto_print_receipt: true,
        printer_paper_size: '80mm',
    },
});

const loaded = ref(false);
const savedAt = ref<string | null>(null);
const step = ref(1);
const showAccountModal = ref(false);
const googlePreparing = ref(false);

const account = useForm({
    name: '',
    company_name: '',
    email: '',
    password: '',
    password_confirmation: '',
    draft: null as unknown as Record<string, string>,
});

const paperSize = computed({
    get: () => String(draft.value.settings.printer_paper_size ?? '80mm'),
    set: (value: string | number | null) => {
        draft.value.settings.printer_paper_size = String(value ?? '80mm');
    },
});

const steps = [
    { number: 1, label: 'Entreprise', hint: 'Le nom et la devise' },
    { number: 2, label: 'Produits', hint: 'Vos premiers articles' },
    { number: 3, label: 'Paramètres', hint: 'Les réglages utiles' },
];

const productCount = computed(() => draft.value.products.length);
const companyLabel = computed(() => draft.value.company_name.trim() || 'Votre entreprise');

function emptyProduct(): TrialDraftProduct {
    return {
        client_id: crypto.randomUUID(),
        name: '',
        price_minor: 0,
        unit_code: props.units[0]?.value ?? 'PC',
        is_service: false,
        track_stock: true,
    };
}

function payload(): TrialDraft {
    return {
        key: 'current',
        ...draft.value,
        products: draft.value.products.map((product) => ({
            ...product,
            name: product.name.trim(),
            price_minor: Math.max(0, Number(product.price_minor) || 0),
        })),
        updated_at: new Date().toISOString(),
    };
}

function persistDraft(): void {
    if (!loaded.value) {
        return;
    }

    void saveTrialDraft(payload()).then(() => {
        savedAt.value = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit' }).format(new Date());
    }).catch(() => {
        savedAt.value = null;
    });
}

let saveTimer: number | undefined;

watch(draft, () => {
    window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(persistDraft, 250);
}, { deep: true });

onMounted(() => {
    void getTrialDraft().then((stored) => {
        if (stored) {
            draft.value = {
                company_name: stored.company_name ?? '',
                owner_name: stored.owner_name ?? '',
                email: stored.email ?? '',
                currency_code: stored.currency_code || props.defaultCurrency,
                timezone: stored.timezone || props.defaultTimezone,
                locale: stored.locale || 'fr',
                products: Array.isArray(stored.products) ? stored.products : [],
                settings: { ...draft.value.settings, ...stored.settings },
            };
        }

        loaded.value = true;
    }).catch(() => {
        loaded.value = true;
    });
});

function addProduct(): void {
    draft.value.products.push(emptyProduct());
}

function removeProduct(index: number): void {
    draft.value.products.splice(index, 1);
}

function openAccountModal(): void {
    if (draft.value.company_name.trim() === '') {
        step.value = 1;
        return;
    }

    account.name = draft.value.owner_name;
    account.company_name = draft.value.company_name;
    account.email = draft.value.email;
    account.draft = payload() as unknown as Record<string, string>;
    showAccountModal.value = true;
}

function submitAccount(): void {
    account.draft = payload() as unknown as Record<string, string>;
    account.post(props.registerUrl, {
        preserveScroll: true,
        onSuccess: () => {
            showAccountModal.value = false;
            void clearTrialDraft();
        },
    });
}

function startGoogle(): void {
    googlePreparing.value = true;
    showAccountModal.value = false;
    router.post(props.prepareUrl, { draft: payload() as unknown as Record<string, string> }, {
        preserveScroll: true,
        onSuccess: () => window.location.assign(props.googleUrl),
        onError: () => {
            googlePreparing.value = false;
        },
        onFinish: () => {
            googlePreparing.value = false;
        },
    });
}

function restart(): void {
    draft.value = {
        company_name: '',
        owner_name: '',
        email: '',
        currency_code: props.defaultCurrency,
        timezone: props.defaultTimezone,
        locale: 'fr',
        products: [],
        settings: {
            auto_print_kitchen: false,
            auto_print_bar: false,
            auto_print_receipt: true,
            printer_paper_size: '80mm',
        },
    };
    step.value = 1;
    void clearTrialDraft();
}
</script>

<template>
    <div>
        <Head title="Essayer Resto Manager" />

        <main class="bg-surface">
            <section class="relative overflow-hidden border-b border-line/80 bg-sidebar text-sidebar-ink">
                <div class="absolute inset-0 bg-grid opacity-60" aria-hidden="true" />
                <div class="relative mx-auto max-w-7xl px-5 py-12 sm:px-8 lg:py-16">
                    <div class="flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                        <div class="max-w-2xl animate-rise">
                            <p class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/[0.06] px-3 py-1.5 text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-300">
                                <Sparkles class="size-3.5" />
                                Essai sans inscription
                            </p>
                            <h1 class="mt-5 text-balance font-display text-3xl font-semibold tracking-tight text-white sm:text-4xl">
                                Configurez votre espace, <em class="not-italic text-brand-300">avant même de créer un compte</em>.
                            </h1>
                            <p class="mt-4 text-sm leading-7 text-sidebar-muted">
                                Votre travail reste dans ce navigateur. Le compte ne vous est demandé qu’au moment d’enregistrer.
                            </p>
                        </div>

                        <div class="animate-fade rounded-2xl border border-white/15 bg-white/[0.06] p-5 backdrop-blur-sm">
                            <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-300">Votre brouillon</p>
                            <p class="mt-2 font-display text-lg font-semibold text-white">{{ companyLabel }}</p>
                            <p class="mt-1 text-[13px] text-sidebar-muted">
                                {{ productCount }} produit{{ productCount > 1 ? 's' : '' }} ·
                                {{ savedAt ? `enregistré à ${savedAt}` : 'enregistrement local' }}
                            </p>
                            <div class="mt-4 flex items-center gap-2 text-[12px] text-brand-300">
                                <ShieldCheck class="size-4" />
                                Aucune donnée envoyée à ce stade
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="mx-auto max-w-6xl px-5 py-10 sm:px-8 lg:py-14">
                <div class="grid gap-3 sm:grid-cols-3">
                    <button
                        v-for="item in steps"
                        :key="item.number"
                        type="button"
                        class="flex items-center gap-3 rounded-xl border p-4 text-left transition"
                        :class="step === item.number
                            ? 'border-brand-500 bg-brand-50/70 dark:bg-brand-950/20'
                            : 'border-line bg-raised hover:border-line-strong'"
                        @click="step = item.number"
                    >
                        <span
                            class="grid size-8 shrink-0 place-items-center rounded-lg font-display text-sm font-semibold"
                            :class="step === item.number ? 'bg-brand-700 text-white' : 'bg-muted-surface text-muted'"
                        >
                            {{ item.number }}
                        </span>
                        <span>
                            <span class="block text-[13px] font-semibold text-ink">{{ item.label }}</span>
                            <span class="block text-[11px] text-muted">{{ item.hint }}</span>
                        </span>
                    </button>
                </div>

                <div class="mt-6 rounded-2xl border border-line bg-surface p-5 shadow-soft sm:p-7">
                    <div v-if="step === 1" class="animate-fade">
                        <h2 class="font-display text-xl font-semibold text-ink">Votre entreprise</h2>
                        <p class="mt-1 text-[13px] text-muted">Ces informations seront reprises lors de la création du compte.</p>

                        <div class="mt-6 grid gap-4 sm:grid-cols-2">
                            <AppInput v-model="draft.company_name" label="Nom de l’entreprise" required placeholder="Le Baobab Restauration" />
                            <AppInput v-model="draft.owner_name" label="Votre nom complet" placeholder="Awa Koné" />
                            <AppInput v-model="draft.email" label="Adresse e-mail" type="email" inputmode="email" placeholder="vous@etablissement.com" />
                            <AppSelect v-model="draft.currency_code" label="Devise" :options="currencies" />
                            <AppSelect v-model="draft.timezone" label="Fuseau horaire" :options="timezones" />
                            <AppSelect
                                v-model="draft.locale"
                                label="Langue"
                                :options="[{ value: 'fr', label: 'Français' }, { value: 'en', label: 'English' }]"
                            />
                        </div>
                    </div>

                    <div v-else-if="step === 2" class="animate-fade">
                        <div class="flex flex-wrap items-end justify-between gap-4">
                            <div>
                                <h2 class="font-display text-xl font-semibold text-ink">Vos premiers produits</h2>
                                <p class="mt-1 text-[13px] text-muted">Ajoutez quelques articles pour voir la caisse se remplir.</p>
                            </div>
                            <AppButton variant="secondary" @click="addProduct">
                                <Plus class="size-4" />
                                Ajouter un produit
                            </AppButton>
                        </div>

                        <div v-if="draft.products.length === 0" class="mt-6 rounded-xl border border-dashed border-line-strong bg-muted-surface/40 p-8 text-center">
                            <p class="text-sm font-semibold text-ink">Aucun produit pour le moment</p>
                            <p class="mt-1 text-[13px] text-muted">Vous pouvez passer cette étape et ajouter vos produits plus tard.</p>
                            <AppButton class="mt-4" variant="secondary" @click="addProduct">Ajouter un produit</AppButton>
                        </div>

                        <div v-else class="mt-6 space-y-3">
                            <div
                                v-for="(product, index) in draft.products"
                                :key="product.client_id"
                                class="grid gap-3 rounded-xl border border-line bg-raised p-4 sm:grid-cols-[1.5fr_0.8fr_0.8fr_auto] sm:items-end"
                            >
                                <AppInput v-model="product.name" :label="`Produit ${index + 1}`" placeholder="Ex. Attiéké poisson" />
                                <AppInput v-model="product.price_minor" label="Prix (FCFA)" type="number" inputmode="numeric" />
                                <AppSelect v-model="product.unit_code" label="Unité" :options="units" />
                                <button
                                    type="button"
                                    class="mb-0.5 inline-grid size-11 place-items-center rounded-xl border border-line text-muted transition hover:border-rose-300 hover:text-rose-600"
                                    :aria-label="`Supprimer le produit ${index + 1}`"
                                    @click="removeProduct(index)"
                                >
                                    <Trash2 class="size-4" />
                                </button>
                                <label class="flex items-center gap-2 text-[12px] text-muted sm:col-span-3">
                                    <input v-model="product.is_service" type="checkbox" class="size-4 rounded border-line" />
                                    C’est un service (aucun stock suivi)
                                </label>
                            </div>
                        </div>
                    </div>

                    <div v-else class="animate-fade">
                        <h2 class="font-display text-xl font-semibold text-ink">Quelques réglages</h2>
                        <p class="mt-1 text-[13px] text-muted">Vous pourrez toujours les modifier depuis les paramètres.</p>

                        <div class="mt-6 grid gap-4 sm:grid-cols-2">
                            <label class="flex items-start gap-3 rounded-xl border border-line bg-raised p-4">
                                <input v-model="draft.settings.auto_print_receipt" type="checkbox" class="mt-0.5 size-4 rounded border-line" />
                                <span>
                                    <span class="block text-[13px] font-semibold text-ink">Ticket de caisse automatique</span>
                                    <span class="mt-0.5 block text-[12px] leading-5 text-muted">Imprimer après chaque vente validée.</span>
                                </span>
                            </label>
                            <label class="flex items-start gap-3 rounded-xl border border-line bg-raised p-4">
                                <input v-model="draft.settings.auto_print_kitchen" type="checkbox" class="mt-0.5 size-4 rounded border-line" />
                                <span>
                                    <span class="block text-[13px] font-semibold text-ink">Bon de cuisine automatique</span>
                                    <span class="mt-0.5 block text-[12px] leading-5 text-muted">Dès qu’une commande est envoyée.</span>
                                </span>
                            </label>
                            <label class="flex items-start gap-3 rounded-xl border border-line bg-raised p-4">
                                <input v-model="draft.settings.auto_print_bar" type="checkbox" class="mt-0.5 size-4 rounded border-line" />
                                <span>
                                    <span class="block text-[13px] font-semibold text-ink">Bon bar automatique</span>
                                    <span class="mt-0.5 block text-[12px] leading-5 text-muted">Boissons et préparations du bar.</span>
                                </span>
                            </label>
                            <AppSelect
                                v-model="paperSize"
                                label="Largeur de papier"
                                :options="[{ value: '58mm', label: '58 mm' }, { value: '80mm', label: '80 mm' }]"
                            />
                        </div>
                    </div>

                    <div class="mt-8 flex flex-wrap items-center justify-between gap-3 border-t border-line/80 pt-5">
                        <button
                            v-if="step > 1"
                            type="button"
                            class="text-[13px] font-semibold text-muted transition hover:text-ink"
                            @click="step -= 1"
                        >
                            Étape précédente
                        </button>
                        <span v-else class="text-[12px] text-muted">Votre brouillon est enregistré automatiquement.</span>

                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" class="text-[13px] font-semibold text-muted transition hover:text-ink" @click="restart">
                                Tout effacer
                            </button>
                            <AppButton v-if="step < 3" @click="step += 1">
                                Continuer
                                <ArrowRight class="size-4" />
                            </AppButton>
                            <AppButton v-else variant="accent" size="lg" @click="openAccountModal">
                                Valider et enregistrer
                                <ArrowRight class="size-4" />
                            </AppButton>
                        </div>
                    </div>
                </div>

                <p class="mt-5 text-center text-[12px] text-muted">
                    Vous avez déjà un compte ?
                    <a :href="loginUrl" class="font-semibold text-brand-700 hover:underline dark:text-brand-400">Se connecter</a>
                </p>
            </section>
        </main>

        <div
            v-if="showAccountModal"
            class="fixed inset-0 z-50 grid place-items-center bg-black/50 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="account-modal-title"
            @click.self="showAccountModal = false"
        >
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-line bg-raised p-6 shadow-lift sm:p-7">
                <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-700 dark:text-brand-400">Dernière étape</p>
                <h2 id="account-modal-title" class="mt-2 font-display text-xl font-semibold text-ink">Créez votre compte</h2>
                <p class="mt-1 text-[13px] leading-6 text-muted">
                    Votre brouillon sera transféré dans votre nouvel espace. Rien ne sera enregistré avant cette confirmation.
                </p>

                <a
                    v-if="googleEnabled"
                    :href="googleUrl"
                    class="mt-6 inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-line bg-surface text-[14px] font-semibold text-ink shadow-soft transition hover:bg-muted-surface"
                    @click.prevent="startGoogle"
                >
                    <Globe class="size-4" />
                    Continuer avec Google
                </a>

                <div v-if="googleEnabled" class="my-5 flex items-center gap-3 text-[11px] uppercase tracking-wide text-muted">
                    <span class="h-px flex-1 bg-line" />
                    ou avec votre e-mail
                    <span class="h-px flex-1 bg-line" />
                </div>

                <form class="space-y-4" @submit.prevent="submitAccount">
                    <AppInput v-model="account.name" label="Votre nom complet" autocomplete="name" required :error="account.errors.name" />
                    <AppInput v-model="account.company_name" label="Nom de l’entreprise" autocomplete="organization" required :error="account.errors.company_name" />
                    <AppInput v-model="account.email" label="Adresse e-mail" type="email" autocomplete="username" inputmode="email" required :error="account.errors.email" />
                    <AppInput
                        v-model="account.password"
                        label="Mot de passe"
                        type="password"
                        autocomplete="new-password"
                        password-toggle
                        required
                        :error="account.errors.password"
                    />
                    <AppInput
                        v-model="account.password_confirmation"
                        label="Confirmer le mot de passe"
                        type="password"
                        autocomplete="new-password"
                        password-toggle
                        required
                        :error="account.errors.password_confirmation"
                    />

                    <AppButton type="submit" block size="lg" variant="accent" :loading="account.processing">
                        Créer mon compte et enregistrer
                    </AppButton>
                </form>

                <button
                    type="button"
                    class="mt-4 w-full text-center text-[13px] font-semibold text-muted transition hover:text-ink"
                    @click="showAccountModal = false"
                >
                    Revenir à mon brouillon
                </button>
            </div>
        </div>
    </div>
</template>
