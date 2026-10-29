<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Modal from '@/Components/Modal.vue';
import { BaseButton, BaseTextarea } from '@/Components';

const props = defineProps({ assignments: Array });
const sortBy = ref('terbaru');
const updatingId = ref(null);
const cancellationTarget = ref(null);
const cancellationForm = useForm({ status: 'cancelled', cancellation_reason: '' });

const sortedAssignments = computed(() => {
    const assignments = [...props.assignments];
    return sortBy.value === 'nama_az' ? assignments.sort((a, b) => (a.user?.name ?? '').localeCompare(b.user?.name ?? '')) : assignments;
});

const formatDate = (value) => value ? new Date(value).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
const statusLabel = (status) => ({ assigned: 'Ditugaskan', in_progress: 'Sedang berjalan', completed: 'Selesai', cancelled: 'Dibatalkan' }[status] ?? status);

const openCancellation = (assignment) => {
    cancellationTarget.value = assignment;
    cancellationForm.reset();
    cancellationForm.clearErrors();
};

const closeCancellation = () => {
    if (cancellationForm.processing) return;
    cancellationTarget.value = null;
    cancellationForm.reset();
    cancellationForm.clearErrors();
};

const cancelAssignment = () => {
    if (!cancellationTarget.value || cancellationForm.processing) return;
    updatingId.value = cancellationTarget.value.id;
    cancellationForm.patch(route('tenant.assignments.update', cancellationTarget.value.id), {
        preserveScroll: true,
        onSuccess: closeCancellation,
        onFinish: () => (updatingId.value = null),
    });
};
</script>

<template>
    <Head title="Riwayat Training Legacy" />
    <AppLayout title="Riwayat Training Legacy">
        <div class="fade-in">
            <header class="mb-8 flex flex-wrap items-end justify-between gap-6">
                <div>
                    <p class="mb-2 text-sm font-medium t-muted">Kompatibilitas pembelajaran lama</p>
                    <h1 class="font-display text-2xl font-bold t-ink">Riwayat training legacy</h1>
                    <p class="mt-2 max-w-2xl text-sm t-muted">Pantau assignment Module yang sudah ada. Semua penugasan pembelajaran baru dibuat melalui Course.</p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <select v-model="sortBy" class="input text-sm" aria-label="Urutkan riwayat legacy"><option value="terbaru">Terbaru</option><option value="nama_az">Nama A-Z</option></select>
                    <Link :href="route('tenant.course-assignments.index')" class="btn btn-primary">Buka penugasan Course</Link>
                </div>
            </header>

            <div class="card overflow-hidden"><div class="overflow-x-auto"><table class="w-full text-sm">
                <thead><tr class="border-b text-left t-muted b-line"><th class="px-6 py-3 font-medium">Anggota</th><th class="px-6 py-3 font-medium">Modul legacy</th><th class="px-6 py-3 font-medium">Tanggal Penugasan</th><th class="px-6 py-3 font-medium">Status</th><th class="px-6 py-3 text-right font-medium">Aksi</th></tr></thead>
                <tbody>
                    <tr v-for="assignment in sortedAssignments" :key="assignment.id" class="border-b b-line">
                        <td class="px-6 py-3"><div class="font-medium t-ink">{{ assignment.user?.name ?? 'Anggota tidak tersedia' }}</div><div class="text-xs t-muted">{{ assignment.user?.email ?? 'Data akun tidak tersedia' }}</div></td>
                        <td class="px-6 py-3 t-ink">{{ assignment.module?.title ?? 'Modul tidak tersedia' }}</td>
                        <td class="px-6 py-3 t-muted">{{ formatDate(assignment.created_at) }}</td>
                        <td class="px-6 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="{ 'status-draft': assignment.status === 'assigned', 'status-active': assignment.status === 'in_progress', 'status-completed': assignment.status === 'completed', 'badge-danger': assignment.status === 'cancelled' }">{{ statusLabel(assignment.status) }}</span><div class="mt-1 text-xs t-muted">{{ ['assigned', 'in_progress'].includes(assignment.status) ? 'Kompatibilitas aktif' : 'Riwayat baca-saja' }}</div></td>
                        <td class="px-6 py-3 text-right"><BaseButton v-if="['assigned', 'in_progress'].includes(assignment.status)" size="sm" variant="secondary" :loading="updatingId === assignment.id" :disabled="updatingId !== null && updatingId !== assignment.id" @click="openCancellation(assignment)">{{ updatingId === assignment.id ? 'Memproses...' : 'Batalkan' }}</BaseButton></td>
                    </tr>
                    <tr v-if="sortedAssignments.length === 0"><td colspan="5" class="px-6 py-12 text-center"><div class="font-semibold t-ink">Belum ada riwayat legacy</div><p class="mt-1 text-sm t-muted">Gunakan Penugasan Course untuk aktivitas pembelajaran baru.</p><Link :href="route('tenant.course-assignments.index')" class="btn btn-primary mt-4">Buka penugasan Course</Link></td></tr>
                </tbody>
            </table></div></div>
        </div>

        <Modal :show="Boolean(cancellationTarget)" max-width="md" @close="closeCancellation"><form class="p-6" @submit.prevent="cancelAssignment">
            <h2 class="font-display text-xl font-semibold t-ink">Batalkan penugasan legacy</h2>
            <p class="mt-2 text-sm leading-6 t-muted">Riwayat progres dan hasil tetap tersimpan. Penugasan yang dibatalkan tidak dapat dilanjutkan learner.</p>
            <BaseTextarea v-model="cancellationForm.cancellation_reason" class="mt-5" label="Alasan pembatalan" placeholder="Jelaskan alasan pembatalan" :maxlength="1000" :error="cancellationForm.errors.cancellation_reason" :disabled="cancellationForm.processing" required />
            <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end"><BaseButton type="button" variant="secondary" :disabled="cancellationForm.processing" @click="closeCancellation">Kembali</BaseButton><BaseButton type="submit" variant="danger" :loading="cancellationForm.processing" :disabled="!cancellationForm.cancellation_reason.trim()">{{ cancellationForm.processing ? 'Memproses...' : 'Batalkan penugasan' }}</BaseButton></div>
        </form></Modal>
    </AppLayout>
</template>
