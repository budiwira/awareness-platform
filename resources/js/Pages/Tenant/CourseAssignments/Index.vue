<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';
import { BaseAlert, BaseBadge } from '@/Components';
import { useToast } from '@/Composables/useToast';

const props = defineProps({
    assignments: { type: Array, required: true },
    filters: { type: Object, required: true },
    options: { type: Object, required: true },
});
const showAssign = ref(false);
const requestError = ref('');
const toast = useToast();
const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const form = useForm({ learner_id: '', course_id: '' });
const dateFormatter = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const labels = { assigned: 'Ditugaskan', in_progress: 'Sedang Berjalan', needs_attention: 'Perlu Perhatian', completed: 'Selesai', cancelled: 'Dibatalkan' };
const variants = { assigned: 'draft', in_progress: 'active', needs_attention: 'warning', completed: 'completed', cancelled: 'danger' };
const hasLearners = computed(() => props.options.learners.length > 0);
const hasCourses = computed(() => props.options.courses.length > 0);
const canAssign = computed(() => props.options.subscription_active && hasLearners.value && hasCourses.value);
const formatDate = (value) => value ? dateFormatter.format(new Date(value)) : '—';
const applyFilters = () => router.get(route('tenant.course-assignments.index'), { search: search.value || undefined, status: status.value || undefined }, { preserveState: true, replace: true });
const openAssign = () => {
    requestError.value = '';
    form.clearErrors();
    showAssign.value = true;
};
const assign = () => {
    if (form.processing) return;
    requestError.value = '';
    form.post(route('tenant.course-assignments.store'), {
        preserveScroll: true,
        preserveState: page => Object.keys(page.props.errors ?? {}).length > 0,
        onSuccess: () => {
            showAssign.value = false;
            form.reset();
        },
        onError: () => {
            requestError.value = 'Periksa kembali learner dan Course yang dipilih.';
        },
        onException: () => {
            requestError.value = 'Terjadi gangguan saat menugaskan Course. Silakan coba lagi.';
            toast.error(requestError.value);
            return false;
        },
    });
};
</script>

