<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({ remediation: { type: Object, required: true } });
const showCancel = ref(false);
const cancelForm = useForm({ cancellation_reason: '' });
const labels = { active: 'Aktif', completed: 'Selesai', cancelled: 'Dibatalkan' };
const badge = { active: 'active', completed: 'completed', cancelled: 'danger' };
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
const submitCancel = () => cancelForm.post(route('tenant.targeted-remediations.cancel', props.remediation.id), { onSuccess: () => { showCancel.value = false; cancelForm.reset(); } });
</script>

<template>
    <Head title="Pembelajaran Tambahan" />
    <AppLayout title="Detail Pembelajaran Tambahan">
        <main class="mx-auto max-w-5xl space-y-6 fade-in">
            <header class="remediation-hero">
                <Link :href="route('tenant.course-assignments.needs-attention')" class="text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Kembali ke Course perlu perhatian</Link>
                <div class="mt-4 flex flex-wrap items-center gap-3"><h1 class="font-display text-3xl font-semibold t-ink">Pembelajaran Tambahan</h1><BaseBadge :variant="badge[remediation.status]">{{ labels[remediation.status] }}</BaseBadge></div>
                <p class="mt-2 text-sm t-muted">{{ remediation.learner.name }} · {{ remediation.learner.email }} · ditetapkan {{ formatDate(remediation.assigned_at) }}</p>
            </header>
            <section class="grid gap-5 lg:grid-cols-2" aria-label="Provenance pembelajaran tambahan">
                <article class="card p-6"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Sumber tervalidasi</p><h2 class="font-display mt-3 text-xl font-semibold t-ink">{{ remediation.source.course_title }}</h2><p class="mt-2 text-sm t-muted">Versi {{ remediation.source.version_number }} · {{ remediation.source.quiz_title }}</p><Link :href="route('tenant.course-assignments.show', remediation.source.assignment_id)" class="btn btn-secondary mt-5 justify-center">Lihat penugasan sumber</Link></article>
                <article class="card p-6"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Course penguatan</p><h2 class="font-display mt-3 text-xl font-semibold t-ink">{{ remediation.target.course_title }}</h2><p class="mt-2 text-sm t-muted">Versi {{ remediation.target.version_number }} · status {{ remediation.target.assignment_status }}</p><Link :href="route('tenant.course-assignments.show', remediation.target.assignment_id)" class="btn btn-primary mt-5 justify-center">Lihat penugasan target</Link></article>
            </section>
            <section class="card p-6"><h2 class="font-display text-xl font-semibold t-ink">Catatan admin</h2><p class="mt-3 whitespace-pre-wrap text-sm leading-6 t-muted">{{ remediation.reason }}</p><div v-if="remediation.status === 'completed'" class="mt-5 rounded-xl p-4 text-sm t-ink" style="background: var(--ok-bg)">Selesai pada {{ formatDate(remediation.completed_at) }}. Bukti dan assignment tetap tersimpan.</div><div v-if="remediation.status === 'cancelled'" class="mt-5 rounded-xl p-4 text-sm t-ink" style="background: var(--surface-2)"><strong>Dibatalkan {{ formatDate(remediation.cancelled_at) }}</strong><p class="mt-1">{{ remediation.cancellation_reason }}</p></div><div v-if="remediation.status === 'active'" class="mt-6 flex justify-end"><BaseButton variant="danger" @click="showCancel = true">Batalkan pembelajaran tambahan</BaseButton></div></section>
        </main>
        <Modal :show="showCancel" max-width="lg" @close="!cancelForm.processing && (showCancel = false)"><form class="p-6 sm:p-8" @submit.prevent="submitCancel"><h2 class="font-display text-xl font-semibold t-ink">Batalkan pembelajaran tambahan</h2><p class="mt-2 text-sm t-muted">Tindakan ini tidak membatalkan Course sumber maupun target dan tidak menghapus bukti belajar.</p><label class="mt-5 block text-sm font-semibold t-ink">Alasan pembatalan<textarea v-model="cancelForm.cancellation_reason" class="input mt-2 min-h-28 resize-y" maxlength="1000" required /></label><p v-if="cancelForm.errors.cancellation_reason" class="mt-2 text-sm text-[var(--danger)]">{{ cancelForm.errors.cancellation_reason }}</p><div class="mt-6 flex justify-end gap-3"><BaseButton variant="secondary" :disabled="cancelForm.processing" @click="showCancel = false">Kembali</BaseButton><BaseButton type="submit" variant="danger" :loading="cancelForm.processing">{{ cancelForm.processing ? 'Membatalkan…' : 'Konfirmasi pembatalan' }}</BaseButton></div></form></Modal>
    </AppLayout>
</template>

<style scoped>
.remediation-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
@media (prefers-reduced-motion: reduce) { .transition { transition: none; } }
</style>
