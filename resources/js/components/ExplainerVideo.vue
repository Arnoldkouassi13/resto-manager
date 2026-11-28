<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import type { Component } from 'vue';
import {
    ArrowRight,
    Boxes,
    ChartNoAxesCombined,
    CheckCircle2,
    Coins,
    PackageCheck,
    Pause,
    Play,
    Printer,
    ReceiptText,
    RotateCcw,
    Sparkles,
    Truck,
    Utensils,
    Wallet,
    X,
} from '@lucide/vue';

defineProps<{
    trialUrl: string;
}>();

type SceneKind = 'intro' | 'before' | 'sales' | 'stock' | 'delivery' | 'reports' | 'outro';

interface ExplainerScene {
    kind: SceneKind;
    eyebrow: string;
    title: string;
    caption: string;
    icon: Component;
}

const scenes: ExplainerScene[] = [
    {
        kind: 'intro',
        eyebrow: 'Resto Manager',
        title: 'Toute votre entreprise, bien tenue',
        caption: 'Ventes, stock et livraisons réunis sur une seule plateforme, en français et en FCFA.',
        icon: Sparkles,
    },
    {
        kind: 'before',
        eyebrow: 'Le problème',
        title: 'Trop d’outils qui ne se parlent pas',
        caption: 'Un cahier pour la caisse, un fichier pour le stock, un téléphone pour les livreurs.',
        icon: Boxes,
    },
    {
        kind: 'sales',
        eyebrow: 'La caisse',
        title: 'Une vente en quelques secondes',
        caption: 'Choisissez le produit, encaissez en espèces, par carte ou mobile money, imprimez le reçu.',
        icon: ReceiptText,
    },
    {
        kind: 'stock',
        eyebrow: 'Le stock',
        title: 'Chaque mouvement est suivi',
        caption: 'Ventes, achats et réceptions mettent le stock à jour. Les alertes arrivent avant la rupture.',
        icon: PackageCheck,
    },
    {
        kind: 'delivery',
        eyebrow: 'Les livraisons',
        title: 'De la commande à l’encaissement',
        caption: 'Affectez un livreur, suivez la course et gardez un œil sur les dépenses et la trésorerie.',
        icon: Truck,
    },
    {
        kind: 'reports',
        eyebrow: 'Les chiffres',
        title: 'Vos journées, sans calcul',
        caption: 'Ventes, impayés et rapports se remplissent tout seuls dès que votre équipe travaille.',
        icon: ChartNoAxesCombined,
    },
    {
        kind: 'outro',
        eyebrow: 'À vous de jouer',
        title: 'Commencez gratuitement',
        caption: 'Essayez sans inscription, puis choisissez la formule qui suit la croissance de votre boutique.',
        icon: Wallet,
    },
];

const SCENE_DURATION_MS = 4000;

const dialog = ref<HTMLDialogElement | null>(null);
const activeScene = ref(0);
const playing = ref(false);
let timer: ReturnType<typeof setInterval> | null = null;

const scene = computed(() => scenes[activeScene.value]);
const progress = computed(() => ((activeScene.value + 1) / scenes.length) * 100);
const position = computed(() => `${activeScene.value + 1} / ${scenes.length}`);

