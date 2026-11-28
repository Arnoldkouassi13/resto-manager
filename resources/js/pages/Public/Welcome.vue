<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import ExplainerVideo from '@/components/ExplainerVideo.vue';
import {
    ArrowRight,
    Boxes,
    ChartNoAxesCombined,
    CheckCircle2,
    ChefHat,
    Clock3,
    Coins,
    CreditCard,
    FileText,
    Languages,
    Landmark,
    MapPin,
    MonitorSmartphone,
    PackageCheck,
    Printer,
    ReceiptText,
    ScanLine,
    ShieldCheck,
    Smartphone,
    Sparkles,
    Store,
    Truck,
    Utensils,
    Wallet,
} from '@lucide/vue';

defineProps<{
    trialUrl: string;
    loginUrl: string;
}>();

const highlights: { icon: Component; title: string; text: string }[] = [
    {
        icon: Store,
        title: 'Un seul outil',
        text: 'pour vendre, stocker, livrer et suivre.',
    },
    {
        icon: MonitorSmartphone,
        title: 'Ordinateur et téléphone',
        text: 'la même gestion, partout.',
    },
    {
        icon: Smartphone,
        title: 'Mobile money',
        text: 'Orange, MTN, Moov et Wave déjà prévus.',
    },
    {
        icon: Languages,
        title: 'En français',
        text: 'des mots simples, en FCFA.',
    },
];

const applications: string[] = [
    'Ventes',
    'Point de vente',
    'Stock',
    'Achats',
    'Devis',
    'Factures',
    'Commandes',
    'Livraisons',
    'Dépenses',
    'Clients',
    'Retours & échanges',
    'Rapports',
];

const withoutTool = [
    'Des outils séparés qui ne se parlent pas',
    'Un stock et une caisse recomptés à la main',
    'Des impayés et des livraisons difficiles à suivre',
];

const withTool = [
    'Un seul outil pour toute l’entreprise',
    'Un stock et une caisse toujours à jour',
    'Les impayés et les livraisons suivis au jour le jour',
];

const featureCards: {
    eyebrow: string;
    icon: Component;
    title: string;
    text: string;
    bullets: string[];
}[] = [
    {
        eyebrow: 'Point de vente',
        icon: ScanLine,
        title: 'Encaissez en quelques secondes',
        text: 'Scannez le code-barres ou cherchez le produit, choisissez le mode de paiement, imprimez le reçu. La caisse fonctionne aussi sur téléphone.',
        bullets: [
            'Lecture du code-barres avec l’appareil photo',
            'Espèces, mobile money, carte ou paiement plus tard',
            'Ouverture et clôture de caisse',
        ],
    },
    {
        eyebrow: 'Stock',
        icon: PackageCheck,
        title: 'Un stock toujours juste',
        text: 'Chaque vente, achat ou retour met le stock à jour. Vous êtes prévenu avant la rupture et vous corrigez une quantité en deux clics.',
        bullets: [
            'Alerte de stock bas et produits indisponibles',
            'Plusieurs boutiques et dépôts',
            'Réception de marchandise, lots et coût unitaire',
        ],
    },
    {
        eyebrow: 'Tableau de bord',
        icon: ChartNoAxesCombined,
        title: 'Vos chiffres du jour, sans calcul',
        text: 'Ventes, dépenses, factures impayées, livraisons en cours : tout est résumé dès l’ouverture, pour aujourd’hui ou la période de votre choix.',
        bullets: [
            'Anciennes factures réglées et remboursements à part',
            'Rapports par produit, client, vendeur ou boutique',
            'Contrôle des chiffres pour repérer les erreurs de saisie',
        ],
    },
];

const moreFeatures: { icon: Component; title: string; text: string }[] = [
    {
        icon: FileText,
        title: 'Devis et proformas',
        text: 'Transformés en facture en un clic, avec le lien entre les deux.',
    },
    {
        icon: Truck,
        title: 'Commandes et livreurs',
        text: 'Suivez chaque commande jusqu’à « livrée » et ce que chaque livreur doit reverser.',
    },
    {
        icon: Clock3,
        title: 'Ventes à crédit',
        text: 'Enregistrez la vente, encaissez plus tard : les impayés restent sous vos yeux.',
    },
    {
        icon: ShieldCheck,
        title: 'Équipe et droits',
        text: 'Chaque employé a son accès et ne voit que ce qui le concerne.',
    },
];

