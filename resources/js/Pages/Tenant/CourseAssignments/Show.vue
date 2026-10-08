<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Modal from '@/Components/Modal.vue';
import { BaseBadge } from '@/Components';

const props = defineProps({ assignment: { type: Object, required: true } });
const showCancel = ref(false);
const form = useForm({ cancellation_reason: '' });
const labels = { assigned: 'Ditugaskan', in_progress: 'Sedang Berjalan', needs_attention: 'Perlu Perhatian', completed: 'Selesai', cancelled: 'Dibatalkan' };
const variants = { assigned: 'warning', in_progress: 'info', needs_attention: 'danger', completed: 'success', cancelled: 'neutral' };
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
const cancelAssignment = () => form.patch(route('tenant.course-assignments.cancel', props.assignment.id), { onSuccess: () => { showCancel.value = false; form.reset(); } });
</script>

<template>
    <Head :title="`Penugasan ${assignment.course_title}`" />
    <AppLayout title="Detail Penugasan Course">
        <section class="detail-hero fade-in"><div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between"><div><Link :href="route('tenant.course-assignments.index')" class="text-sm font-semibold focus-visible:outline-none focus-visible:ring-2" style="color: var(--brand)">← Kembali ke penugasan</Link><h1 class="font-display mt-4 text-2xl font-semibold t-ink">{{ assignment.course_title }}</h1><p class="mt-2 text-sm t-muted">{{ assignment.learner.name }} · Versi {{ assignment.version_number }}</p></div><BaseBadge :variant="variants[assignment.status]">{{ labels[assignment.status] }}</BaseBadge></div></section>
        <div class="mt-6 grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <section class="card p-6 fade-in"><h2 class="font-display text-lg font-semibold t-ink">Progres Course</h2><div class="mt-5 flex items-end justify-between"><span class="text-sm t-muted">Materi wajib</span><strong class="font-display text-3xl tabular-nums t-ink">{{ assignment.progress.percentage }}%</strong></div><div class="mt-3 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" aria-label="Progres materi wajib" :aria-valuenow="assignment.progress.percentage" aria-valuemin="0" aria-valuemax="100"><div class="h-full rounded-full" style="background: var(--brand)" :style="{ width: `${assignment.progress.percentage}%` }" /></div><dl class="mt-6 grid gap-4 sm:grid-cols-2"><div><dt class="text-xs uppercase tracking-wide t-muted">Wajib selesai</dt><dd class="mt-1 font-semibold tabular-nums t-ink">{{ assignment.progress.required_completed }} / {{ assignment.progress.required_total }}</dd></div><div><dt class="text-xs uppercase tracking-wide t-muted">Opsional</dt><dd class="mt-1 font-semibold tabular-nums t-ink">{{ assignment.progress.optional_completed }} / {{ assignment.progress.optional_total }}</dd></div></dl></section>
            <aside class="card p-6 fade-in"><h2 class="font-display text-lg font-semibold t-ink">Rincian</h2><dl class="mt-5 space-y-4 text-sm"><div><dt class="t-muted">Learner</dt><dd class="font-medium t-ink">{{ assignment.learner.name }}</dd><dd class="t-muted">{{ assignment.learner.email }}</dd></div><div><dt class="t-muted">Ditugaskan</dt><dd class="font-medium t-ink">{{ formatDate(assignment.assigned_at) }}</dd></div><div><dt class="t-muted">Mulai</dt><dd class="font-medium t-ink">{{ formatDate(assignment.started_at) }}</dd></div><div><dt class="t-muted">Selesai</dt><dd class="font-medium t-ink">{{ formatDate(assignment.completed_at) }}</dd></div></dl><Link v-if="assignment.certificate_available" :href="route('tenant.course-assignments.certificate', assignment.id)" class="btn btn-primary mt-6 w-full justify-center">Lihat sertifikat</Link><button v-if="assignment.can_cancel" type="button" class="btn btn-secondary mt-3 w-full justify-center" @click="showCancel = true">Batalkan penugasan</button></aside>
        </div>
        <section v-if="assignment.status === 'cancelled'" class="card mt-6 p-6 fade-in"><h2 class="font-display text-lg font-semibold t-ink">Riwayat pembatalan</h2><p class="mt-3 text-sm t-muted">Dibatalkan {{ formatDate(assignment.cancelled_at) }} oleh {{ assignment.cancelled_by }}. Data dan progres sebelumnya tetap disimpan.</p><p class="mt-3 rounded-xl p-4 text-sm t-ink" style="background: var(--surface-2)">{{ assignment.cancellation_reason }}</p></section>
        <Modal :show="showCancel" max-width="lg" @close="!form.processing && (showCancel = false)"><form class="p-6 sm:p-8" @submit.prevent="cancelAssignment"><h2 class="font-display text-xl font-semibold t-ink">Batalkan penugasan?</h2><p class="mt-2 text-sm leading-6 t-muted">Akses belajar learner akan berhenti, tetapi seluruh progres dan riwayat tetap tersimpan.</p><label for="cancel-reason" class="mt-6 block text-sm font-semibold t-ink">Alasan pembatalan</label><textarea id="cancel-reason" v-model="form.cancellation_reason" class="input mt-2 min-h-28 resize-y" maxlength="1000" required /><p v-if="form.errors.cancellation_reason" class="mt-2 text-sm text-danger" role="alert">{{ form.errors.cancellation_reason }}</p><div class="mt-7 flex justify-end gap-3"><button type="button" class="btn btn-secondary" :disabled="form.processing" @click="showCancel = false">Kembali</button><button type="submit" class="btn btn-primary" :disabled="form.processing || !form.cancellation_reason.trim()">{{ form.processing ? 'Membatalkan…' : 'Konfirmasi pembatalan' }}</button></div></form></Modal>
    </AppLayout>
</template>

<style scoped>.detail-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }</style>
