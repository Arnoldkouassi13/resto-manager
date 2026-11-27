<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { CheckCheck, CircleAlert, Plus, RefreshCw, RotateCcw, Trash2, WifiOff } from '@lucide/vue';
import {
    type CachedProduct,
    type OfflineSale,
    cacheCatalog,
    deleteSale,
    listSales,
    saveSale,
} from '@/offline/database';
import {
    type SyncConflict,
    type SyncOutcome,
    applyOutcome,
    postSale,
    syncSales,
} from '@/offline/queue';
import { generateUuid } from '@/offline/uuid';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { cn } from '@/lib/utils';

interface Props {
    context: {
        tenant_id: number;
        establishment_id: number;
        currency_code: string;
    };
    catalog: CachedProduct[];
    offline: {
        sale_ttl_hours: number;
        max_clock_drift_seconds: number;
    };
    can: {
        sync: boolean;
    };
}

const props = defineProps<Props>();

const sales = ref<OfflineSale[]>([]);
const products = ref<CachedProduct[]>(props.catalog);
const selectedProductId = ref<number | null>(props.catalog[0]?.product_id ?? null);
const quantity = ref<number>(1);
const busy = ref(false);
const notice = ref<string | null>(null);
const outcomes = ref<SyncOutcome[]>([]);

const catalogOptions = computed(() => products.value.map((product) => ({
    value: product.product_id,
    label: `${product.name}${product.sku ? ` (${product.sku})` : ''}`,
})));

const selectedProduct = computed(() => products.value.find(
    (product) => product.product_id === selectedProductId.value,
) ?? null);

const pendingCount = computed(() => sales.value.filter(
    (sale) => sale.status === 'pending' || sale.status === 'failed' || sale.status === 'conflict',
).length);

const statusVariants: Record<OfflineSale['status'], 'neutral' | 'success' | 'warning' | 'danger' | 'info'> = {
    pending: 'warning',
    synced: 'success',
    conflict: 'danger',
    failed: 'info',
};

function outcomeFor(key: string): SyncOutcome | undefined {
    return outcomes.value.find((outcome) => outcome.idempotency_key === key);
}

function conflictsFor(key: string): SyncConflict[] {
    return outcomeFor(key)?.conflicts ?? [];
}

async function refreshSales(): Promise<void> {
    sales.value = await listSales();
}

onMounted(async () => {
    try {
        await cacheCatalog(`${props.context.tenant_id}:${props.context.establishment_id}`, props.catalog);
        await refreshSales();
    } catch (error) {
        notice.value = error instanceof Error ? error.message : 'Stockage local indisponible.';
    }
});

async function createDraft(): Promise<void> {
    const product = selectedProduct.value;

    if (!product) {
        notice.value = 'Sélectionnez un produit du catalogue.';
        return;
    }

    if (!Number.isFinite(quantity.value) || quantity.value <= 0) {
        notice.value = 'La quantité doit être supérieure à zéro.';
        return;
    }

    const uuid = generateUuid();
    const timestamp = new Date().toISOString();

    try {
        await saveSale({
            idempotency_key: uuid,
            uuid,
            tenant_id: props.context.tenant_id,
            establishment_id: props.context.establishment_id,
            currency_code: props.context.currency_code,
            client_created_at: timestamp,
            lines: [{
                product_id: product.product_id,
                quantity: quantity.value,
                unit_price_minor: product.unit_price_minor,
            }],
            status: 'pending',
            created_at: timestamp,
            updated_at: timestamp,
            last_error: null,
            result: null,
        });

        await refreshSales();
        notice.value = `Vente ${uuid} préparée hors ligne. Aucun stock consommé avant synchronisation.`;
    } catch (error) {
        notice.value = error instanceof Error ? error.message : 'Enregistrement hors ligne impossible.';
    }
}