const shopItems: { category: string; icon: Component; name: string; price: string }[] = [
    {
        category: 'Imprimantes',
        icon: Printer,
        name: 'Imprimante thermique portable 58 mm',
        price: '28 000 F',
    },
    {
        category: 'Scanners',
        icon: ScanLine,
        name: 'Scanner code-barres filaire',
        price: '15 000 F',
    },
    {
        category: 'Tiroirs-caisses et écrans',
        icon: Landmark,
        name: 'Tiroir-caisse 5 billets / 8 pièces',
        price: '35 000 F',
    },
    {
        category: 'Rouleaux et consommables',
        icon: ReceiptText,
        name: 'Étiquettes adhésives 40 × 30 mm (10 rouleaux)',
        price: '12 000 F',
    },
];

const strengths: { icon: Component; title: string; text: string }[] = [
    {
        icon: CreditCard,
        title: 'Paiements mobiles',
        text: 'Encaissez comme vos clients paient déjà.',
    },
    {
        icon: MapPin,
        title: 'Livraisons par commune et quartier',
        text: 'Affectez un livreur, suivez la course et l’argent à reverser.',
    },
    {
        icon: Coins,
        title: 'Montants en FCFA',
        text: 'Des factures claires, avec les mentions de votre entreprise (RCCM, NIF).',
    },
    {
        icon: Languages,
        title: 'Tout en français',
        text: 'Des mots simples, sans jargon de comptable.',
    },
];

const steps: { number: string; icon: Component; title: string; text: string }[] = [
    {
        number: '1',
        icon: ChefHat,
        title: 'Créez votre entreprise',
        text: 'Nom, boutique, monnaie : quelques minutes suffisent.',
    },
    {
        number: '2',
        icon: Boxes,
        title: 'Ajoutez vos produits',
        text: 'Un par un ou depuis un fichier Excel, avec les prix et le stock.',
    },
    {
        number: '3',
        icon: Wallet,
        title: 'Vendez et suivez',
        text: 'Encaissez dès le premier jour et regardez vos chiffres se remplir.',
    },
];

interface PricingTier {
    name: string;
    tagline: string;
    price: string;
    cadence: string;
    limit: string;
    featured?: boolean;
    features: string[];
}

const pricingTiers: PricingTier[] = [
    {
        name: 'Gratuite',
        tagline: 'Pour installer votre caisse et prendre vos premiers ordres.',
        price: '0',
        cadence: 'FCFA / mois',
        limit: '1 établissement · 30 produits · 50 ventes / mois',
        features: [
            'Caisse et encaissements (espèces, carte, mobile money)',
            'Catalogue de 30 produits avec prix',
            '50 ventes et documents par mois',
            'Rapports du jour',
            '1 utilisateur et 1 établissement',
            'Interface en français, montants en FCFA',
        ],
    },
    {
        name: '15 000',
        tagline: 'Pour une boutique qui grandit et suit tout son stock.',
        price: '15 000',
        cadence: 'FCFA / mois',
        limit: '3 établissements · 5 utilisateurs · ventes illimitées',
        featured: true,
        features: [
            'Tout de l’offre Gratuite',
            'Produits et ventes illimités',
            'Stocks, inventaires et transferts',
            'Fournisseurs, achats et réception marchandise',
            'Dépenses et trésorerie',
            'Livraisons, livreurs et ventes à crédit',
            'Rapports avancés et 5 utilisateurs',
            'Jusqu’à 3 établissements',
        ],
    },
    {
        name: 'Premium 35 000',
        tagline: 'Pour un groupe multi-sites qui veut sa propre identité.',
        price: '35 000',
        cadence: 'FCFA / mois',
        limit: 'Établissements et utilisateurs illimités',
        features: [
            'Tout de l’offre 15 000',
            'Établissements et utilisateurs illimités',
            'Nom de domaine personnalisé',
            'API et intégrations tierces',
            'Rôles et permissions avancés (46 permissions)',
            'Mode hors ligne PWA et synchronisation',
            'Journal d’audit complet',
            'Support prioritaire',
        ],
    },
];

const includedEverywhere = [
    'Ventes, devis et factures liés',
    'Suivi des impayés et encaissements',
    'Mobile money (Orange, MTN, Moov, Wave)',
    'Équipe avec droits par rôle',
    'Impression des tickets et bons',
    'Tableaux de bord et rapports du jour',
    'Données hébergées et sauvegardées',
    'Prise en main en quelques minutes',
];
</script>

