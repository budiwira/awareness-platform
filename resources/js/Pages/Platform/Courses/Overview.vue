<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({ course: { type: Object, required: true } });
const editable = computed(() => Boolean(props.course.draft) && !props.course.retired_at);
const version = computed(() => props.course.draft ?? props.course.published);
const saved = ref('');
const serverError = ref('');
const cloning = ref(false);
const retirementOpen = ref(false);
const retirementServerError = ref('');
const retirementForm = useForm({ reason: '' });
const form = useForm({
    version_id: props.course.draft?.id ?? null,
    title: version.value?.title ?? '',
    description: version.value?.description ?? '',
    learning_objectives: [...(version.value?.learning_objectives ?? [''])],
    estimated_duration_minutes: version.value?.estimated_duration_minutes ?? null,
});
const snapshot = () => JSON.stringify({
    version_id: form.version_id,
    title: form.title,
    description: form.description,
    learning_objectives: form.learning_objectives,
    estimated_duration_minutes: form.estimated_duration_minutes,
});
const savedSnapshot = ref(snapshot());
const isDirty = computed(() => snapshot() !== savedSnapshot.value);
let removeBefore;
let saving = false;
let allowNextVisit = false;
const pendingVisit = ref(null);
const retiredAt = computed(() => props.course.retired_at
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(props.course.retired_at))
    : null);
const beforeUnload = (event) => { if (editable.value && isDirty.value) { event.preventDefault(); event.returnValue = ''; } };
onMounted(() => {
    window.addEventListener('beforeunload', beforeUnload);
    removeBefore = router.on('before', (event) => {
        if (allowNextVisit) {
            allowNextVisit = false;
            return;
        }
        if (!saving && editable.value && isDirty.value) {
            pendingVisit.value = event.detail.visit;
            event.preventDefault();
        }
    });
});
onBeforeUnmount(() => { window.removeEventListener('beforeunload', beforeUnload); removeBefore?.(); });
function addObjective() { if (form.learning_objectives.length < 100) form.learning_objectives.push(''); }
function removeObjective(index) { form.learning_objectives.splice(index, 1); if (!form.learning_objectives.length) form.learning_objectives.push(''); }
function save() {
    saved.value = ''; serverError.value = '';
    saving = true;
    form.transform((data) => ({ ...data, learning_objectives: data.learning_objectives.filter((item) => item.trim() !== '') }))
        .patch(route('platform.courses.draft.update', props.course.id), {
            preserveScroll: true,
            onSuccess: () => { form.defaults(); savedSnapshot.value = snapshot(); saved.value = 'Overview tersimpan.'; },
            onError: (errors) => { if (!Object.keys(errors).length) serverError.value = 'Overview gagal disimpan. Muat ulang dan coba lagi.'; },
            onFinish: () => { saving = false; },
        });
}
function createDraft() {
    cloning.value = true;
    router.post(route('platform.courses.draft.store', props.course.id), {}, { onFinish: () => { cloning.value = false; } });
}
function openRetirement() {
    retirementForm.reset();
    retirementForm.clearErrors();
    retirementServerError.value = '';
    retirementOpen.value = true;
}
function closeRetirement() {
    if (!retirementForm.processing) {
        retirementOpen.value = false;
        retirementServerError.value = '';
        retirementForm.clearErrors();
    }
}
function retireCourse() {
    retirementServerError.value = '';
    retirementForm.post(route('platform.courses.retire', props.course.id), {
        preserveScroll: true,
        onSuccess: () => {
            retirementOpen.value = false;
            retirementForm.reset();
        },
        onError: (errors) => {
            if (Object.keys(errors).some((key) => key !== 'reason')) {
                retirementServerError.value = 'Course tidak dapat ditutup. Muat ulang halaman dan coba lagi.';
            }
        },
    });
}
function stayOnOverview() { pendingVisit.value = null; }
function leaveOverview() {
    if (!pendingVisit.value) return;
    const { url, completed, cancelled, interrupted, ...options } = pendingVisit.value;
    pendingVisit.value = null;
    allowNextVisit = true;
    router.visit(url, options);
}
</script>