async function syncAll(): Promise<void> {
    const pending = sales.value.filter(
        (sale) => sale.status === 'pending' || sale.status === 'failed' || sale.status === 'conflict',
    );

    if (pending.length === 0) {
        notice.value = 'Aucune vente en attente de synchronisation.';
        return;
    }

    busy.value = true;
    notice.value = null;

    try {
        const result = await syncSales(pending, props.context);
        outcomes.value = result.outcomes;
        sales.value = result.sales;
        const conflicts = result.outcomes.filter((outcome) => !outcome.ok && outcome.status === 409).length;
        const replays = result.outcomes.filter((outcome) => outcome.replayed).length;
        notice.value = `${result.outcomes.length} vente(s) traitée(s), ${replays} rejeu(x) sans doublon, ${conflicts} conflit(s).`;
    } catch (error) {
        notice.value = error instanceof Error ? error.message : 'Synchronisation impossible.';
    } finally {
        busy.value = false;
    }
}

async function replay(sale: OfflineSale): Promise<void> {
    busy.value = true;
    notice.value = null;

    try {
        const outcome = await postSale(sale, props.context);
        const updated = await applyOutcome(sale, outcome);
        outcomes.value = [outcome, ...outcomes.value.filter((item) => item.idempotency_key !== sale.idempotency_key)];
        sales.value = sales.value.map((item) => item.idempotency_key === updated.idempotency_key ? updated : item);
        notice.value = outcome.replayed
            ? 'Rejeu idempotent : aucune vente supplémentaire créée.'
            : outcome.message;
    } catch (error) {
        notice.value = error instanceof Error ? error.message : 'Rejeu impossible.';
    } finally {
        busy.value = false;
    }
}

async function removeDraft(sale: OfflineSale): Promise<void> {
    if (sale.status === 'synced') {
        return;
    }

    await deleteSale(sale.idempotency_key);
    await refreshSales();
    notice.value = 'Vente hors ligne supprimée.';
}

function goToSales(): void {
    router.visit('/sales');
}
</script>