function stopTimer(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

function startTimer(): void {
    stopTimer();
    timer = setInterval(() => {
        if (activeScene.value >= scenes.length - 1) {
            playing.value = false;
            stopTimer();

            return;
        }

        activeScene.value += 1;
    }, SCENE_DURATION_MS);
}

function open(): void {
    activeScene.value = 0;
    playing.value = true;
    dialog.value?.showModal();
    startTimer();
}

function close(): void {
    dialog.value?.close();
}

function onClose(): void {
    stopTimer();
    playing.value = false;
}

function toggle(): void {
    if (playing.value) {
        playing.value = false;
        stopTimer();

        return;
    }

    if (activeScene.value >= scenes.length - 1) {
        activeScene.value = 0;
    }

    playing.value = true;
    startTimer();
}

function restart(): void {
    activeScene.value = 0;
    playing.value = true;
    startTimer();
}

function goTo(index: number): void {
    activeScene.value = index;

    if (playing.value) {
        startTimer();
    }
}

onBeforeUnmount(() => {
    stopTimer();
    dialog.value?.close();
});
</script>

<template>
    <div>
        <section id="presentation" class="mx-auto max-w-7xl scroll-mt-20 px-5 py-16 sm:px-8 lg:py-24">
            <div class="mx-auto max-w-2xl text-center">
                <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Présentation</p>
                <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                    Une gestion <em class="not-italic text-brand-700 dark:text-brand-400">pensée pour votre boutique</em>
                </h2>
                <p class="mt-4 text-[15px] leading-7 text-muted">
                    28 secondes pour comprendre comment Resto Manager simplifie vos ventes, votre stock et vos livraisons.
                </p>
            </div>

            <button
                type="button"
                class="group relative mt-10 block w-full overflow-hidden rounded-3xl border border-line bg-sidebar text-left shadow-lift transition hover:-translate-y-0.5"
                aria-label="Lire la présentation de Resto Manager"
                @click="open"
            >
                <div class="absolute inset-0 bg-grid opacity-60" aria-hidden="true" />
                <div class="absolute -right-24 -top-28 size-80 rounded-full bg-brand-500/20 blur-3xl" aria-hidden="true" />
                <div class="absolute -bottom-28 -left-20 size-80 rounded-full bg-accent-400/10 blur-3xl" aria-hidden="true" />

                <span class="relative flex min-h-64 flex-col items-center justify-center gap-4 px-6 py-14 text-center sm:min-h-80 sm:gap-5">
                    <span class="flex flex-wrap justify-center gap-2">
                        <span
                            v-for="label in ['Ventes', 'Stock', 'Livraisons', 'Trésorerie']"
                            :key="label"
                            class="rounded-full border border-white/15 bg-white/[0.06] px-3 py-1.5 text-[11px] font-semibold text-sidebar-muted"
                        >
                            {{ label }}
                        </span>
                    </span>
                    <span class="grid size-16 place-items-center rounded-2xl bg-brand-500 text-white shadow-lift transition group-hover:scale-105">
                        <Play class="size-7 translate-x-0.5 fill-current" />
                    </span>
                    <span class="font-display text-xl font-semibold text-white sm:text-2xl">Découvrez Resto Manager</span>
                    <span class="text-[12px] text-sidebar-muted">Présentation animée · sous-titres en français</span>
                </span>

                <span class="absolute inset-x-0 bottom-0 flex items-center justify-between gap-3 border-t border-white/10 bg-black/10 px-5 py-3 text-[11px] text-sidebar-muted">
                    <span>resto-manager.app</span>
                    <span>Ventes, stock, livraisons · illustration</span>
                </span>
            </button>
        </section>

        <dialog
            ref="dialog"
            class="explainer-dialog m-auto max-h-[92vh] w-[min(96vw,1080px)] overflow-y-auto rounded-3xl border border-line bg-raised p-3 text-ink shadow-lift sm:p-5"
            aria-labelledby="explainer-title"
            @close="onClose"
        >
            <div class="flex items-center justify-between gap-4 px-1 pb-3 sm:px-2">
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Présentation</p>
                    <h3 id="explainer-title" class="font-display text-base font-semibold text-ink sm:text-xl">
                        Comment Resto Manager travaille pour vous
                    </h3>
                </div>
                <button
                    type="button"
                    class="inline-flex h-9 shrink-0 items-center gap-2 rounded-xl border border-line bg-surface px-3 text-[12px] font-semibold text-ink transition hover:bg-muted-surface"
                    @click="close"
                >
                    Fermer
                    <X class="size-4" />
                </button>
            </div>

            <div class="relative aspect-video w-full overflow-hidden rounded-2xl bg-sidebar text-sidebar-ink">
                <div class="absolute inset-0 bg-grid opacity-60" aria-hidden="true" />
                <div class="absolute -right-20 -top-24 size-64 rounded-full bg-brand-500/20 blur-3xl" aria-hidden="true" />
                <div class="absolute -bottom-24 -left-16 size-64 rounded-full bg-accent-400/10 blur-3xl" aria-hidden="true" />

                <div class="relative flex h-full flex-col justify-between p-3 sm:p-7">
                    <div class="flex items-start justify-between gap-3">
                        <div :key="`copy-${activeScene}`" class="animate-explainer-in">
                            <p class="text-[9px] font-semibold uppercase tracking-[0.18em] text-brand-300 sm:text-[10px]">
                                {{ scene.eyebrow }}
                            </p>
                            <h4 class="mt-1 font-display text-sm font-semibold text-white sm:mt-2 sm:text-2xl">
                                {{ scene.title }}
                            </h4>
                            <p class="mt-1 max-w-lg text-[10px] leading-4 text-sidebar-muted sm:text-[13px] sm:leading-5">
                                {{ scene.caption }}
                            </p>
                        </div>
                        <component :is="scene.icon" class="size-6 shrink-0 text-brand-300 sm:size-9" />
                    </div>

                    <div :key="`visual-${activeScene}`" class="min-h-0 flex-1 py-2 sm:py-4">
                        <div v-if="scene.kind === 'intro'" class="flex h-full items-center justify-center">
                            <div class="animate-explainer-pop text-center">
                                <span class="mx-auto grid size-10 place-items-center rounded-2xl bg-brand-500 text-white shadow-lift sm:size-14">
                                    <Utensils class="size-5 sm:size-7" />
                                </span>
                                <p class="mt-2 font-display text-sm font-semibold text-white sm:mt-3 sm:text-lg">Resto Manager</p>
                                <div class="mt-2 flex flex-wrap justify-center gap-1.5 sm:mt-3 sm:gap-2">
                                    <span
                                        v-for="label in ['Ventes', 'Stock', 'Livraisons', 'Trésorerie']"
                                        :key="label"
                                        class="rounded-full border border-brand-400/40 bg-brand-500/15 px-2.5 py-1 text-[9px] font-semibold text-brand-200 sm:text-[11px]"
                                    >
                                        {{ label }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div v-else-if="scene.kind === 'before'" class="flex h-full items-center justify-center gap-2 sm:gap-6">
                            <div class="flex flex-1 flex-col gap-1.5 sm:max-w-48 sm:gap-2">
                                <div
                                    v-for="(label, index) in ['Cahier de ventes', 'Fichiers Excel', 'Téléphone du livreur']"
                                    :key="label"
                                    class="animate-explainer-slide flex items-center gap-2 rounded-lg border border-white/15 bg-white/[0.06] px-2.5 py-1.5 text-[9px] text-sidebar-muted sm:text-[11px]"
                                    :style="{ animationDelay: `${index * 140}ms` }"
                                >
                                    <span class="size-1.5 shrink-0 rounded-full bg-accent-400/70" />
                                    {{ label }}
                                </div>
                            </div>
                            <ArrowRight class="size-5 shrink-0 text-brand-300 sm:size-8" />
                            <div class="animate-explainer-pop flex flex-1 flex-col items-center justify-center rounded-xl border border-brand-400/40 bg-brand-500/15 px-3 py-4 text-center sm:max-w-52 sm:py-6">
                                <CheckCircle2 class="size-5 text-brand-300 sm:size-7" />
                                <p class="mt-1.5 text-[10px] font-semibold text-white sm:mt-2 sm:text-[13px]">Un seul outil</p>
                                <p class="mt-0.5 text-[8px] text-sidebar-muted sm:text-[10px]">Tout se met à jour ensemble</p>
                            </div>
                        </div>

                        <div v-else-if="scene.kind === 'sales'" class="grid h-full grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3">
                            <div class="animate-explainer-slide rounded-xl border border-white/15 bg-white/[0.06] p-2 sm:p-3">
                                <p class="text-[8px] font-semibold uppercase tracking-wide text-sidebar-muted sm:text-[10px]">Produits</p>
                                <div
                                    v-for="(label, index) in ['Café', 'Jus', 'Plat du jour']"
                                    :key="label"
                                    class="mt-1.5 flex items-center justify-between rounded-lg bg-white/[0.06] px-2 py-1.5 text-[9px] text-white sm:mt-2 sm:text-[11px]"
                                    :style="{ animationDelay: `${index * 120}ms` }"
                                >
                                    <span>{{ label }}</span>
                                    <span class="size-1.5 rounded-full bg-brand-400" />
                                </div>
                            </div>
                            <div
                                class="animate-explainer-slide rounded-xl border border-white/15 bg-white/[0.06] p-2 sm:p-3"
                                style="animation-delay: 180ms"
                            >
                                <p class="text-[8px] font-semibold uppercase tracking-wide text-sidebar-muted sm:text-[10px]">Paiement</p>
                                <div class="mt-1.5 space-y-1 sm:mt-2 sm:space-y-1.5">
                                    <div
                                        v-for="label in ['Espèces', 'Carte', 'Mobile money']"
                                        :key="label"
                                        class="rounded-lg bg-brand-500/15 px-2 py-1 text-[8px] text-brand-200 sm:text-[10px]"
                                    >
                                        {{ label }}
                                    </div>
                                </div>
                            </div>
                            <div class="animate-explainer-pop col-span-2 flex items-center justify-center gap-2 rounded-xl border border-white/15 bg-white/[0.06] p-2 sm:col-span-1 sm:flex-col sm:justify-center sm:p-3">
                                <Printer class="size-4 shrink-0 text-brand-300 sm:size-6" />
                                <div class="text-center">
                                    <p class="text-[9px] font-semibold text-white sm:text-[11px]">Reçu imprimé</p>
                                    <p class="text-[8px] text-sidebar-muted sm:text-[10px]">Stock mis à jour</p>
                                </div>
                            </div>
                        </div>

                        <div v-else-if="scene.kind === 'stock'" class="grid h-full grid-cols-[1.4fr_0.9fr] gap-2 sm:gap-3">
                            <div class="rounded-xl border border-white/15 bg-white/[0.06] p-2 sm:p-3">
                                <p class="text-[8px] font-semibold uppercase tracking-wide text-sidebar-muted sm:text-[10px]">État du stock</p>
                                <div class="mt-2 flex h-[70%] items-end gap-1.5 sm:mt-3">
                                    <div
                                        v-for="(height, index) in [45, 70, 55, 88, 35, 64]"
                                        :key="index"
                                        class="animate-explainer-grow flex-1 rounded-t bg-brand-400/80"
                                        :style="{ height: `${height}%`, animationDelay: `${index * 90}ms` }"
                                    />
                                </div>
                            </div>
                            <div class="animate-explainer-pop flex flex-col justify-center gap-2 rounded-xl border border-brand-400/40 bg-brand-500/15 p-2 sm:p-3">
                                <div class="flex items-center gap-2 text-[9px] text-white sm:text-[11px]">
                                    <PackageCheck class="size-4 shrink-0 text-brand-300 sm:size-5" />
                                    Alertes stock bas
                                </div>
                                <div class="flex items-center gap-2 text-[9px] text-white sm:text-[11px]">
                                    <Boxes class="size-4 shrink-0 text-brand-300 sm:size-5" />
                                    Réception marchandise
                                </div>
                                <div class="flex items-center gap-2 text-[9px] text-white sm:text-[11px]">
                                    <Coins class="size-4 shrink-0 text-brand-300 sm:size-5" />
                                    Coût et fournisseurs
                                </div>
                            </div>
                        </div>

                        <div v-else-if="scene.kind === 'delivery'" class="flex h-full items-center">
                            <div class="w-full">
                                <div class="flex items-start justify-between gap-1 sm:gap-2">
                                    <div v-for="(label, index) in ['Prête', 'En route', 'Livrée']" :key="label" class="flex-1 text-center">
                                        <div class="mx-auto grid size-7 place-items-center rounded-full border border-brand-400/50 bg-brand-500/20 text-[9px] font-semibold text-brand-200 sm:size-9 sm:text-[11px]">
                                            {{ index + 1 }}
                                        </div>
                                        <p class="mt-1 text-[8px] text-sidebar-muted sm:mt-2 sm:text-[10px]">{{ label }}</p>
                                    </div>
                                </div>
                                <div class="animate-explainer-slide mt-3 flex items-center gap-2 rounded-xl border border-white/15 bg-white/[0.06] px-3 py-2 sm:mt-5 sm:py-3">
                                    <Wallet class="size-4 shrink-0 text-brand-300 sm:size-5" />
                                    <p class="text-[9px] text-white sm:text-[11px]">
                                        Dépenses, encaissements et livreurs suivis au jour le jour
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div v-else-if="scene.kind === 'reports'" class="grid h-full grid-cols-2 gap-2 sm:gap-3">
                            <div class="grid grid-cols-2 gap-1.5 sm:gap-2">
                                <div
                                    v-for="label in ['Ventes', 'En stock', 'À livrer', 'Impayés']"
                                    :key="label"
                                    class="animate-explainer-pop rounded-xl border border-white/15 bg-white/[0.06] p-2"
                                >
                                    <p class="text-[8px] text-sidebar-muted sm:text-[10px]">{{ label }}</p>
                                    <div class="mt-1.5 h-1.5 w-3/4 rounded-full bg-brand-400/70" />
                                </div>
                            </div>
                            <div class="rounded-xl border border-white/15 bg-white/[0.06] p-2 sm:p-3">
                                <p class="text-[8px] font-semibold uppercase tracking-wide text-sidebar-muted sm:text-[10px]">Rapports du jour</p>
                                <div class="mt-2 flex h-[70%] items-end gap-1 sm:mt-3">
                                    <div
                                        v-for="(height, index) in [35, 60, 48, 82, 66, 92]"
                                        :key="index"
                                        class="animate-explainer-grow flex-1 rounded-t bg-accent-400/70"
                                        :style="{ height: `${height}%`, animationDelay: `${index * 90}ms` }"
                                    />
                                </div>
                            </div>
                        </div>

                        <div v-else class="flex h-full flex-col items-center justify-center gap-2 text-center sm:gap-4">
                            <div class="flex flex-wrap justify-center gap-1.5 sm:gap-2">
                                <span
                                    v-for="(tier, index) in ['Gratuite · 0 F', '15 000 F', 'Premium · 35 000 F']"
                                    :key="tier"
                                    class="rounded-full px-2.5 py-1 text-[9px] font-semibold sm:px-3 sm:py-1.5 sm:text-[11px]"
                                    :class="index === 1 ? 'bg-brand-500 text-white' : 'border border-white/15 bg-white/[0.06] text-white'"
                                >
                                    {{ tier }}
                                </span>
                            </div>
                            <Link
                                :href="trialUrl"
                                class="inline-flex items-center gap-2 rounded-xl bg-accent-400 px-3 py-2 text-[10px] font-semibold text-accent-950 transition hover:bg-accent-300 sm:px-4 sm:text-[12px]"
                                @click="close"
                            >
                                Commencer l’essai gratuit
                                <ArrowRight class="size-3.5 sm:size-4" />
                            </Link>
                            <p class="text-[8px] text-sidebar-muted sm:text-[10px]">Sans carte bancaire · 30 jours d’essai</p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-white/10 pt-2 sm:gap-3 sm:pt-3">
                        <div class="flex items-center gap-1.5 sm:gap-2">
                            <button
                                type="button"
                                class="inline-flex h-7 items-center gap-1.5 rounded-lg bg-brand-500 px-2.5 text-[9px] font-semibold text-white transition hover:bg-brand-600 sm:h-9 sm:px-3 sm:text-[11px]"
                                @click="toggle"
                            >
                                <component :is="playing ? Pause : Play" class="size-3 sm:size-3.5" />
                                {{ playing ? 'Pause' : 'Lecture' }}
                            </button>
                            <button
                                type="button"
                                class="inline-flex h-7 items-center gap-1.5 rounded-lg border border-white/15 px-2.5 text-[9px] font-semibold text-white transition hover:bg-white/10 sm:h-9 sm:px-3 sm:text-[11px]"
                                @click="restart"
                            >
                                <RotateCcw class="size-3 sm:size-3.5" />
                                Recommencer
                            </button>
                        </div>
                        <div class="flex flex-1 items-center gap-1" role="group" aria-label="Chapitres de la présentation">
                            <button
                                v-for="(chapter, index) in scenes"
                                :key="chapter.title"
                                type="button"
                                class="h-1.5 flex-1 rounded-full transition"
                                :class="index <= activeScene ? 'bg-brand-400' : 'bg-white/20'"
                                :aria-label="`Chapitre ${index + 1} : ${chapter.title}`"
                                @click="goTo(index)"
                            />
                        </div>
                        <span class="text-[9px] tabular-nums text-sidebar-muted sm:text-[11px]">{{ position }} · {{ Math.round(progress) }} %</span>
                    </div>
                </div>
            </div>

            <p class="mt-2 px-1 text-[11px] text-muted sm:px-2">
                Illustration : les écrans et les données montrés dans cette présentation ne sont pas des données réelles.
            </p>
        </dialog>
    </div>
</template>
