<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';
import BaseButton from '@/Components/BaseButton.vue';

const props = defineProps({ assignments: { type: Array, required: true }, target_courses: { type: Array, required: true } });
const selectedGrant = ref(null);
const selectedRemediation = ref(null);
const loading = ref(false);
const pageError = ref('');
const reviewing = ref(false);
const review = ref(null);
const reviewError = ref('');
const grantForm = useForm({ reason: '' });
const remediationForm = useForm({ target_course_id: '', reason: '' });
const hasAssignments = computed(() => props.assignments.length > 0);
const availableTargets = computed(() => props.target_courses.filter((course) => course.course_id !== selectedRemediation.value?.source_course_id));
const dateFormatter = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const formatDate = (value) => value ? dateFormatter.format(new Date(value)) : '—';

function openGrant(assignment) { selectedGrant.value = assignment; pageError.value = ''; grantForm.reset(); grantForm.clearErrors(); }
function closeGrant() { if (!grantForm.processing) selectedGrant.value = null; }
function grant() {
    if (!selectedGrant.value) return;
    loading.value = true; pageError.value = '';
    grantForm.post(route('tenant.course-assignments.quiz-attempt-grants.store', [selectedGrant.value.assignment_id, selectedGrant.value.learning_item_id]), {
        preserveScroll: true,
        onSuccess: () => { selectedGrant.value = null; },
        onError: (errors) => { pageError.value = errors.reason ?? errors.message ?? 'Attempt tambahan tidak dapat diberikan.'; },
        onFinish: () => { loading.value = false; },
    });
}
function openRemediation(assignment) { selectedRemediation.value = assignment; review.value = null; reviewError.value = ''; remediationForm.reset(); remediationForm.clearErrors(); }
function closeRemediation() { if (!remediationForm.processing && !reviewing.value) selectedRemediation.value = null; }
async function loadReview() {
    if (!selectedRemediation.value || !remediationForm.target_course_id) return;
    reviewing.value = true; review.value = null; reviewError.value = '';
    try {
        const { data } = await window.axios.post(route('tenant.targeted-remediations.review', [selectedRemediation.value.assignment_id, selectedRemediation.value.learning_item_id]), { target_course_id: remediationForm.target_course_id });
        review.value = data;
    } catch (error) {
        reviewError.value = error.response?.data?.errors?.target_course_id?.[0] ?? error.response?.data?.message ?? 'Review pembelajaran tambahan tidak dapat dibuat.';
    } finally { reviewing.value = false; }
}
function assignRemediation() {
    if (!selectedRemediation.value || !review.value) return;
    remediationForm.post(route('tenant.targeted-remediations.store', [selectedRemediation.value.assignment_id, selectedRemediation.value.learning_item_id]));
}
const resolutionLabel = { create: 'Membuat penugasan baru', reuse_open: 'Menggunakan penugasan aktif yang sama' };
</script>