<template>
    <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-8 sm:px-6 lg:px-8">
        <Head title="Mode hors ligne" />

        <PageHeader
            title="Mode hors ligne"
            eyebrow="Continuité de service"
            description="Préparez des ventes localement dans IndexedDB, puis rejetez-les avec une clé d’idempotence stable. Le stock n’est consommé qu’à la validation en caisse."
        >
            <template #actions>
                <AppBadge :variant="pendingCount > 0 ? 'warning' : 'neutral'" dot>
                    {{ pendingCount }} en attente
                </AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="notice"
            class="rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-[12px] font-medium text-brand-900 dark:border-brand-900/60 dark:bg-brand-950/30 dark:text-brand-200"
            role="status"
        >
            {{ notice }}
        </div>

        <div class="grid gap-6 lg:grid-cols-[1fr_1.5fr]">
            <div class="flex flex-col gap-6">
                <AppCard title="Préparer une vente" description="Le prix affiché sert uniquement à détecter un conflit ; le serveur recalcule le montant.">
                    <div class="flex flex-col gap-4">
                        <AppSelect
                            v-model="selectedProductId"
                            label="Produit"
                            :options="catalogOptions"
                            placeholder="Choisir un produit"
                        />
                        <AppInput
                            v-model.number="quantity"
                            label="Quantité"
                            type="number"
                            inputmode="numeric"
                        />
                        <p v-if="selectedProduct" class="text-[12px] text-muted">
                            Prix indicatif : {{ selectedProduct.unit_price_minor === null ? '—' : formatCurrency(selectedProduct.unit_price_minor, props.context.currency_code) }}
                        </p>
                        <AppButton :loading="busy" @click="createDraft">
                            <template #icon><Plus class="size-4" /></template>
                            Créer le brouillon local
                        </AppButton>
                    </div>
                </AppCard>

                <AppCard title="Synchronisation" description="Rejouer les ventes avec la même clé ne crée jamais de doublon.">
                    <div class="flex flex-col gap-3">
                        <div class="rounded-xl border border-line bg-muted-surface/50 px-3 py-2.5 text-[12px] leading-5 text-muted">
                            <p><strong class="text-ink">TTL local :</strong> {{ props.offline.sale_ttl_hours }} h</p>
                            <p><strong class="text-ink">Dérive horloge tolérée :</strong> {{ props.offline.max_clock_drift_seconds }} s</p>
                            <p><strong class="text-ink">Droits :</strong> {{ props.can.sync ? 'rejeu et lecture autorisés' : 'lecture seule (sales.create absent)' }}</p>
                        </div>
                        <AppButton variant="secondary" :loading="busy" :disabled="!props.can.sync" @click="syncAll">
                            <template #icon><RefreshCw class="size-4" /></template>
                            Synchroniser la file
                        </AppButton>
                        <AppButton variant="ghost" @click="goToSales">
                            Ouvrir la caisse
                        </AppButton>
                    </div>
                </AppCard>
            </div>

            <AppCard
                title="File d’attente locale"
                :description="`${sales.length} vente(s) conservée(s) sur cet appareil`"
                padding="none"
            >
                <div v-if="sales.length > 0" class="divide-y divide-line/80">
                    <div v-for="sale in sales" :key="sale.idempotency_key" class="flex flex-col gap-3 px-5 py-4 sm:px-6">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate font-mono text-[12px] font-semibold text-ink">
                                    {{ sale.idempotency_key }}
                                </p>
                                <p class="mt-1 text-[11px] text-muted">
                                    {{ formatDateTime(sale.client_created_at) }} · {{ sale.lines.length }} ligne(s)
                                </p>
                                <p v-if="sale.result" class="mt-1 text-[11px] text-muted">
                                    Vente {{ sale.result.number }} · {{ formatCurrency(sale.result.total_minor, sale.result.currency_code) }}
                                </p>
                                <p v-if="sale.last_error" class="mt-1 text-[11px] text-rose-600">
                                    {{ sale.last_error }}
                                </p>
                            </div>
                            <AppBadge :variant="statusVariants[sale.status]" dot>
                                {{ sale.status }}
                            </AppBadge>
                        </div>

                        <div
                            v-if="outcomeFor(sale.idempotency_key)?.replayed"
                            class="flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-300"
                        >
                            <CheckCheck class="size-3.5" />
                            replayed: true — rejeu sans doublon
                        </div>

                        <div
                            v-if="conflictsFor(sale.idempotency_key).length > 0"
                            class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5 text-[11px] text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/30 dark:text-rose-300"
                        >
                            <p class="flex items-center gap-1.5 font-semibold">
                                <CircleAlert class="size-3.5" />
                                Conflit détecté
                            </p>
                            <ul class="mt-1 list-inside list-disc">
                                <li v-for="conflict in conflictsFor(sale.idempotency_key)" :key="conflict.field">
                                    {{ conflict.message }}
                                    <span v-if="conflict.client !== undefined || conflict.server !== undefined">
                                        (client : {{ conflict.client ?? '—' }} / serveur : {{ conflict.server ?? '—' }})
                                    </span>
                                </li>
                            </ul>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <AppButton
                                size="sm"
                                variant="secondary"
                                :loading="busy"
                                :disabled="!props.can.sync"
                                @click="replay(sale)"
                            >
                                <template #icon><RotateCcw class="size-3.5" /></template>
                                Rejouer
                            </AppButton>
                            <AppButton
                                v-if="sale.status !== 'synced'"
                                size="sm"
                                variant="ghost"
                                @click="removeDraft(sale)"
                            >
                                <template #icon><Trash2 class="size-3.5" /></template>
                                Supprimer
                            </AppButton>
                        </div>
                    </div>
                </div>

                <EmptyState
                    v-else
                    :icon="WifiOff"
                    title="File vide"
                    description="Créez un brouillon local pour le synchroniser plus tard, même si le réseau est indisponible."
                />
            </AppCard>
        </div>

        <p :class="cn('text-[11px] text-muted')">
            Le Service Worker met uniquement en cache les ressources statiques. Aucune page authentifiée n’est stockée hors ligne.
        </p>
    </div>
</template>
