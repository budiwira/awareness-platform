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

const props = defineProps({ course: { type: Object, required: true } });
const editable = computed(() => Boolean(props.course.draft));
const version = computed(() => props.course.draft ?? props.course.published);
const saved = ref('');
const serverError = ref('');
const cloning = ref(false);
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
            <BaseAlert v-if="!editable" variant="info" title="Published version is immutable">Informasi berikut bersifat read-only. Buat draft baru untuk melakukan perubahan.</BaseAlert>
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
        </CourseBuilderShell>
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