<template>
    <div>
        <Head title="Toute votre entreprise, bien tenue" />

        <main>
            <!-- Hero -->
            <section class="relative overflow-hidden bg-sidebar text-sidebar-ink">
                <div class="absolute inset-0 bg-grid opacity-70" aria-hidden="true" />
                <div class="absolute -right-32 -top-24 size-96 rounded-full bg-brand-500/15 blur-3xl" aria-hidden="true" />
                <div class="absolute -bottom-40 -left-24 size-96 rounded-full bg-accent-500/10 blur-3xl" aria-hidden="true" />

                <div class="relative mx-auto grid max-w-7xl items-center gap-14 px-5 py-16 sm:px-8 lg:grid-cols-[1.05fr_0.95fr] lg:py-24">
                    <div class="animate-rise">
                        <p class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/[0.06] px-3 py-1.5 text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-300">
                            <span class="size-1.5 rounded-full bg-brand-400" />
                            Conçu pour les entreprises de Côte d’Ivoire
                        </p>

                        <h1 class="mt-6 text-balance font-display text-4xl font-semibold leading-[1.1] tracking-tight text-white sm:text-5xl xl:text-[56px]">
                            Toute votre entreprise, <em class="not-italic text-brand-300">bien tenue</em>, sur une seule plateforme.
                        </h1>

                        <p class="mt-6 max-w-xl text-[15px] leading-7 text-sidebar-muted sm:text-base">
                            Ventes, caisse, stock, livraisons et paiements mobiles : tout se suit au même endroit,
                            depuis un ordinateur ou un téléphone.
                        </p>

                        <div class="mt-8 flex flex-wrap items-center gap-3">
                            <Link
                                :href="trialUrl"
                                class="inline-flex h-12 items-center gap-2 rounded-xl bg-accent-400 px-5 text-[15px] font-semibold text-accent-950 shadow-lift transition hover:bg-accent-300"
                            >
                                Commencer l’essai gratuit
                                <ArrowRight class="size-4" />
                            </Link>
                            <a
                                href="#tarifs"
                                class="inline-flex h-12 items-center rounded-xl border border-white/20 px-5 text-[15px] font-semibold text-white transition hover:bg-white/10"
                            >
                                Voir les tarifs
                            </a>
                        </div>

                        <ul class="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-[13px] text-sidebar-muted">
                            <li v-for="item in ['Prêt en quelques minutes', 'Mobile money inclus', 'Dès 0 FCFA, puis 15 000 FCFA / mois']" :key="item" class="inline-flex items-center gap-2">
                                <CheckCircle2 class="size-4 text-brand-300" />
                                {{ item }}
                            </li>
                        </ul>
                    </div>

                    <!-- Aperçu d’interface (illustration, aucune donnée réelle) -->
                    <div class="animate-fade relative">
                        <div class="animate-float absolute -left-4 -top-5 z-10 hidden items-center gap-2 rounded-xl border border-white/15 bg-brand-700 px-3 py-2 text-[11px] font-semibold text-white shadow-lift sm:inline-flex">
                            <Utensils class="size-3.5 text-brand-200" />
                            Nouvelle commande
                            <span class="flex items-end gap-0.5" aria-hidden="true">
                                <span class="animate-steam h-3 w-0.5 rounded-full bg-brand-200" />
                                <span class="animate-steam h-4 w-0.5 rounded-full bg-brand-200" style="animation-delay: 400ms" />
                                <span class="animate-steam h-2.5 w-0.5 rounded-full bg-brand-200" style="animation-delay: 800ms" />
                            </span>
                        </div>
                        <div class="animate-float absolute -bottom-4 -right-3 z-10 hidden items-center gap-2 rounded-xl border border-line bg-raised px-3 py-2 text-[11px] font-semibold text-ink shadow-lift sm:inline-flex" style="animation-delay: 1.2s">
                            <CheckCircle2 class="size-3.5 text-brand-600 dark:text-brand-400" />
                            Stock mis à jour
                        </div>

                        <div class="overflow-hidden rounded-2xl border border-white/15 bg-raised shadow-lift">
                            <div class="flex items-center gap-1.5 border-b border-line/80 px-4 py-3">
                                <span class="size-2.5 rounded-full bg-rose-400/70" />
                                <span class="size-2.5 rounded-full bg-accent-400/80" />
                                <span class="size-2.5 rounded-full bg-brand-400/80" />
                                <span class="ml-3 truncate text-[11px] text-muted">resto-manager.app / tableau de bord</span>
                            </div>

                            <div class="grid gap-4 p-4 sm:grid-cols-[120px_1fr] sm:p-5">
                                <div class="hidden space-y-1.5 sm:block">
                                    <div class="rounded-lg bg-brand-700 px-2.5 py-2 text-[11px] font-semibold text-white">Tableau de bord</div>
                                    <div class="rounded-lg px-2.5 py-2 text-[11px] text-muted">Commandes</div>
                                    <div class="rounded-lg px-2.5 py-2 text-[11px] text-muted">Caisse</div>
                                    <div class="rounded-lg px-2.5 py-2 text-[11px] text-muted">Stocks</div>
                                    <div class="rounded-lg px-2.5 py-2 text-[11px] text-muted">Livraisons</div>
                                </div>

                                <div class="space-y-3">
                                    <div class="grid grid-cols-3 gap-2">
                                        <div v-for="label in ['Ventes', 'En stock', 'À livrer']" :key="label" class="rounded-xl border border-line bg-raised p-3">
                                            <p class="text-[10px] font-semibold uppercase tracking-wide text-muted">{{ label }}</p>
                                            <div class="mt-2 h-2 w-3/4 rounded-full bg-brand-200 dark:bg-brand-800" />
                                            <div class="mt-1.5 h-2 w-1/2 rounded-full bg-muted-surface" />
                                        </div>
                                    </div>

                                    <div class="rounded-xl border border-line bg-raised p-3">
                                        <div class="flex items-center justify-between">
                                            <p class="text-[11px] font-semibold text-ink">Suivi de l’activité</p>
                                            <span class="text-[10px] text-muted">Aujourd’hui</span>
                                        </div>
                                        <div class="mt-3 flex h-20 items-end gap-1.5">
                                            <div
                                                v-for="height in [38, 62, 45, 78, 54, 88, 70]"
                                                :key="height"
                                                class="flex-1 rounded-t bg-brand-500/70"
                                                :style="{ height: `${height}%` }"
                                            />
                                        </div>
                                    </div>

                                    <div class="flex items-center gap-2 rounded-xl border border-line bg-muted-surface/50 p-3">
                                        <CheckCircle2 class="size-4 shrink-0 text-brand-600 dark:text-brand-400" />
                                        <p class="text-[11px] text-muted">Chaque vente met à jour le stock et la caisse.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <p class="mt-3 text-center text-[11px] text-sidebar-muted">Aperçu d’interface — illustration</p>
                    </div>
                </div>
            </section>

            <!-- Points forts -->
            <section class="border-b border-line/80 bg-raised">
                <div class="mx-auto grid max-w-7xl gap-6 px-5 py-10 sm:grid-cols-2 sm:px-8 lg:grid-cols-4">
                    <div v-for="item in highlights" :key="item.title" class="flex items-start gap-3">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700 dark:bg-brand-950/40 dark:text-brand-300">
                            <component :is="item.icon" class="size-[18px]" />
                        </span>
                        <div>
                            <p class="text-[13px] font-semibold text-ink">{{ item.title }}</p>
                            <p class="mt-0.5 text-[13px] leading-5 text-muted">{{ item.text }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Applications -->
            <section id="applications" class="mx-auto max-w-7xl scroll-mt-20 px-5 py-16 sm:px-8 lg:py-24">
                <div class="max-w-2xl">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Applications</p>
                    <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                        Tout ce qu’il faut pour <em class="not-italic text-brand-700 dark:text-brand-400">faire tourner</em> la boutique
                    </h2>
                    <p class="mt-4 text-[15px] leading-7 text-muted">
                        Chaque application parle aux autres : une vente met à jour le stock, la caisse et vos chiffres,
                        sans rien ressaisir.
                    </p>
                </div>

                <div class="mt-10 flex flex-wrap gap-2">
                    <span
                        v-for="application in applications"
                        :key="application"
                        class="inline-flex items-center gap-2 rounded-full border border-line bg-raised px-3.5 py-2 text-[13px] font-medium text-ink shadow-soft"
                    >
                        <CheckCircle2 class="size-3.5 text-brand-600 dark:text-brand-400" />
                        {{ application }}
                    </span>
                </div>

                <div class="mt-10 grid gap-5 lg:grid-cols-2">
                    <div class="rounded-2xl border border-line bg-muted-surface/50 p-6">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-muted">Sans Resto Manager</p>
                        <h3 class="mt-2 font-display text-lg font-semibold text-ink">
                            Un cahier pour les ventes, un fichier pour le stock, un téléphone pour les livreurs…
                        </h3>
                        <ul class="mt-5 space-y-3">
                            <li v-for="item in withoutTool" :key="item" class="flex items-start gap-3 text-sm leading-6 text-muted">
                                <span class="mt-2 size-1.5 shrink-0 rounded-full bg-line-strong" />
                                {{ item }}
                            </li>
                        </ul>
                    </div>

                    <div class="rounded-2xl border border-brand-200 bg-brand-50/60 p-6 dark:border-brand-900/60 dark:bg-brand-950/20">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-700 dark:text-brand-400">Avec Resto Manager</p>
                        <h3 class="mt-2 font-display text-lg font-semibold text-ink">
                            Chaque vente met à jour le stock, la caisse et vos chiffres, automatiquement.
                        </h3>
                        <ul class="mt-5 space-y-3">
                            <li v-for="item in withTool" :key="item" class="flex items-start gap-3 text-sm leading-6 text-ink">
                                <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-brand-600 dark:text-brand-400" />
                                {{ item }}
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Fonctionnalités -->
            <section id="fonctions" class="scroll-mt-20 border-y border-line/80 bg-raised">
                <div class="mx-auto max-w-7xl px-5 py-16 sm:px-8 lg:py-24">
                    <div class="max-w-2xl">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Fonctionnalités</p>
                        <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                            Gagnez du temps sur <em class="not-italic text-brand-700 dark:text-brand-400">chaque vente</em>
                        </h2>
                    </div>

                    <div class="mt-10 grid gap-5 lg:grid-cols-3">
                        <article v-for="card in featureCards" :key="card.title" class="flex flex-col rounded-2xl border border-line bg-surface p-6 shadow-soft">
                            <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-brand-700 dark:text-brand-400">{{ card.eyebrow }}</p>
                            <span class="mt-4 grid size-11 place-items-center rounded-xl bg-brand-700 text-brand-50 dark:bg-brand-500 dark:text-brand-950">
                                <component :is="card.icon" class="size-5" />
                            </span>
                            <h3 class="mt-4 font-display text-lg font-semibold text-ink">{{ card.title }}</h3>
                            <p class="mt-2 text-[13px] leading-6 text-muted">{{ card.text }}</p>
                            <ul class="mt-5 space-y-2 border-t border-line/80 pt-4">
                                <li v-for="bullet in card.bullets" :key="bullet" class="flex items-start gap-2 text-[13px] leading-5 text-ink">
                                    <CheckCircle2 class="mt-0.5 size-3.5 shrink-0 text-brand-600 dark:text-brand-400" />
                                    {{ bullet }}
                                </li>
                            </ul>
                        </article>
                    </div>

                    <div class="mt-12 grid gap-5 sm:grid-cols-2">
                        <div v-for="(item, index) in moreFeatures" :key="item.title" class="flex gap-4 rounded-2xl border border-line bg-surface p-5">
                            <span class="font-display text-sm font-semibold text-brand-700 dark:text-brand-400">0{{ index + 1 }}</span>
                            <div>
                                <h3 class="font-display text-[15px] font-semibold text-ink">{{ item.title }}</h3>
                                <p class="mt-1 text-[13px] leading-6 text-muted">{{ item.text }}</p>
                            </div>
                            <component :is="item.icon" class="ml-auto size-[18px] shrink-0 text-muted" />
                        </div>
                    </div>
                </div>
            </section>

            <!-- Présentation animée -->
            <ExplainerVideo :trial-url="trialUrl" />

            <!-- Boutique -->
            <section id="boutique" class="mx-auto max-w-7xl scroll-mt-20 px-5 py-16 sm:px-8 lg:py-24">
                <div class="flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between">
                    <div class="max-w-2xl">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Boutique</p>
                        <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                            Le matériel qui va <em class="not-italic text-brand-700 dark:text-brand-400">avec le logiciel</em>
                        </h2>
                        <p class="mt-4 text-[15px] leading-7 text-muted">
                            Imprimantes de tickets, scanners de codes-barres, rouleaux : testés avec Resto Manager, livrés gratuitement.
                        </p>
                    </div>
                    <a href="#demarrage" class="inline-flex h-11 shrink-0 items-center gap-2 rounded-xl border border-line bg-raised px-4 text-[13px] font-semibold text-ink shadow-soft transition hover:bg-muted-surface">
                        Découvrir le démarrage
                        <ArrowRight class="size-4" />
                    </a>
                </div>

                <div class="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <article v-for="item in shopItems" :key="item.name" class="rounded-2xl border border-line bg-raised p-5 shadow-soft">
                        <span class="grid size-11 place-items-center rounded-xl bg-muted-surface text-brand-700 dark:text-brand-400">
                            <component :is="item.icon" class="size-5" />
                        </span>
                        <p class="mt-4 text-[10px] font-semibold uppercase tracking-[0.14em] text-muted">{{ item.category }}</p>
                        <h3 class="mt-1 text-[13px] font-semibold leading-5 text-ink">{{ item.name }}</h3>
                        <p class="mt-3 font-display text-[15px] font-semibold text-brand-700 dark:text-brand-400">{{ item.price }}</p>
                    </article>
                </div>
            </section>

            <!-- Nos atouts -->
            <section id="local" class="scroll-mt-20 border-y border-line/80 bg-raised">
                <div class="mx-auto max-w-7xl px-5 py-16 sm:px-8 lg:py-24">
                    <div class="max-w-2xl">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Nos atouts</p>
                        <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                            Pensé pour la réalité des <em class="not-italic text-brand-700 dark:text-brand-400">entreprises ivoiriennes</em>
                        </h2>
                        <p class="mt-4 text-[15px] leading-7 text-muted">
                            Contrairement aux solutions génériques, Resto Manager répond aux besoins des entreprises d’ici.
                        </p>
                    </div>

                    <div class="mt-10 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                        <div v-for="item in strengths" :key="item.title" class="rounded-2xl border border-line bg-surface p-5">
                            <component :is="item.icon" class="size-5 text-brand-700 dark:text-brand-400" />
                            <h3 class="mt-4 text-[14px] font-semibold text-ink">{{ item.title }}</h3>
                            <p class="mt-2 text-[13px] leading-6 text-muted">{{ item.text }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Démarrage -->
            <section id="demarrage" class="mx-auto max-w-7xl scroll-mt-20 px-5 py-16 sm:px-8 lg:py-24">
                <div class="max-w-2xl">
                    <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-700 dark:text-brand-400">Démarrage</p>
                    <h2 class="mt-3 text-balance font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                        Trois étapes, et vous <em class="not-italic text-brand-700 dark:text-brand-400">vendez</em>
                    </h2>
                </div>

                <div class="mt-10 grid gap-5 md:grid-cols-3">
                    <article v-for="step in steps" :key="step.number" class="relative rounded-2xl border border-line bg-raised p-6 shadow-soft">
                        <span class="font-display text-3xl font-semibold text-brand-200 dark:text-brand-900">{{ step.number }}</span>
                        <component :is="step.icon" class="mt-4 size-5 text-brand-700 dark:text-brand-400" />
                        <h3 class="mt-3 font-display text-[15px] font-semibold text-ink">{{ step.title }}</h3>
                        <p class="mt-2 text-[13px] leading-6 text-muted">{{ step.text }}</p>
                    </article>
                </div>
            </section>

            <!-- Tarifs -->
            <section id="tarifs" class="scroll-mt-20 bg-sidebar text-sidebar-ink">
                <div class="relative overflow-hidden">
                    <div class="absolute inset-0 bg-grid opacity-60" aria-hidden="true" />
                    <div class="relative mx-auto max-w-7xl px-5 py-14 sm:px-8 lg:py-20">
                        <div class="mx-auto max-w-2xl text-center">
                            <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-brand-300">Tarifs</p>
                            <h2 class="mt-3 font-display text-3xl font-semibold tracking-tight text-white sm:text-4xl">
                                Tarification <em class="not-italic text-brand-300">transparente</em>
                            </h2>
                            <p class="mt-3 text-sm leading-6 text-sidebar-muted">
                                Trois formules en FCFA, sans surprise. Commencez gratuitement et changez de formule quand votre entreprise grandit.
                            </p>
                        </div>

                        <div class="mt-12 grid items-stretch gap-5 lg:grid-cols-3">
                            <article
                                v-for="tier in pricingTiers"
                                :key="tier.name"
                                class="relative flex flex-col rounded-2xl border p-6 text-ink shadow-soft"
                                :class="tier.featured ? 'border-brand-500 bg-brand-50 ring-1 ring-brand-500/40 dark:border-brand-400 dark:bg-brand-950/70 lg:-mt-3 lg:mb-3' : 'border-line/70 bg-raised'"
                            >
                                <span
                                    v-if="tier.featured"
                                    class="absolute -top-3 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-brand-500 px-3 py-1 text-[10px] font-semibold uppercase tracking-[0.14em] text-white shadow-lift"
                                >
                                    Le plus choisi
                                </span>

                                <h3 class="font-display text-lg font-semibold">{{ tier.name }}</h3>
                                <p class="mt-2 min-h-10 text-[13px] leading-5 text-muted">{{ tier.tagline }}</p>

                                <div class="mt-5 rounded-xl border border-line/70 bg-muted-surface/60 p-3">
                                    <p class="text-[10px] font-semibold uppercase tracking-[0.14em] text-muted">Limite d’utilisation</p>
                                    <p class="mt-1 text-[12px] font-semibold text-ink">{{ tier.limit }}</p>
                                </div>

                                <div class="mt-5 flex items-baseline gap-2 border-y border-line/70 py-4">
                                    <span class="font-display text-4xl font-semibold tracking-tight">{{ tier.price }}</span>
                                    <span class="text-[12px] text-muted">{{ tier.cadence }}</span>
                                </div>

                                <ul class="mt-5 flex-1 space-y-3">
                                    <li v-for="feature in tier.features" :key="feature" class="flex items-start gap-2.5 text-[13px] leading-5 text-ink">
                                        <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-brand-500 dark:text-brand-400" />
                                        {{ feature }}
                                    </li>
                                </ul>

                                <Link
                                    :href="trialUrl"
                                    class="mt-7 inline-flex h-11 items-center justify-center gap-2 rounded-xl px-4 text-[13px] font-semibold transition"
                                    :class="tier.featured ? 'bg-brand-500 text-white shadow-lift hover:bg-brand-600' : 'border border-line bg-raised text-ink shadow-soft hover:bg-muted-surface'"
                                >
                                    Essayer gratuitement
                                    <ArrowRight class="size-4" />
                                </Link>
                            </article>
                        </div>

                        <div class="mt-12 rounded-2xl border border-white/15 bg-white/[0.06] p-6 sm:p-8">
                            <h3 class="font-display text-lg font-semibold text-white">Inclus dans toutes les offres</h3>
                            <ul class="mt-5 grid gap-x-8 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
                                <li v-for="item in includedEverywhere" :key="item" class="flex items-start gap-2 text-[13px] leading-5 text-sidebar-muted">
                                    <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-brand-300" />
                                    {{ item }}
                                </li>
                            </ul>
                        </div>

                        <p class="mt-6 text-center text-[12px] text-sidebar-muted">
                            30 jours d’essai gratuit, sans carte bancaire. Résiliable à tout moment.
                        </p>
                    </div>
                </div>
            </section>

            <!-- Appel final -->
            <section class="mx-auto max-w-7xl px-5 py-16 text-center sm:px-8 lg:py-24">
                <Sparkles class="mx-auto size-6 text-brand-600 dark:text-brand-400" />
                <h2 class="mt-4 font-display text-3xl font-semibold tracking-tight text-ink sm:text-4xl">
                    Passez à une gestion plus simple.
                </h2>
                <p class="mx-auto mt-4 max-w-xl text-[15px] leading-7 text-muted">
                    Rejoignez les entreprises qui suivent leurs ventes, leur stock et leur caisse au même endroit.
                </p>
                <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                    <Link
                        :href="trialUrl"
                        class="inline-flex h-12 items-center gap-2 rounded-xl bg-brand-700 px-5 text-[15px] font-semibold text-white shadow-lift transition hover:bg-brand-800 dark:bg-brand-500 dark:text-brand-950 dark:hover:bg-brand-400"
                    >
                        Commencer l’essai gratuit
                        <ArrowRight class="size-4" />
                    </Link>
                    <Link
                        :href="loginUrl"
                        class="inline-flex h-12 items-center rounded-xl border border-line bg-raised px-5 text-[15px] font-semibold text-ink shadow-soft transition hover:bg-muted-surface"
                    >
                        J’ai déjà un compte
                    </Link>
                </div>
            </section>
        </main>
    </div>
</template>