<template>
    <Head title="Penugasan Course" />
    <AppLayout title="Penugasan Course">
        <section class="course-admin-hero fade-in">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Pembelajaran organisasi</p>
                    <h1 class="font-display mt-2 text-2xl font-semibold t-ink">Penugasan Course</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 t-muted">Kelola Course terbit yang diberikan kepada learner tanpa mencampurnya dengan penugasan Training legacy.</p>
                </div>
                <div class="flex flex-col gap-2 sm:flex-row"><Link :href="route('tenant.learning-path-assignments.index')" class="btn btn-secondary min-h-[44px] justify-center focus-visible:outline-none focus-visible:ring-2">Kelola Learning Path</Link><button type="button" class="btn btn-primary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" @click="openAssign">Tugaskan Course</button></div>
            </div>
        </section>

        <form class="card mt-6 grid gap-3 p-4 sm:grid-cols-[minmax(0,1fr)_14rem_auto] fade-in" aria-label="Filter penugasan Course" @submit.prevent="applyFilters">
            <div><label for="course-search" class="text-sm font-semibold t-ink">Cari learner atau Course</label><input id="course-search" v-model="search" class="input mt-2" type="search" placeholder="Nama, email, atau judul Course"></div>
            <div><label for="course-status" class="text-sm font-semibold t-ink">Status</label><select id="course-status" v-model="status" class="input mt-2"><option value="">Semua status</option><option v-for="(label, value) in labels" :key="value" :value="value">{{ label }}</option></select></div>
            <button type="submit" class="btn btn-secondary min-h-[44px] self-end focus-visible:outline-none focus-visible:ring-2">Terapkan</button>
        </form>

        <div v-if="!options.subscription_active" class="mt-6 rounded-2xl border p-5 fade-in" style="border-color: var(--warn); background: var(--warn-bg)" role="status">
            <h2 class="font-display font-semibold t-ink">Penugasan baru sedang dijeda</h2><p class="mt-2 text-sm t-muted">Subscription aktif diperlukan untuk menugaskan Course baru. Riwayat penugasan tetap tersimpan.</p>
        </div>

        <section class="card mt-6 overflow-hidden fade-in" aria-live="polite">
            <EmptyState v-if="!assignments.length" title="Belum ada penugasan yang cocok" message="Ubah filter atau tugaskan Course kepada learner aktif." />
            <div v-else class="overflow-x-auto" role="region" tabindex="0" aria-label="Daftar penugasan Course">
                <table class="min-w-[960px] w-full text-left text-sm">
                    <thead style="background: var(--surface-2)"><tr class="t-ink"><th class="px-5 py-3">Learner</th><th class="px-5 py-3">Course</th><th class="px-5 py-3">Status</th><th class="px-5 py-3 text-right">Progres</th><th class="px-5 py-3">Ditugaskan</th><th class="px-5 py-3 text-right">Tindakan</th></tr></thead>
                    <tbody class="divide-y b-line">
                        <tr v-for="assignment in assignments" :key="assignment.id">
                            <td class="px-5 py-4"><div class="font-medium t-ink">{{ assignment.learner.name }}</div><div class="text-xs t-muted">{{ assignment.learner.email }}</div></td>
                            <td class="px-5 py-4"><div class="font-medium t-ink">{{ assignment.course_title }}</div><div class="text-xs t-muted">Versi {{ assignment.version_number }}</div></td>
                            <td class="px-5 py-4"><BaseBadge :variant="variants[assignment.status]">{{ labels[assignment.status] }}</BaseBadge></td>
                            <td class="px-5 py-4 text-right tabular-nums t-ink">{{ assignment.progress.percentage }}% <span class="block text-xs t-muted">{{ assignment.progress.required_completed }}/{{ assignment.progress.required_total }} wajib</span></td>
                            <td class="px-5 py-4 whitespace-nowrap t-muted">{{ formatDate(assignment.assigned_at) }}</td>
                            <td class="px-5 py-4 text-right"><Link :href="route('tenant.course-assignments.show', assignment.id)" class="btn btn-secondary min-h-[44px] focus-visible:outline-none focus-visible:ring-2">Detail</Link></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <Modal :show="showAssign" max-width="lg" @close="!form.processing && (showAssign = false)">
            <form class="p-6 sm:p-8" @submit.prevent="assign">
                <h2 class="font-display text-xl font-semibold t-ink">Tugaskan Course</h2><p class="mt-2 text-sm leading-6 t-muted">Versi terbit terbaru dipilih otomatis oleh server.</p>
                <BaseAlert v-if="requestError" class="mt-5" variant="danger" title="Course belum ditugaskan">{{ requestError }}</BaseAlert>
                <BaseAlert v-if="!options.subscription_active" class="mt-5" variant="warning" title="Penugasan baru sedang dijeda">Subscription organisasi tidak aktif. Aktifkan kembali Subscription untuk menugaskan Course.</BaseAlert>
                <BaseAlert v-else-if="!hasCourses" class="mt-5" variant="warning" title="Belum ada Course yang dapat ditugaskan.">Pastikan Package organisasi memiliki Course aktif yang sudah dipublikasikan.</BaseAlert>
                <BaseAlert v-if="!hasLearners" class="mt-5" variant="warning" title="Belum ada learner aktif yang dapat menerima Course.">Buat atau aktifkan akun learner terlebih dahulu.</BaseAlert>
                <p class="sr-only" aria-live="assertive">{{ requestError }}</p>
                <template v-if="canAssign">
                    <label for="assign-learner" class="mt-6 block text-sm font-semibold t-ink">Learner aktif</label><select id="assign-learner" v-model="form.learner_id" class="input mt-2" required :aria-invalid="Boolean(form.errors.learner_id)" :aria-describedby="form.errors.learner_id ? 'assign-learner-error' : undefined"><option disabled value="">Pilih learner</option><option v-for="learner in options.learners" :key="learner.id" :value="learner.id">{{ learner.name }} — {{ learner.email }}</option></select><p v-if="form.errors.learner_id" id="assign-learner-error" class="mt-2 text-sm text-danger" role="alert">{{ form.errors.learner_id }}</p>
                    <label for="assign-course" class="mt-5 block text-sm font-semibold t-ink">Course yang tersedia</label><select id="assign-course" v-model="form.course_id" class="input mt-2" required :aria-invalid="Boolean(form.errors.course_id)" :aria-describedby="form.errors.course_id ? 'assign-course-error' : undefined"><option disabled value="">Pilih Course</option><option v-for="course in options.courses" :key="course.id" :value="course.id">{{ course.title }} — v{{ course.version_number }}</option></select><p v-if="form.errors.course_id" id="assign-course-error" class="mt-2 text-sm text-danger" role="alert">{{ form.errors.course_id }}</p>
                </template>
                <div class="mt-7 flex flex-wrap justify-end gap-3"><button type="button" class="btn btn-secondary" :disabled="form.processing" @click="showAssign = false">Batal</button><button v-if="canAssign" type="submit" class="btn btn-primary" :disabled="form.processing">{{ form.processing ? 'Menugaskan…' : 'Tugaskan Course' }}</button></div>
            </form>
        </Modal>
    </AppLayout>
</template>

<style scoped>
.course-admin-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
tbody tr { transition: background-color 160ms ease; } tbody tr:hover { background: var(--surface-2); }
@media (prefers-reduced-motion: reduce) { tbody tr { transition: none; } }
</style>