<template>
    <Head title="Overview Course" />
    <AppLayout title="Course Builder">
        <CourseBuilderShell :course="course" active="overview">
            <template #actions><BaseButton v-if="!editable && course.published && !course.retired_at" :loading="cloning" @click="createDraft">{{ cloning ? 'Membuat Draft…' : 'Create Draft to Edit' }}</BaseButton></template>
            <BaseAlert v-if="!editable && !course.retired_at" variant="info" title="Published version is immutable">Informasi berikut bersifat read-only. Buat draft baru untuk melakukan perubahan.</BaseAlert>
            <BaseAlert v-if="serverError" variant="danger">{{ serverError }}</BaseAlert>
            <BaseAlert v-if="saved" variant="success">{{ saved }}</BaseAlert>
            <form class="card p-5 sm:p-7" @submit.prevent="save">
                <h2 class="font-display text-xl t-ink">Informasi Course</h2>
                <div class="mt-6 grid gap-5 lg:grid-cols-2">
                    <BaseInput id="overview-code" :model-value="course.code" label="Kode Course" disabled hint="Kode Course tidak dapat diubah." />
                    <BaseInput id="overview-duration" v-model.number="form.estimated_duration_minutes" type="number" label="Estimasi durasi (menit)" :disabled="!editable" :error="form.errors.estimated_duration_minutes" />
                    <BaseInput id="overview-title" v-model="form.title" label="Judul" class="lg:col-span-2" :disabled="!editable" :error="form.errors.title" required />
                    <BaseTextarea id="overview-description" v-model="form.description" label="Deskripsi" class="lg:col-span-2" :disabled="!editable" :error="form.errors.description" :rows="5" />
                </div>
                <fieldset class="mt-6" :disabled="!editable"><legend class="font-semibold t-ink">Learning objectives</legend><div class="mt-3 space-y-3"><div v-for="(_, index) in form.learning_objectives" :key="index" class="flex items-start gap-2"><BaseInput :id="`overview-objective-${index}`" v-model="form.learning_objectives[index]" :label="`Objective ${index + 1}`" :error="form.errors[`learning_objectives.${index}`]" class="flex-1" /><BaseButton v-if="editable" variant="ghost" :aria-label="`Hapus objective ${index + 1}`" @click="removeObjective(index)">Hapus</BaseButton></div></div><BaseButton v-if="editable" class="mt-3" variant="secondary" :disabled="form.learning_objectives.length >= 100" @click="addObjective">Tambah objective</BaseButton></fieldset>
                <p class="sr-only" aria-live="polite">{{ saved || serverError }}</p>
                <div v-if="editable" class="mt-7 flex justify-end"><BaseButton type="submit" :loading="form.processing" :disabled="!isDirty">{{ form.processing ? 'Menyimpan…' : 'Simpan Overview' }}</BaseButton></div>
            </form>
            <section v-if="!course.retired_at" class="card border p-5 sm:p-7" style="border-color:var(--danger)" aria-labelledby="course-lifecycle-heading">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-wide" style="color:var(--danger)">Danger Zone</p>
                        <h2 id="course-lifecycle-heading" class="font-display mt-2 text-xl t-ink">Retirement Course</h2>
                        <p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Penutupan bersifat permanen pada fase ini. Course tidak dapat diedit atau dipublikasikan lagi dan tidak tersedia untuk penugasan baru.</p>
                    </div>
                    <BaseButton variant="danger" class="w-full shrink-0 sm:w-auto" aria-label="Retire Course" @click="openRetirement">
                        <svg aria-hidden="true" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3 2.8 20h18.4L12 3Z"/><path d="M12 9v5m0 3h.01"/></svg>
                        Retire Course
                    </BaseButton>
                </div>
            </section>
            <section v-else class="card p-5 sm:p-7" aria-labelledby="retired-details-heading">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide t-muted">Lifecycle</p>
                        <h2 id="retired-details-heading" class="font-display mt-2 text-xl t-ink">Retired</h2>
                    </div>
                    <p class="text-sm t-muted"><span class="font-semibold t-ink">Ditutup:</span> <time :datetime="course.retired_at">{{ retiredAt }}</time></p>
                </div>
            </section>
        </CourseBuilderShell>
        <Modal :show="retirementOpen" max-width="lg" :closeable="!retirementForm.processing" @close="closeRetirement">
            <form class="p-6 sm:p-8" aria-labelledby="retirement-dialog-title" @submit.prevent="retireCourse">
                <div class="flex items-start gap-3">
                    <span class="mt-1 flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl" style="background:var(--danger-bg);color:var(--danger)" aria-hidden="true">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3 2.8 20h18.4L12 3Z"/><path d="M12 9v5m0 3h.01"/></svg>
                    </span>
                    <div>
                        <h2 id="retirement-dialog-title" class="font-display text-xl font-semibold t-ink">Retire Course secara permanen?</h2>
                        <p class="mt-2 text-sm leading-6 t-muted">Retirement tidak dapat dibatalkan pada fase ini. Dampaknya:</p>
                    </div>
                </div>
                <ul class="mt-5 space-y-2 rounded-2xl border p-4 text-sm leading-6 t-ink" style="border-color:var(--line);background:var(--surface-2)">
                    <li>Penugasan baru dan penambahan Course ke Package dihentikan.</li>
                    <li>Authoring, perubahan Draft, dan publikasi dihentikan.</li>
                    <li>Penugasan learner yang sudah ada tetap berjalan.</li>
                    <li>Progress dan bukti historis tetap tersimpan; learner yang memenuhi syarat masih dapat menyelesaikan Course dan menerima sertifikat.</li>
                </ul>
                <div class="mt-5">
                    <BaseTextarea
                        id="retirement-reason"
                        v-model="retirementForm.reason"
                        label="Alasan retirement"
                        hint="Wajib diisi, maksimal 1.000 karakter."
                        :maxlength="1000"
                        :error="retirementForm.errors.reason"
                        :disabled="retirementForm.processing"
                        :rows="4"
                        required
                    />
                </div>
                <BaseAlert v-if="retirementServerError || retirementForm.errors.course_id" class="mt-4" variant="danger">
                    {{ retirementServerError || retirementForm.errors.course_id }}
                </BaseAlert>
                <div class="mt-7 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <BaseButton variant="secondary" :disabled="retirementForm.processing" @click="closeRetirement">Batal</BaseButton>
                    <BaseButton type="submit" variant="danger" :loading="retirementForm.processing" :disabled="retirementForm.processing">
                        {{ retirementForm.processing ? 'Menutup Course…' : 'Konfirmasi Retire Course' }}
                    </BaseButton>
                </div>
            </form>
        </Modal>
        <ConfirmationDialog
            :show="pendingVisit !== null"
            title="Tinggalkan perubahan Overview?"
            description="Perubahan Overview yang belum disimpan akan hilang jika Anda meninggalkan halaman ini."
            confirm-label="Tinggalkan tanpa menyimpan"
            cancel-label="Tetap di sini"
            destructive
            @cancel="stayOnOverview"
            @confirm="leaveOverview"
        />
    </AppLayout>
</template>
