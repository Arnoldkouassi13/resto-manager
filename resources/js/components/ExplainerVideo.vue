<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { onBeforeUnmount, ref } from 'vue';
import { ArrowRight, Play, X } from '@lucide/vue';

defineProps<{
    trialUrl: string;
}>();

const dialog = ref<HTMLDialogElement | null>(null);
const video = ref<HTMLVideoElement | null>(null);

function open(): void {
    dialog.value?.showModal();
    video.value?.play().catch(() => {
        // Le lecteur affiche son bouton de lecture si le démarrage automatique est refusé.
    });
}

function close(): void {
    video.value?.pause();
    dialog.value?.close();
}

function onClose(): void {
    video.value?.pause();

    if (video.value) {
        video.value.currentTime = 0;
    }
}

onBeforeUnmount(() => {
    video.value?.pause();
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
                    1 min 30 pour comprendre comment Resto Manager simplifie vos ventes, votre stock et vos livraisons, avec une voix off en français.
                </p>
            </div>

            <button
                type="button"
                class="group relative mt-10 block w-full overflow-hidden rounded-3xl border border-line shadow-lift transition hover:-translate-y-0.5"
                aria-label="Lire la présentation de Resto Manager"
                @click="open"
            >
                <img
                    src="/resto-manager-poster.png"
                    alt="Aperçu de la présentation de Resto Manager"
                    width="1280"
                    height="720"
                    loading="lazy"
                    class="aspect-video w-full object-cover"
                />
                <span class="absolute inset-0 bg-[#0b2a21]/45" aria-hidden="true" />

                <span class="absolute inset-0 flex flex-col items-center justify-center gap-4 px-6 text-center">
                    <span class="grid size-16 place-items-center rounded-2xl bg-brand-500 text-white shadow-lift transition group-hover:scale-105">
                        <Play class="size-7 translate-x-0.5 fill-current" />
                    </span>
                    <span class="font-display text-xl font-semibold text-white sm:text-2xl">Découvrez Resto Manager</span>
                    <span class="text-[12px] text-white/80">1 min 30 · voix off française · texte intégré</span>
                </span>

                <span class="absolute inset-x-0 bottom-0 flex items-center justify-between gap-3 border-t border-white/20 bg-black/20 px-5 py-3 text-[11px] text-white/80">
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

            <video
                ref="video"
                class="aspect-video w-full rounded-2xl bg-black"
                controls
                playsinline
                preload="none"
                poster="/resto-manager-poster.png"
            >
                <source src="/resto-manager-presentation.mp4" type="video/mp4" />
                Votre navigateur ne prend pas en charge la lecture de cette vidéo MP4.
            </video>

            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 px-1 sm:px-2">
                <p class="text-[11px] leading-5 text-muted">
                    Vidéo de présentation · 1 min 31 · voix off française · les écrans montrés sont une illustration.
                </p>
                <Link
                    :href="trialUrl"
                    class="inline-flex h-10 items-center gap-2 rounded-xl bg-brand-500 px-4 text-[13px] font-semibold text-white shadow-lift transition hover:bg-brand-600"
                    @click="close"
                >
                    Commencer l’essai gratuit
                    <ArrowRight class="size-4" />
                </Link>
            </div>
        </dialog>
    </div>
</template>
