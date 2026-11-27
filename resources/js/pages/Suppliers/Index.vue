<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Check, Handshake, Plus } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

interface Supplier {
    id: number;
    name: string;
    code: string | null;
    contact_name: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    is_active: boolean;
}

const props = defineProps<{
    suppliers: Supplier[];
    can: { view: boolean; manage: boolean };
}>();

const editingSupplierId = ref<number | null>(null);

const supplierForm = useForm({
    name: '',
    code: '',
    contact_name: '',
    email: '',
    phone: '',
    address: '',
    is_active: true,
});

const firstError = computed<string | null>(() => {
    const errors = Object.values(supplierForm.errors).filter(
        (error): error is string => typeof error === 'string' && error.length > 0,
    );

    return errors[0] ?? null;
});

function editSupplier(supplier: Supplier): void {
    editingSupplierId.value = supplier.id;
    supplierForm.name = supplier.name;
    supplierForm.code = supplier.code ?? '';
    supplierForm.contact_name = supplier.contact_name ?? '';
    supplierForm.email = supplier.email ?? '';
    supplierForm.phone = supplier.phone ?? '';
    supplierForm.address = supplier.address ?? '';
    supplierForm.is_active = supplier.is_active;
}

function submitSupplier(): void {
    const onSuccess = () => {
        editingSupplierId.value = null;
        supplierForm.reset();
    };

    if (editingSupplierId.value !== null) {
        supplierForm.put(`/suppliers/${editingSupplierId.value}`, { preserveScroll: true, onSuccess });
        return;
    }

    supplierForm.post('/suppliers', { preserveScroll: true, onSuccess });
}

function cancelEdit(): void {
    editingSupplierId.value = null;
    supplierForm.reset();
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Fournisseurs" />

        <PageHeader
            eyebrow="Exploitation"
            title="Fournisseurs"
            description="Référentiel des fournisseurs utilisé pour les bons de commande et les réceptions."
        >
            <template #actions>
                <AppBadge variant="brand" dot>{{ props.suppliers.filter((supplier) => supplier.is_active).length }} actif(s)</AppBadge>
            </template>
        </PageHeader>

        <div
            v-if="firstError"
            class="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-300"
            role="alert"
        >
            {{ firstError }}
        </div>

        <AppCard title="Fournisseurs" description="Fiches contact et coordonnées, sans suppression." padding="none">
            <div v-if="props.suppliers.length > 0" class="divide-y divide-line/80">
                <div v-for="supplier in props.suppliers" :key="supplier.id" class="flex flex-wrap items-center gap-3 px-5 py-3 sm:px-6">
                    <Handshake class="size-4 shrink-0 text-muted" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-semibold text-ink">{{ supplier.name }}</p>
                        <p class="text-[11px] text-muted">
                            {{ supplier.code ?? 'sans code' }}
                            <template v-if="supplier.contact_name"> · {{ supplier.contact_name }}</template>
                            <template v-if="supplier.email"> · {{ supplier.email }}</template>
                            <template v-if="supplier.phone"> · {{ supplier.phone }}</template>
                            <template v-if="supplier.address"> · {{ supplier.address }}</template>
                        </p>
                    </div>
                    <AppBadge :variant="supplier.is_active ? 'success' : 'neutral'" dot>
                        {{ supplier.is_active ? 'Actif' : 'Inactif' }}
                    </AppBadge>
                    <AppButton size="sm" variant="ghost" :disabled="!props.can.manage" @click="editSupplier(supplier)">Modifier</AppButton>
                </div>
            </div>
            <EmptyState v-else :icon="Handshake" title="Aucun fournisseur" description="Ajoutez un fournisseur pour passer vos premières commandes." />

            <div class="grid gap-4 border-t border-line/80 p-5 sm:p-6 xl:grid-cols-3">
                <AppInput v-model="supplierForm.name" label="Nom" :error="supplierForm.errors.name" :disabled="!props.can.manage" />
                <AppInput v-model="supplierForm.code" label="Code" :error="supplierForm.errors.code" :disabled="!props.can.manage" />
                <AppInput v-model="supplierForm.contact_name" label="Contact" :error="supplierForm.errors.contact_name" :disabled="!props.can.manage" />
                <AppInput v-model="supplierForm.email" type="email" label="E-mail" :error="supplierForm.errors.email" :disabled="!props.can.manage" />
                <AppInput v-model="supplierForm.phone" label="Téléphone" :error="supplierForm.errors.phone" :disabled="!props.can.manage" />
                <AppInput v-model="supplierForm.address" label="Adresse" :error="supplierForm.errors.address" :disabled="!props.can.manage" />
                <label class="flex items-center gap-2 text-[13px] font-medium text-ink">
                    <input v-model="supplierForm.is_active" type="checkbox" class="size-4 rounded border-line" :disabled="!props.can.manage" />
                    Fournisseur actif
                </label>
                <div class="flex items-end gap-2 sm:col-span-2 xl:col-span-3">
                    <AppButton size="sm" :loading="supplierForm.processing" :disabled="!props.can.manage" @click="submitSupplier">
                        <template #icon>
                            <Check v-if="editingSupplierId !== null" class="size-4" />
                            <Plus v-else class="size-4" />
                        </template>
                        {{ editingSupplierId !== null ? 'Mettre à jour' : 'Ajouter le fournisseur' }}
                    </AppButton>
                    <AppButton v-if="editingSupplierId !== null" size="sm" variant="ghost" @click="cancelEdit">
                        Annuler
                    </AppButton>
                </div>
            </div>
        </AppCard>
    </div>
</template>
