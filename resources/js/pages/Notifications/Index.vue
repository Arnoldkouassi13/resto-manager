<script setup lang="ts">
import { computed, watch } from 'vue';
import { Head, router, useForm, usePoll } from '@inertiajs/vue3';
import { Bell, CheckCheck, CircleAlert, CloudOff, Package, ReceiptText, Wallet } from '@lucide/vue';
import type { Component } from 'vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { formatDateTime } from '@/lib/utils';

interface NotificationRow {
    id: number;
    type: string;
    title: string;
    body: string | null;
    payload: Record<string, unknown>;
    is_read: boolean;
    at_label: string | null;
}

interface Props {
    notifications: NotificationRow[];
    preferences: Record<string, boolean>;
    unread_count: number;
    types: string[];
}

const props = defineProps<Props>();

const typeLabels: Record<string, string> = {
    order_ready: 'Commande prête',
    order_late: 'Commande en retard',
    stock_low: 'Stock faible',
    stock_out: 'Rupture de stock',
    cash_close: 'Caisse à clôturer',
    sync_error: 'Synchronisation',
};

const typeIcons: Record<string, Component> = {
    order_ready: ReceiptText,
    order_late: CircleAlert,
    stock_low: Package,
    stock_out: Package,
    cash_close: Wallet,
    sync_error: CloudOff,
};

const typeVariants: Record<string, 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand'> = {
    order_ready: 'success',
    order_late: 'warning',
    stock_low: 'warning',
    stock_out: 'danger',
    cash_close: 'info',
    sync_error: 'danger',
};

const preferenceForm = useForm<{ preferences: Record<string, boolean> }>({ preferences: {} });

watch(
    () => props.preferences,
    (value) => {
        preferenceForm.preferences = { ...value };
    },
    { immediate: true, deep: true },
);

const orderedTypes = computed(() => props.types.length > 0 ? props.types : Object.keys(typeLabels));

function toggleAll(enabled: boolean): void {
    for (const type of orderedTypes.value) {
        preferenceForm.preferences[type] = enabled;
    }
}

function savePreferences(): void {
    preferenceForm.post('/notifications/preferences', { preserveScroll: true });
}

function markRead(notification: NotificationRow): void {
    router.post(`/notifications/${notification.id}/read`, {}, { preserveScroll: true });
}

usePoll(
    5000,
    () => ({ only: ['notifications', 'unread_count'] }),
    { mode: 'rest', background: 'pause' },
);
</script>

<template>
    <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 px-4 py-8 sm:px-6 lg:px-8">
        <Head title="Notifications" />

        <PageHeader
            title="Notifications"
            eyebrow="Pilotage"
            description="Alertes opérationnelles de l’établissement actif, actualisées automatiquement toutes les 5 secondes."
        >
            <template #actions>
                <AppBadge :variant="props.unread_count > 0 ? 'warning' : 'neutral'" dot>
                    {{ props.unread_count }} non lue(s)
                </AppBadge>
            </template>
        </PageHeader>

        <div class="grid gap-6 lg:grid-cols-[1.6fr_1fr]">
            <AppCard
                title="Boîte de réception"
                :description="`${props.notifications.length} notification(s) récente(s)`"
                padding="none"
            >
                <div v-if="props.notifications.length > 0" class="divide-y divide-line/80">
                    <div
                        v-for="notification in props.notifications"
                        :key="notification.id"
                        class="flex items-start gap-3 px-5 py-4 sm:px-6"
                        :class="notification.is_read ? 'opacity-70' : ''"
                    >
                        <span class="mt-0.5 grid size-9 shrink-0 place-items-center rounded-xl bg-muted-surface text-muted">
                            <component :is="typeIcons[notification.type] ?? Bell" class="size-4" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="text-[13px] font-semibold text-ink">{{ notification.title }}</p>
                                <AppBadge :variant="typeVariants[notification.type] ?? 'neutral'">
                                    {{ typeLabels[notification.type] ?? notification.type }}
                                </AppBadge>
                            </div>
                            <p v-if="notification.body" class="mt-1 text-[12px] leading-5 text-muted">
                                {{ notification.body }}
                            </p>
                            <p class="mt-1.5 text-[10px] text-muted/80">
                                {{ formatDateTime(notification.at_label) }}
                            </p>
                        </div>
                        <AppButton
                            v-if="!notification.is_read"
                            size="sm"
                            variant="secondary"
                            :aria-label="`Marquer « ${notification.title} » comme lue`"
                            @click="markRead(notification)"
                        >
                            <template #icon><CheckCheck class="size-4" /></template>
                            Marquer lue
                        </AppButton>
                        <AppBadge v-else variant="neutral">Lue</AppBadge>
                    </div>
                </div>

                <EmptyState
                    v-else
                    :icon="Bell"
                    title="Aucune notification"
                    description="Les alertes opérationnelles apparaîtront ici dès qu’un état le justifie."
                />
            </AppCard>

            <AppCard
                title="Préférences"
                description="Les alertes désactivées ne sont plus matérialisées pour votre compte."
            >
                <form class="flex flex-col gap-4" @submit.prevent="savePreferences">
                    <div class="flex flex-wrap gap-2">
                        <AppButton type="button" size="sm" variant="ghost" @click="toggleAll(true)">
                            Tout activer
                        </AppButton>
                        <AppButton type="button" size="sm" variant="ghost" @click="toggleAll(false)">
                            Tout désactiver
                        </AppButton>
                    </div>

                    <label
                        v-for="type in orderedTypes"
                        :key="type"
                        class="flex items-center justify-between gap-3 rounded-xl border border-line px-3 py-2.5"
                    >
                        <span class="text-[13px] font-medium text-ink">
                            {{ typeLabels[type] ?? type }}
                        </span>
                        <input
                            v-model="preferenceForm.preferences[type]"
                            type="checkbox"
                            class="size-4 rounded border-line accent-brand-700"
                        />
                    </label>

                    <p v-if="preferenceForm.errors.preferences" class="text-xs text-rose-600">
                        {{ preferenceForm.errors.preferences }}
                    </p>

                    <AppButton type="submit" :loading="preferenceForm.processing">
                        Enregistrer les préférences
                    </AppButton>
                </form>
            </AppCard>
        </div>
    </div>
</template>