<template>
    <Head title="Course Perlu Perhatian" />
    <AppLayout title="Course Perlu Perhatian">
        <section class="needs-hero fade-in">
            <p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Intervensi learner</p>
            <h1 class="font-display mt-2 text-2xl font-semibold t-ink">Quiz yang kehabisan attempt</h1>
            <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Tinjau bukti Quiz wajib, lalu pilih tambahan attempt atau Course penguatan yang disetujui admin.</p>
        </section>
        <div v-if="pageError" class="mt-6 rounded-xl border p-4 text-sm fade-in" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ pageError }}</div>
        <section class="card mt-6 overflow-hidden fade-in" aria-live="polite">
            <div v-if="loading" class="space-y-3 p-6" aria-label="Memuat daftar Course yang perlu perhatian"><div v-for="index in 3" :key="index" class="skeleton h-16" /></div>
            <EmptyState v-else-if="!hasAssignments" title="Tidak ada Quiz yang terblokir" message="Semua learner masih memiliki attempt atau telah menyelesaikan Quiz wajib." />
            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead style="background: var(--surface-2)"><tr class="t-ink"><th class="px-5 py-3 font-semibold">Learner</th><th class="px-5 py-3 font-semibold">Course dan Quiz</th><th class="px-5 py-3 text-right font-semibold">Attempt</th><th class="px-5 py-3 font-semibold">Diperbarui</th><th class="px-5 py-3 text-right font-semibold">Tindakan</th></tr></thead>
                    <tbody class="divide-y b-line">
                        <tr v-for="assignment in assignments" :key="`${assignment.assignment_id}-${assignment.learning_item_id}`">
                            <td class="px-5 py-4 font-medium t-ink">{{ assignment.learner.name }}</td>
                            <td class="px-5 py-4"><div class="font-medium t-ink">{{ assignment.course_title }} <span class="t-muted">v{{ assignment.version_number }}</span></div><div class="mt-1 t-muted">{{ assignment.quiz_title }}</div></td>
                            <td class="px-5 py-4 text-right tabular-nums t-ink">{{ assignment.attempts_used }} / {{ assignment.attempt_limit }}</td>
                            <td class="px-5 py-4 whitespace-nowrap t-muted">{{ formatDate(assignment.needs_attention_at) }}</td>
                            <td class="px-5 py-4"><div class="flex min-w-52 flex-col items-stretch gap-2 sm:items-end">
                                <Link v-if="assignment.remediation" :href="assignment.remediation.url" class="btn btn-secondary justify-center">Lihat pembelajaran tambahan</Link>
                                <BaseButton v-else variant="secondary" :disabled="!assignment.remediation_eligible" @click="openRemediation(assignment)">Tetapkan Course penguatan</BaseButton>
                                <BaseButton variant="primary" @click="openGrant(assignment)">Beri 1 attempt</BaseButton>
                                <p v-if="!assignment.remediation_eligible" class="max-w-64 text-xs t-muted">Pembelajaran tambahan bertingkat belum didukung.</p>
                            </div></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <Modal :show="selectedGrant !== null" max-width="lg" @close="closeGrant">
            <form class="p-6 sm:p-8" @submit.prevent="grant"><h2 class="font-display text-xl font-semibold t-ink">Beri 1 attempt tambahan</h2><p class="mt-2 text-sm leading-6 t-muted">{{ selectedGrant?.learner.name }} akan memperoleh tepat satu kesempatan baru untuk {{ selectedGrant?.quiz_title }}.</p><label class="mt-6 block text-sm font-semibold t-ink" for="grant-reason">Alasan pemberian attempt</label><textarea id="grant-reason" v-model="grantForm.reason" class="input mt-2 min-h-28 resize-y" maxlength="1000" required :aria-invalid="Boolean(grantForm.errors.reason)" /><p v-if="grantForm.errors.reason" class="mt-2 text-sm text-[var(--danger)]" role="alert">{{ grantForm.errors.reason }}</p><div class="mt-6 flex flex-wrap justify-end gap-3"><BaseButton variant="secondary" :disabled="grantForm.processing" @click="closeGrant">Batal</BaseButton><BaseButton type="submit" :loading="grantForm.processing" :disabled="!grantForm.reason.trim()">{{ grantForm.processing ? 'Memberikan attempt…' : 'Konfirmasi +1 attempt' }}</BaseButton></div></form>
        </Modal>

        <Modal :show="selectedRemediation !== null" max-width="2xl" @close="closeRemediation">
            <form class="p-6 sm:p-8" @submit.prevent="review ? assignRemediation() : loadReview()">
                <h2 class="font-display text-xl font-semibold t-ink">Tetapkan pembelajaran tambahan</h2>
                <p class="mt-2 text-sm leading-6 t-muted">Sumber: {{ selectedRemediation?.course_title }} — {{ selectedRemediation?.quiz_title }}. Pilihan ini tidak mengubah attempt atau penugasan sumber.</p>
                <div v-if="!review" class="mt-6 space-y-5">
                    <label class="block text-sm font-semibold t-ink" for="target-course">Course penguatan<select id="target-course" v-model="remediationForm.target_course_id" class="input mt-2" required><option value="" disabled>Pilih Course yang berbeda</option><option v-for="course in availableTargets" :key="course.course_id" :value="course.course_id">{{ course.title }} — v{{ course.version_number }}</option></select></label>
                    <label class="block text-sm font-semibold t-ink" for="remediation-reason">Alasan internal admin<textarea id="remediation-reason" v-model="remediationForm.reason" class="input mt-2 min-h-28 resize-y" maxlength="1000" required aria-describedby="reason-help" /></label>
                    <p id="reason-help" class="text-xs t-muted">Alasan ini hanya tersedia bagi admin dan tidak ditampilkan kepada learner.</p>
                </div>
                <div v-else class="mt-6 rounded-2xl border p-5" style="border-color: var(--line); background: var(--surface-2)"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Review server</p><dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2"><div><dt class="t-muted">Learner dan sumber</dt><dd class="mt-1 font-semibold t-ink">{{ selectedRemediation.learner.name }} · {{ review.source.course_title }}</dd></div><div><dt class="t-muted">Bukti Quiz</dt><dd class="mt-1 font-semibold t-ink">{{ review.source.quiz_title }} · {{ review.source.attempts_used }}/{{ review.source.attempt_limit }}</dd></div><div><dt class="t-muted">Course target</dt><dd class="mt-1 font-semibold t-ink">{{ review.target.title }} · v{{ review.target.version }}</dd></div><div><dt class="t-muted">Resolusi</dt><dd class="mt-1 font-semibold t-ink">{{ resolutionLabel[review.target.resolution] }}</dd></div></dl><p class="mt-4 text-xs t-muted">Kebijakan selalu mewajibkan penyelesaian baru. Versi target dipasang oleh server saat konfirmasi.</p></div>
                <p v-if="reviewError" class="mt-4 text-sm text-[var(--danger)]" role="alert">{{ reviewError }}</p><p v-if="remediationForm.errors.reason || remediationForm.errors.target_course_id" class="mt-4 text-sm text-[var(--danger)]" role="alert">{{ remediationForm.errors.reason ?? remediationForm.errors.target_course_id }}</p>
                <div class="mt-6 flex flex-wrap justify-end gap-3"><BaseButton variant="secondary" :disabled="reviewing || remediationForm.processing" @click="review ? (review = null) : closeRemediation()">{{ review ? 'Ubah pilihan' : 'Batal' }}</BaseButton><BaseButton type="submit" :loading="reviewing || remediationForm.processing" :disabled="!remediationForm.target_course_id || !remediationForm.reason.trim()">{{ review ? (remediationForm.processing ? 'Menetapkan…' : 'Konfirmasi penugasan') : (reviewing ? 'Meninjau…' : 'Tinjau penugasan') }}</BaseButton></div>
            </form>
        </Modal>
    </AppLayout>
</template>

<style scoped>
.needs-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
tbody tr { transition: background-color 160ms ease; }
tbody tr:hover { background: var(--surface-2); }
@media (prefers-reduced-motion: reduce) { tbody tr { transition: none; } }
</style>
