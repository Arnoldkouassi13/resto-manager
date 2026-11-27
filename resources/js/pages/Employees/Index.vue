<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Pencil, Search, UserRound, UsersRound } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';
import { formatDate } from '@/lib/utils';

type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface EmployeeRow {
    id: number;
    employee_number: string;
    name: string;
    position: string | null;
    email: string | null;
    phone: string | null;
    hired_at: string | null;
    left_at: string | null;
    status: string;
    user_id: number | null;
}

interface Option {
    value: string | number;
    label: string;
}

const props = defineProps<{
    employees: EmployeeRow[];
    users: Option[];
    filters: { q: string };
    summary: { total: number; active: number; inactive: number };
    can: { manage: boolean };
}>();

const editingId = ref<number | null>(null);

const searchForm = useForm({ q: props.filters.q });
const employeeForm = useForm({
    employee_number: '',
    name: '',
    position: '',
    email: '',
    phone: '',
    hired_at: '',
    left_at: '',
    status: 'active',
    user_id: '' as string | number,
});

const statusOptions = [
    { value: 'active', label: 'Actif' },
    { value: 'inactive', label: 'Inactif' },
];

const userOptions = computed<Option[]>(() => [
    { value: '', label: 'Aucun compte lié' },
    ...props.users,
]);

function statusVariant(status: string): BadgeVariant {
    return status === 'active' ? 'success' : 'neutral';
}

function submitSearch(): void {
    searchForm.get('/employees', { preserveState: true, preserveScroll: true });
}

function startEdit(employee: EmployeeRow): void {
    editingId.value = employee.id;
    employeeForm.employee_number = employee.employee_number;
    employeeForm.name = employee.name;
    employeeForm.position = employee.position ?? '';
    employeeForm.email = employee.email ?? '';
    employeeForm.phone = employee.phone ?? '';
    employeeForm.hired_at = employee.hired_at ?? '';
    employeeForm.left_at = employee.left_at ?? '';
    employeeForm.status = employee.status;
    employeeForm.user_id = employee.user_id ?? '';
}

function resetEdit(): void {
    editingId.value = null;
    employeeForm.reset();
}

function submitEmployee(): void {
    employeeForm.transform((data) => ({
        ...data,
        position: data.position || null,
        email: data.email || null,
        phone: data.phone || null,
        hired_at: data.hired_at || null,
        left_at: data.left_at || null,
        user_id: data.user_id === '' || data.user_id === null ? null : Number(data.user_id),
    }));

    if (editingId.value === null) {
        employeeForm.post('/employees', { preserveScroll: true, onSuccess: () => employeeForm.reset() });
        return;
    }

    employeeForm.put(`/employees/${editingId.value}`, {
        preserveScroll: true,
        onSuccess: resetEdit,
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Employés" />

        <PageHeader
            eyebrow="Organisation"
            title="Employés"
            description="Dossiers du personnel de l’établissement actif. Chaque mutation est tracée dans le journal d’audit."
        />

        <div class="grid gap-4 sm:grid-cols-3">
            <StatCard label="Dossiers visibles" :value="props.summary.total" :icon="UsersRound" />
            <StatCard label="Actifs" :value="props.summary.active" tone="accent" :icon="UserRound" />
            <StatCard label="Inactifs" :value="props.summary.inactive" tone="neutral" />
        </div>

        <AppCard v-if="props.can.manage" :title="editingId === null ? 'Nouvel employé' : 'Modifier le dossier'" description="Le matricule est unique dans l’entreprise.">
            <form class="space-y-5" @submit.prevent="submitEmployee">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <AppInput v-model="employeeForm.employee_number" label="Matricule" required :error="employeeForm.errors.employee_number" />
                    <AppInput v-model="employeeForm.name" label="Nom complet" required :error="employeeForm.errors.name" />
                    <AppInput v-model="employeeForm.position" label="Poste" :error="employeeForm.errors.position" />
                    <AppInput v-model="employeeForm.email" label="E-mail" type="email" :error="employeeForm.errors.email" />
                    <AppInput v-model="employeeForm.phone" label="Téléphone" :error="employeeForm.errors.phone" />
                    <AppInput v-model="employeeForm.hired_at" label="Embauche" type="date" :error="employeeForm.errors.hired_at" />
                    <AppInput v-model="employeeForm.left_at" label="Départ" type="date" :error="employeeForm.errors.left_at" />
                    <AppSelect v-model="employeeForm.status" label="Statut" :options="statusOptions" :error="employeeForm.errors.status" />
                    <AppSelect v-model="employeeForm.user_id" label="Compte utilisateur" :options="userOptions" :error="employeeForm.errors.user_id" />
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <AppButton type="submit" :loading="employeeForm.processing">
                        {{ editingId === null ? 'Créer l’employé' : 'Enregistrer' }}
                    </AppButton>
                    <AppButton v-if="editingId !== null" type="button" variant="secondary" @click="resetEdit">Annuler</AppButton>
                </div>
            </form>
        </AppCard>

        <AppCard title="Dossiers du personnel" padding="none">
            <template #actions>
                <form class="flex items-center gap-2" @submit.prevent="submitSearch">
                    <AppInput v-model="searchForm.q" aria-label="Rechercher un employé" placeholder="Matricule, nom ou poste" :error="searchForm.errors.q">
                        <template #leading><Search class="size-4" /></template>
                    </AppInput>
                    <AppButton type="submit" size="sm" variant="secondary">Rechercher</AppButton>
                </form>
            </template>

            <EmptyState v-if="props.employees.length === 0" :icon="UsersRound" title="Aucun employé" description="Créez un dossier pour commencer à enregistrer les présences." />
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[960px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Matricule</th>
                            <th class="px-4 py-3 font-semibold">Employé</th>
                            <th class="px-4 py-3 font-semibold">Poste</th>
                            <th class="px-4 py-3 font-semibold">Contact</th>
                            <th class="px-4 py-3 font-semibold">Embauche</th>
                            <th class="px-4 py-3 font-semibold">Statut</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        <tr v-for="employee in props.employees" :key="employee.id" class="hover:bg-muted-surface/40">
                            <td class="px-5 py-3 font-mono text-xs font-semibold text-ink sm:px-6">{{ employee.employee_number }}</td>
                            <td class="px-4 py-3 font-medium text-ink">{{ employee.name }}</td>
                            <td class="px-4 py-3 text-muted">{{ employee.position ?? '—' }}</td>
                            <td class="px-4 py-3 text-muted">{{ employee.email ?? employee.phone ?? '—' }}</td>
                            <td class="px-4 py-3 text-muted">{{ formatDate(employee.hired_at) }}</td>
                            <td class="px-4 py-3"><AppBadge :variant="statusVariant(employee.status)" dot>{{ employee.status === 'active' ? 'Actif' : 'Inactif' }}</AppBadge></td>
                            <td class="px-5 py-3 text-right sm:px-6">
                                <AppButton v-if="props.can.manage" type="button" size="sm" variant="ghost" @click="startEdit(employee)">
                                    <template #icon><Pencil class="size-4" /></template>
                                    Modifier
                                </AppButton>
                                <span v-else class="text-xs text-muted">Lecture seule</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppCard>
    </div>
</template>
