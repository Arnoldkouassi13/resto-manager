<script setup lang="ts">
import { computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { CalendarCheck2, Clock3, Search, UserCheck, UserMinus } from '@lucide/vue';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppCard from '@/components/AppCard.vue';
import AppInput from '@/components/AppInput.vue';
import AppSelect from '@/components/AppSelect.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import StatCard from '@/components/StatCard.vue';
import { formatDateTime } from '@/lib/utils';

type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

interface AttendanceRow {
    id: number;
    work_date: string;
    employee_id: number;
    employee_number: string;
    employee_name: string;
    checked_in_at: string | null;
    checked_out_at: string | null;
    worked_minutes: number;
    status: string;
    notes: string | null;
}

interface CorrectionRow {
    id: number;
    attendance_id: number;
    work_date: string;
    employee_name: string;
    previous_minutes: number;
    new_minutes: number;
    delta_minutes: number;
    reason: string;
    idempotency_key: string;
}

interface Option {
    value: string | number;
    label: string;
}

const props = defineProps<{
    attendances: AttendanceRow[];
    employees: Option[];
    corrections: CorrectionRow[];
    filters: { date: string };
    summary: { records: number; present: number; absent: number; corrections: number };
    can: { manage: boolean };
}>();

const dateForm = useForm({ date: props.filters.date });
const checkInForm = useForm({ employee_id: '', work_date: props.filters.date });
const absentForm = useForm({ employee_id: '', work_date: props.filters.date, reason: '' });
const correctionForm = useForm({
    attendance_id: '',
    new_worked_minutes: '',
    reason: '',
    idempotency_key: '',
});

const attendanceOptions = computed<Option[]>(() => props.attendances.map((row) => ({
    value: row.id,
    label: `${row.employee_name} · ${row.work_date} · ${row.worked_minutes} min`,
})));

const statusLabels: Record<string, string> = {
    present: 'Présent',
    absent: 'Absent',
    half_day: 'Demi-journée',
    leave: 'Congé',
};

const statusVariants: Record<string, BadgeVariant> = {
    present: 'success',
    absent: 'danger',
    half_day: 'warning',
    leave: 'info',
};

function statusLabel(status: string): string {
    return statusLabels[status] ?? status;
}

function statusVariant(status: string): BadgeVariant {
    return statusVariants[status] ?? 'neutral';
}

function submitDate(): void {
    dateForm.get('/attendance', { preserveState: true, preserveScroll: true });
}

function submitCheckIn(): void {
    checkInForm.post('/attendance/check-in', {
        preserveScroll: true,
        onSuccess: () => checkInForm.reset('employee_id'),
    });
}

function submitAbsence(): void {
    absentForm.post('/attendance/absent', {
        preserveScroll: true,
        onSuccess: () => absentForm.reset('employee_id', 'reason'),
    });
}

function submitCorrection(): void {
    const attendanceId = correctionForm.attendance_id;

    correctionForm.post(`/attendance/${attendanceId}/correct`, {
        preserveScroll: true,
        onSuccess: () => correctionForm.reset('new_worked_minutes', 'reason', 'idempotency_key'),
    });
}

function checkOut(attendance: AttendanceRow): void {
    router.post(`/attendance/${attendance.id}/check-out`, {}, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="Pointage" />

        <PageHeader
            eyebrow="Organisation"
            title="Pointage"
            description="Entrées, sorties et corrections conservées comme pièces immuables. Le motif est obligatoire."
        >
            <template #actions>
                <form class="flex items-center gap-2" @submit.prevent="submitDate">
                    <AppInput v-model="dateForm.date" type="date" aria-label="Date de pointage" :error="dateForm.errors.date">
                        <template #leading><CalendarCheck2 class="size-4" /></template>
                    </AppInput>
                    <AppButton type="submit" size="sm" variant="secondary">
                        <template #icon><Search class="size-4" /></template>
                        Voir
                    </AppButton>
                </form>
            </template>
        </PageHeader>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatCard label="Pointages du jour" :value="props.summary.records" :icon="CalendarCheck2" />
            <StatCard label="Présents" :value="props.summary.present" tone="accent" :icon="UserCheck" />
            <StatCard label="Absents" :value="props.summary.absent" tone="danger" :icon="UserMinus" />
            <StatCard label="Corrections" :value="props.summary.corrections" tone="info" :icon="Clock3" />
        </div>

        <div v-if="props.can.manage" class="grid gap-5 lg:grid-cols-3">
            <AppCard title="Entrée" description="Une seule présence par employé et par jour.">
                <form class="space-y-4" @submit.prevent="submitCheckIn">
                    <AppSelect v-model="checkInForm.employee_id" label="Employé" :options="props.employees" required :error="checkInForm.errors.employee_id" />
                    <AppInput v-model="checkInForm.work_date" label="Date" type="date" required :error="checkInForm.errors.work_date" />
                    <AppButton type="submit" :loading="checkInForm.processing">Enregistrer l’entrée</AppButton>
                </form>
            </AppCard>

            <AppCard title="Absence" description="Le motif est conservé dans l’audit.">
                <form class="space-y-4" @submit.prevent="submitAbsence">
                    <AppSelect v-model="absentForm.employee_id" label="Employé" :options="props.employees" required :error="absentForm.errors.employee_id" />
                    <AppInput v-model="absentForm.work_date" label="Date" type="date" required :error="absentForm.errors.work_date" />
                    <AppInput v-model="absentForm.reason" label="Motif" required :error="absentForm.errors.reason" />
                    <AppButton type="submit" variant="secondary" :loading="absentForm.processing">Enregistrer l’absence</AppButton>
                </form>
            </AppCard>

            <AppCard title="Correction" description="Ancien et nouveau totals conservés avec un motif.">
                <form class="space-y-4" @submit.prevent="submitCorrection">
                    <AppSelect v-model="correctionForm.attendance_id" label="Présence" :options="attendanceOptions" required :error="correctionForm.errors.attendance_id" />
                    <AppInput v-model="correctionForm.new_worked_minutes" label="Nouveau total (minutes)" type="number" inputmode="numeric" required :error="correctionForm.errors.new_worked_minutes" />
                    <AppInput v-model="correctionForm.reason" label="Motif" required :error="correctionForm.errors.reason" />
                    <AppInput v-model="correctionForm.idempotency_key" label="Clé d’idempotence" required :error="correctionForm.errors.idempotency_key" hint="Une même clé ne corrige qu’une seule fois cette présence." />
                    <AppButton type="submit" variant="accent" :loading="correctionForm.processing">Corriger</AppButton>
                </form>
            </AppCard>
        </div>

        <AppCard title="Présences" :description="`Pointages du ${props.filters.date}`" padding="none">
            <EmptyState v-if="props.attendances.length === 0" :icon="CalendarCheck2" title="Aucun pointage" description="Aucune présence n’est enregistrée pour cette date." />
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Employé</th>
                            <th class="px-4 py-3 font-semibold">Statut</th>
                            <th class="px-4 py-3 font-semibold">Entrée</th>
                            <th class="px-4 py-3 font-semibold">Sortie</th>
                            <th class="px-4 py-3 font-semibold">Minutes</th>
                            <th class="px-5 py-3 text-right font-semibold sm:px-6">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        <tr v-for="row in props.attendances" :key="row.id" class="hover:bg-muted-surface/40">
                            <td class="px-5 py-3 sm:px-6">
                                <span class="font-medium text-ink">{{ row.employee_name }}</span>
                                <span class="block font-mono text-[11px] text-muted">{{ row.employee_number }}</span>
                            </td>
                            <td class="px-4 py-3"><AppBadge :variant="statusVariant(row.status)" dot>{{ statusLabel(row.status) }}</AppBadge></td>
                            <td class="px-4 py-3 text-muted">{{ formatDateTime(row.checked_in_at) }}</td>
                            <td class="px-4 py-3 text-muted">{{ formatDateTime(row.checked_out_at) }}</td>
                            <td class="px-4 py-3 font-medium text-ink">{{ row.worked_minutes }}</td>
                            <td class="px-5 py-3 text-right sm:px-6">
                                <AppButton
                                    v-if="props.can.manage && row.checked_in_at !== null && row.checked_out_at === null"
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    @click="checkOut(row)"
                                >
                                    Enregistrer la sortie
                                </AppButton>
                                <span v-else class="text-xs text-muted">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppCard>

        <AppCard title="Corrections enregistrées" description="Pièces immuables : motif, écart et clé d’idempotence." padding="none">
            <EmptyState v-if="props.corrections.length === 0" :icon="Clock3" title="Aucune correction" description="Les corrections apparaîtront ici après validation." />
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[800px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-line bg-muted-surface/50 text-[10px] uppercase tracking-[0.12em] text-muted">
                            <th class="px-5 py-3 font-semibold sm:px-6">Employé</th>
                            <th class="px-4 py-3 font-semibold">Date</th>
                            <th class="px-4 py-3 font-semibold">Avant → Après</th>
                            <th class="px-4 py-3 font-semibold">Écart</th>
                            <th class="px-4 py-3 font-semibold">Motif</th>
                            <th class="px-5 py-3 font-semibold sm:px-6">Clé</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/70">
                        <tr v-for="row in props.corrections" :key="row.id">
                            <td class="px-5 py-3 font-medium text-ink sm:px-6">{{ row.employee_name }}</td>
                            <td class="px-4 py-3 text-muted">{{ row.work_date }}</td>
                            <td class="px-4 py-3 text-muted">{{ row.previous_minutes }} → {{ row.new_minutes }}</td>
                            <td class="px-4 py-3 font-medium text-ink">{{ row.delta_minutes > 0 ? '+' : '' }}{{ row.delta_minutes }}</td>
                            <td class="px-4 py-3 text-muted">{{ row.reason }}</td>
                            <td class="px-5 py-3 font-mono text-[11px] text-muted sm:px-6">{{ row.idempotency_key }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </AppCard>
    </div>
</template>
