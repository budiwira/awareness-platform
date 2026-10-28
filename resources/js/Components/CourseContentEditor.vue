<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import CourseArticleEditor from '@/Components/CourseArticleEditor.vue';
import CourseCaseStudyEditor from '@/Components/CourseCaseStudyEditor.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';

const props = defineProps({ course: Object, version: Object, module: Object, item: { type: Object, default: null }, type: String, readiness: { type: Object, default: null } });
const emit = defineEmits(['close']);
const kind = computed(() => props.item?.type ?? props.type);
const editing = computed(() => Boolean(props.item));
const uploadState = ref({ loading: false, error: '', success: '', kind: '', filename: '', progress: 0 });
const uploadController = ref(null);
const imageMetadataOpen = ref(false);
const currentMediaNames = { video: props.item?.video?.media?.original_filename ?? '', poster: props.item?.video?.poster?.original_filename ?? '' };
const pendingMediaNames = ref({ video: '', poster: '' });
const captions = ref([...(props.item?.video?.captions ?? [])]);
const captionEditing = ref(null);
const captionBusy = ref(false);
const captionError = ref('');
const captionPendingName = ref('');
const questions = ref([...(props.item?.quiz?.questions ?? [])]);
const questionEditing = ref(null);
const questionBusy = ref(false);
const questionError = ref('');
const decision = ref(null);
const decisionBusy = ref(false);
const purposeOptions = [
    { value: 'pretest', label: 'Pre-test', description: 'Mengukur pengetahuan learner sebelum mempelajari konten.' },
    { value: 'knowledge_check', label: 'Knowledge Check', description: 'Asesmen formatif singkat untuk memperkuat materi yang baru dipelajari.' },
    { value: 'module_quiz', label: 'Module Quiz', description: 'Asesmen yang mencakup satu modul atau topik.' },
    { value: 'posttest', label: 'Post-test', description: 'Asesmen setelah konten pembelajaran untuk mengevaluasi pemahaman akhir.' },
];
const form = useForm({
    title: props.item?.title ?? '', is_required: props.item?.is_required ?? true,
    estimated_duration_seconds: props.item?.estimated_duration_seconds ?? null,
    content_html: props.item?.article?.content_html ?? '<p><br></p>',
    source_type: props.item?.video?.source_type ?? 'private', media_asset_id: props.item?.video?.media_asset_id ?? null,
    external_video_id: props.item?.video?.external_video_id ?? '', duration_seconds: props.item?.video?.duration_seconds ?? null,
    poster_media_asset_id: props.item?.video?.poster_media_asset_id ?? null,
    purpose: props.item?.quiz?.purpose ?? 'knowledge_check', base_attempt_limit: props.item?.quiz?.base_attempt_limit ?? 1,
    passing_score: props.item?.quiz?.passing_score ?? 70,
    duration_minutes: props.item?.quiz?.duration_minutes ?? null, learner_instructions: props.item?.quiz?.learner_instructions ?? '',
    instructions: props.item?.case_study?.instructions ?? '',
});
const selectedPurpose = computed(() => purposeOptions.find((option) => option.value === form.purpose));
const captionForm = useForm({ language_code: 'id', label: '', media_asset_id: null, is_default: false });
const questionForm = useForm({ question: '', options: ['', ''], correct_index: 0, explanation: '' });
watch(() => props.item?.quiz?.questions, (value) => { questions.value = [...(value ?? [])]; }, { deep: true });

function itemPayload() {
    const common = { title: form.title, is_required: form.is_required, estimated_duration_seconds: form.estimated_duration_seconds };
    if (kind.value === 'article') return { ...common, content_html: form.content_html };
    if (kind.value === 'video') return {
        ...common, source_type: form.source_type,
        media_asset_id: form.source_type === 'private' ? form.media_asset_id : null,
        external_video_id: form.source_type === 'private' ? null : form.external_video_id,
        duration_seconds: form.duration_seconds, poster_media_asset_id: form.poster_media_asset_id,
    };
    if (kind.value === 'case_study') return { ...common, instructions: form.instructions || null };
    return { ...common, purpose: form.purpose, base_attempt_limit: form.base_attempt_limit, passing_score: form.passing_score, duration_minutes: form.duration_minutes, learner_instructions: form.learner_instructions };
}
function requestClose() {
    if (form.processing || uploadState.value.loading) return;
    if (form.isDirty) {
        decision.value = { kind: 'close' };
        return;
    }
    emit('close');
}
defineExpose({ requestClose });
function submit() {
    if (uploadState.value.loading) return;
    const data = editing.value ? itemPayload() : { type: kind.value, ...itemPayload() };
    const options = { preserveScroll: true, onSuccess: () => emit('close') };
    form.transform(() => data);
    if (!editing.value) form.post(route('platform.courses.items.store', [props.course.id, props.module.id]), options);
    else form.patch(route(`platform.courses.items.${kind.value === 'case_study' ? 'case-study' : kind.value}.update`, [props.course.id, props.module.id, props.item.id]), options);
}
async function upload(file, mediaKind) {
    if (uploadState.value.loading) throw new Error('Upload lain masih berlangsung.');
    const controller = new AbortController();
    uploadController.value = controller;
    uploadState.value = { loading: true, error: '', success: '', kind: mediaKind, filename: file.name, progress: 0 };
    const data = new FormData(); data.append('kind', mediaKind); data.append('file', file);
    try {
        const response = await axios.post(route('platform.courses.media.store', [props.course.id, props.version.id]), data, {
            signal: controller.signal,
            onUploadProgress: ({ loaded, total }) => {
                uploadState.value.progress = total ? Math.min(100, Math.round((loaded / total) * 100)) : 0;
            },
        });
        const label = mediaKind === 'poster' ? 'Poster' : mediaKind === 'video' ? 'Video' : mediaKind === 'caption' ? 'Caption' : 'Media';
        uploadState.value = { loading: false, error: '', success: `${label} selesai diunggah. Simpan perubahan untuk menerapkannya.`, kind: mediaKind, filename: file.name, progress: 100 };
        return response.data;
    } catch (error) {
        const cancelled = axios.isCancel(error) || error.code === 'ERR_CANCELED';
        uploadState.value = { loading: false, error: cancelled ? 'Upload dibatalkan. File saat ini tidak berubah.' : (Object.values(error.response?.data?.errors ?? {}).flat()[0] ?? error.response?.data?.message ?? 'Upload media gagal. Pilih ulang file untuk mencoba lagi.'), success: '', kind: mediaKind, filename: file.name, progress: 0 };
        throw error;
    } finally {
        if (uploadController.value === controller) uploadController.value = null;
    }
}
function cancelUpload() { uploadController.value?.abort(); }
async function articleUpload(file) { return (await upload(file, 'image')).url; }
function handleArticleUploadState(state) {
    if (state.loading) return;
    uploadState.value = { ...uploadState.value, loading: false, error: state.error ?? '', success: state.success ?? '' };
}
async function setMedia(event, mediaKind) {
    const file = event.target.files?.[0]; event.target.value = ''; if (!file) return;
    try { const asset = await upload(file, mediaKind); form[mediaKind === 'video' ? 'media_asset_id' : 'poster_media_asset_id'] = asset.id; pendingMediaNames.value[mediaKind] = asset.original_filename; } catch { /* surfaced in uploadState */ }
}
async function saveCaption() {
    captionBusy.value = true; captionError.value = '';
    try {
        const payload = { language_code: captionForm.language_code, label: captionForm.label, media_asset_id: captionForm.media_asset_id, is_default: captionForm.is_default };
        const args = [props.course.id, props.version.id, props.module.id, props.item.id];
        const response = captionEditing.value
            ? await axios.patch(route('platform.courses.captions.update', [...args, captionEditing.value.id]), payload)
            : await axios.post(route('platform.courses.captions.store', args), payload);
        const index = captions.value.findIndex((caption) => caption.id === response.data.id);
        if (index >= 0) captions.value[index] = response.data; else captions.value.push(response.data);
        if (response.data.is_default) captions.value = captions.value.map((caption) => ({ ...caption, is_default: caption.id === response.data.id }));
        resetCaption();
    } catch (error) { captionError.value = Object.values(error.response?.data?.errors ?? {}).flat()[0] ?? 'Caption gagal disimpan.'; }
    finally { captionBusy.value = false; }
}
async function uploadCaption(event) { const file = event.target.files?.[0]; event.target.value = ''; if (!file) return; try { const asset = await upload(file, 'caption'); captionForm.media_asset_id = asset.id; captionPendingName.value = asset.original_filename; captionForm.label ||= asset.original_filename ?? 'Caption'; } catch { /* surfaced */ } }
function editCaption(caption) { captionEditing.value = caption; captionPendingName.value = ''; captionForm.language_code = caption.language_code; captionForm.label = caption.label; captionForm.media_asset_id = caption.media?.id; captionForm.is_default = caption.is_default; }
function resetCaption() { captionEditing.value = null; captionPendingName.value = ''; captionForm.reset(); captionForm.clearErrors(); }
function deleteCaption(caption) { if (!decisionBusy.value) decision.value = { kind: 'caption', caption }; }

function addOption() { if (questionForm.options.length < 6) questionForm.options.push(''); }
function removeOption(index) { if (questionForm.options.length <= 2) return; questionForm.options.splice(index, 1); if (questionForm.correct_index >= questionForm.options.length) questionForm.correct_index = 0; }
function editQuestion(question) { questionEditing.value = question; questionForm.question = question.question; questionForm.options = [...question.options]; questionForm.correct_index = question.correct_index; questionForm.explanation = question.explanation ?? ''; }
function resetQuestion() { questionEditing.value = null; questionForm.reset(); questionForm.options = ['', '']; questionForm.correct_index = 0; questionError.value = ''; }
function saveQuestion() {
    questionBusy.value = true; questionError.value = '';
    const args = [props.course.id, props.module.id, props.item.id];
    const options = { preserveScroll: true, only: ['curriculum'], onSuccess: () => { resetQuestion(); }, onError: (errors) => { questionError.value = Object.values(errors).flat()[0] ?? 'Pertanyaan gagal disimpan.'; }, onFinish: () => { questionBusy.value = false; } };
    const payload = questionForm.data();
    if (questionEditing.value) router.patch(route('platform.courses.questions.update', [...args, questionEditing.value.id]), payload, options);
    else router.post(route('platform.courses.questions.store', args), payload, options);
}
function deleteQuestion(question) { if (!decisionBusy.value) decision.value = { kind: 'question', question }; }
async function confirmDecision() {
    if (!decision.value || decisionBusy.value) return;
    if (decision.value.kind === 'close') {
        decision.value = null;
        emit('close');
        return;
    }
    decisionBusy.value = true;
    if (decision.value.kind === 'caption') {
        const caption = decision.value.caption;
        try {
            await axios.delete(route('platform.courses.captions.destroy', [props.course.id, props.version.id, props.module.id, props.item.id, caption.id]));
            captions.value = captions.value.filter((entry) => entry.id !== caption.id);
            decision.value = null;
        } catch (error) {
            captionError.value = error.response?.data?.message ?? 'Caption gagal dihapus.';
        } finally {
            decisionBusy.value = false;
        }
        return;
    }
    const question = decision.value.question;
    router.delete(route('platform.courses.questions.destroy', [props.course.id, props.module.id, props.item.id, question.id]), {
        preserveScroll: true,
        only: ['curriculum'],
        onSuccess: () => { decision.value = null; },
        onError: (errors) => { questionError.value = Object.values(errors).flat()[0] ?? 'Pertanyaan gagal dihapus.'; },
        onFinish: () => { decisionBusy.value = false; },
    });
}
function reorderQuestion(index, direction) {
    const target = index + direction; if (target < 0 || target >= questions.value.length) return;
    const previous = [...questions.value]; const next = [...questions.value]; [next[index], next[target]] = [next[target], next[index]]; questions.value = next;
    router.put(route('platform.courses.questions.reorder', [props.course.id, props.module.id, props.item.id]), { question_ids: next.map((question) => question.id) }, { preserveScroll: true, only: ['curriculum'], onError: (errors) => { questions.value = previous; questionError.value = Object.values(errors).flat()[0] ?? 'Urutan pertanyaan gagal disimpan.'; } });
}
</script>

<template>
    <form class="max-h-[92vh] overflow-y-auto p-5 sm:p-7" :class="kind === 'article' ? 'article-authoring-workspace' : ''" :aria-labelledby="`content-editor-${kind}`" @submit.prevent="submit">
        <div class="flex items-start justify-between gap-4" :inert="imageMetadataOpen"><div><p class="text-sm font-semibold uppercase tracking-wide" style="color:var(--brand-contrast)">{{ editing ? 'Edit' : 'Add' }} {{ kind }}</p><h2 :id="`content-editor-${kind}`" class="font-display mt-1 text-2xl capitalize t-ink">{{ editing ? `Edit ${kind}` : `Add ${kind}` }}</h2></div><button type="button" class="flex h-11 w-11 items-center justify-center rounded-xl t-muted transition duration-150 hover:bg-[var(--surface-2)] active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:cursor-not-allowed disabled:opacity-50" aria-label="Tutup editor" :disabled="uploadState.loading" @click="requestClose">×</button></div>
        <BaseAlert v-if="uploadState.error" class="mt-5" variant="danger">{{ uploadState.error }}</BaseAlert><BaseAlert v-if="uploadState.success" class="mt-5" variant="success">{{ uploadState.success }}</BaseAlert>
        <div v-if="uploadState.loading" class="mt-5 rounded-2xl border p-4" style="border-color:var(--line);background:var(--surface-2)" role="status" aria-live="polite">
            <div class="flex items-center justify-between gap-4"><p class="text-sm font-semibold t-ink">Mengunggah {{ uploadState.filename }}…</p><BaseButton size="sm" variant="ghost" type="button" @click="cancelUpload">Batalkan upload</BaseButton></div>
            <div class="mt-3 h-2 overflow-hidden rounded-full" style="background:var(--surface)" role="progressbar" aria-label="Progres upload" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="uploadState.progress"><div class="h-full rounded-full transition-[width] duration-200 motion-reduce:transition-none" style="background:var(--brand)" :style="{ width: `${uploadState.progress}%` }"></div></div>
            <p class="mt-2 text-xs tabular-nums t-muted">{{ uploadState.progress ? `${uploadState.progress}%` : 'Menyiapkan upload…' }} Jangan tutup editor sampai upload selesai.</p>
        </div>
        <div class="mt-6 grid gap-5 sm:grid-cols-2" :inert="imageMetadataOpen"><BaseInput id="item-title" v-model="form.title" :label="kind === 'quiz' ? 'Judul Quiz' : 'Judul item'" class="sm:col-span-2" :error="form.errors.title" required /><BaseInput id="item-duration" v-model.number="form.estimated_duration_seconds" type="number" label="Estimasi durasi (detik)" :error="form.errors.estimated_duration_seconds" /><label class="flex min-h-11 items-center gap-3 self-end rounded-2xl border px-4 t-ink" style="border-color:var(--line)"><input v-model="form.is_required" type="checkbox" class="rounded" />Item wajib</label></div>

        <section v-if="kind === 'article'" class="mt-6"><div :inert="imageMetadataOpen"><h3 class="font-display text-lg t-ink">Konten artikel</h3><p class="mt-1 text-sm t-muted">Gunakan format yang tersedia. Gambar wajib diunggah melalui storage Course dan memiliki alt text.</p></div><div class="mt-3"><CourseArticleEditor v-model="form.content_html" :upload-handler="articleUpload" @upload-state="handleArticleUploadState" @image-panel-state="imageMetadataOpen = $event" /></div><p v-if="form.errors.content_html" class="mt-2 text-sm" style="color:var(--danger)" role="alert">{{ form.errors.content_html }}</p></section>

        <section v-if="kind === 'video'" class="mt-6 space-y-5"><h3 class="font-display text-lg t-ink">Sumber video</h3><BaseSelect id="video-source" v-model="form.source_type" label="Jenis sumber"><option value="private">File privat</option><option value="youtube">YouTube</option><option value="vimeo">Vimeo</option></BaseSelect><BaseInput v-if="form.source_type !== 'private'" id="provider-id" v-model="form.external_video_id" :label="`ID video ${form.source_type === 'youtube' ? 'YouTube' : 'Vimeo'}`" hint="Masukkan ID dari penyedia, bukan URL atau kode embed." :error="form.errors.external_video_id" required /><BaseAlert v-if="form.source_type !== 'private'" variant="warning">Caption YouTube/Vimeo dikelola oleh penyedia dan tidak dapat diverifikasi SecurAware. Pastikan caption tersedia di platform penyedia.<span v-if="form.is_required"> Video eksternal wajib juga dapat menjadi penghambat publikasi karena telemetri progres otoritatif tidak tersedia.</span></BaseAlert><div v-if="form.source_type === 'private'" class="rounded-2xl border p-4" style="border-color:var(--line)"><label class="text-sm font-semibold t-ink" for="private-video">File video privat</label><input id="private-video" type="file" accept="video/mp4,video/webm" class="mt-2 block w-full text-sm t-muted" :disabled="uploadState.loading" @change="setMedia($event, 'video')"><p class="mt-2 text-xs t-muted">Format MP4 atau WebM, maksimum 500 MB.</p><p v-if="currentMediaNames.video" class="mt-2 text-xs t-muted">File saat ini: <strong class="t-ink">{{ currentMediaNames.video }}</strong></p><p v-if="pendingMediaNames.video" class="mt-1 text-xs" style="color:var(--brand-contrast)">Pengganti siap disimpan: <strong>{{ pendingMediaNames.video }}</strong></p><p class="mt-2 text-xs leading-5 t-muted">Caption WebVTT akan dirender oleh SecurAware. Video privat wajib memiliki minimal satu caption valid sebelum publikasi.</p><p v-if="form.errors.media_asset_id" class="mt-1 text-sm" style="color:var(--danger)">{{ form.errors.media_asset_id }}</p></div><div class="rounded-2xl border p-4" style="border-color:var(--line)"><label class="text-sm font-semibold t-ink" for="video-poster">Poster opsional</label><input id="video-poster" type="file" accept="image/jpeg,image/png,image/webp" class="mt-2 block w-full text-sm t-muted" :disabled="uploadState.loading" @change="setMedia($event, 'poster')"><p class="mt-2 text-xs t-muted">Format JPEG, PNG, atau WebP, maksimum 10 MB.</p><p v-if="currentMediaNames.poster" class="mt-2 text-xs t-muted">Poster saat ini: <strong class="t-ink">{{ currentMediaNames.poster }}</strong></p><p v-if="pendingMediaNames.poster" class="mt-1 text-xs" style="color:var(--brand-contrast)">Poster pengganti siap disimpan: <strong>{{ pendingMediaNames.poster }}</strong></p></div><div><BaseInput id="video-duration" v-model.number="form.duration_seconds" type="number" label="Durasi video (detik)" :error="form.errors.duration_seconds" required /><p class="mt-2 text-xs t-muted">Masukkan durasi aktual file. Nilai ini membantu progres learner dan validasi penyelesaian.</p></div>
            <div v-if="editing" class="border-t pt-5" style="border-color:var(--line)"><h3 class="font-display text-lg t-ink">Caption</h3><p class="mt-1 text-xs t-muted">Unggah WebVTT (.vtt), maksimum 2 MB. Gunakan kode bahasa seperti id atau en-US dan pilih satu caption utama bila tersedia.</p><div v-if="captions.length" class="mt-3 space-y-2"><div v-for="caption in captions" :key="caption.id" class="flex flex-col gap-3 rounded-2xl border p-3 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--line)"><div><strong class="t-ink">{{ caption.label }}</strong><p class="text-xs t-muted">{{ caption.language_code }} · {{ caption.media?.original_filename }} <BaseBadge v-if="caption.is_default" variant="success" size="sm">Utama</BaseBadge></p></div><div class="flex gap-2"><BaseButton size="sm" variant="secondary" @click="editCaption(caption)">Edit</BaseButton><BaseButton size="sm" variant="danger" @click="deleteCaption(caption)">Hapus</BaseButton></div></div></div><p v-else class="mt-2 text-sm t-muted">Belum ada caption.</p><BaseAlert v-if="captionError" class="mt-3" variant="danger">{{ captionError }}</BaseAlert><div class="mt-4 grid gap-3 rounded-2xl bg-[var(--surface-2)] p-4 sm:grid-cols-2"><BaseInput id="caption-language" v-model="captionForm.language_code" label="Kode bahasa" placeholder="id atau en-US" /><BaseInput id="caption-label" v-model="captionForm.label" label="Nama caption" /><label class="text-sm t-muted" for="caption-file">File WebVTT<input id="caption-file" type="file" accept="text/vtt,.vtt" class="mt-2 block w-full" :disabled="uploadState.loading" @change="uploadCaption"></label><label class="flex min-h-11 items-center gap-2 t-ink"><input v-model="captionForm.is_default" type="checkbox">Jadikan caption utama</label><p v-if="captionEditing?.media?.original_filename" class="text-xs t-muted sm:col-span-2">File saat ini: <strong class="t-ink">{{ captionEditing.media.original_filename }}</strong></p><p v-if="captionPendingName" class="text-xs sm:col-span-2" style="color:var(--brand-contrast)">File baru siap diterapkan: <strong>{{ captionPendingName }}</strong></p><div class="sm:col-span-2 flex flex-wrap justify-end gap-2"><BaseButton v-if="captionEditing" variant="ghost" @click="resetCaption">Batal edit</BaseButton><BaseButton :loading="captionBusy" :disabled="!captionForm.media_asset_id || uploadState.loading" @click="saveCaption">{{ captionEditing ? 'Perbarui caption' : 'Tambah caption' }}</BaseButton></div></div></div>
        </section>

        <section v-if="kind === 'quiz'" class="mt-6 space-y-5"><h3 class="font-display text-lg t-ink">Pengaturan Quiz</h3><div class="grid gap-5 sm:grid-cols-2"><div><BaseSelect id="quiz-purpose" v-model="form.purpose" label="Tujuan Quiz"><option v-for="option in purposeOptions" :key="option.value" :value="option.value">{{ option.label }}</option></BaseSelect><p class="mt-2 text-xs t-muted">{{ selectedPurpose?.description }}</p></div><BaseInput id="attempt-limit" v-model.number="form.base_attempt_limit" type="number" label="Batas percobaan" :error="form.errors.base_attempt_limit" required /><BaseInput id="passing-score" v-model.number="form.passing_score" type="number" label="Nilai lulus (%)" :error="form.errors.passing_score" required /><BaseInput id="quiz-duration" v-model.number="form.duration_minutes" type="number" label="Durasi Quiz (menit)" :error="form.errors.duration_minutes" /><BaseTextarea id="quiz-instructions" v-model="form.learner_instructions" label="Instruksi learner" class="sm:col-span-2" :error="form.errors.learner_instructions" /></div>
            <div v-if="editing" class="border-t pt-5" style="border-color:var(--line)"><div class="flex items-center justify-between"><h3 class="font-display text-lg t-ink">Questions</h3><BaseBadge variant="neutral">{{ questions.length }}</BaseBadge></div><BaseAlert v-if="questionError" class="mt-3" variant="danger">{{ questionError }}</BaseAlert><div v-if="questions.length" class="mt-3 space-y-3"><article v-for="(question, index) in questions" :key="question.id" class="rounded-2xl border p-4" style="border-color:var(--line)"><div class="flex items-start gap-3"><span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[var(--brand-soft)] text-sm font-bold">{{ index + 1 }}</span><div class="min-w-0 flex-1"><h4 class="font-semibold t-ink">{{ question.question }}</h4><ol class="mt-2 space-y-1 text-sm t-muted"><li v-for="(option, optionIndex) in question.options" :key="optionIndex" :class="optionIndex === question.correct_index ? 'font-semibold t-ink' : ''">{{ String.fromCharCode(65 + optionIndex) }}. {{ option }} <span v-if="optionIndex === question.correct_index">· Jawaban benar</span></li></ol><p v-if="question.explanation" class="mt-2 text-xs t-muted">{{ question.explanation }}</p></div></div><div class="mt-3 flex flex-wrap justify-end gap-2"><BaseButton size="sm" variant="ghost" :disabled="index === 0" @click="reorderQuestion(index, -1)">Naik</BaseButton><BaseButton size="sm" variant="ghost" :disabled="index === questions.length - 1" @click="reorderQuestion(index, 1)">Turun</BaseButton><BaseButton size="sm" variant="secondary" @click="editQuestion(question)">Edit</BaseButton><BaseButton size="sm" variant="danger" @click="deleteQuestion(question)">Hapus</BaseButton></div></article></div><div class="mt-4 rounded-2xl bg-[var(--surface-2)] p-4"><h4 class="font-semibold t-ink">{{ questionEditing ? 'Edit pertanyaan' : 'Tambah pertanyaan' }}</h4><div class="mt-3 grid gap-3"><BaseTextarea id="question-text" v-model="questionForm.question" label="Pertanyaan" /><fieldset><legend class="text-sm t-muted">Pilihan dan jawaban benar</legend><div class="mt-2 space-y-2"><div v-for="(_, index) in questionForm.options" :key="index" class="flex items-center gap-2"><input v-model.number="questionForm.correct_index" type="radio" :value="index" :aria-label="`Jadikan pilihan ${index + 1} jawaban benar`"><BaseInput :id="`option-${index}`" v-model="questionForm.options[index]" :label="`Pilihan ${index + 1}`" class="flex-1" /><BaseButton variant="ghost" :disabled="questionForm.options.length <= 2" @click="removeOption(index)">Hapus</BaseButton></div></div><BaseButton class="mt-2" size="sm" variant="secondary" :disabled="questionForm.options.length >= 6" @click="addOption">Tambah pilihan</BaseButton></fieldset><BaseTextarea id="question-explanation" v-model="questionForm.explanation" label="Penjelasan (opsional)" /></div><div class="mt-4 flex justify-end gap-2"><BaseButton v-if="questionEditing" variant="ghost" @click="resetQuestion">Batal edit</BaseButton><BaseButton :loading="questionBusy" @click="saveQuestion">{{ questionEditing ? 'Update pertanyaan' : 'Tambah pertanyaan' }}</BaseButton></div></div></div>
        </section>

        <section v-if="kind === 'case_study'" class="mt-6 space-y-5">
            <div>
                <h3 class="font-display text-lg t-ink">Pengaturan Case Study</h3>
                <p class="mt-1 text-sm leading-6 t-muted">Draf boleh disimpan tanpa adegan. Kesiapan publikasi tetap ditentukan oleh pemeriksaan server.</p>
            </div>
            <BaseTextarea id="case-study-instructions" v-model="form.instructions" label="Instruksi learner (opsional)" :error="form.errors.instructions" />
            <CourseCaseStudyEditor
                v-if="editing"
                :course="course"
                :module="module"
                :item="item"
                :readiness="readiness"
            />
            <BaseAlert v-else variant="info">Simpan item terlebih dahulu, lalu buka kembali editor untuk menambahkan adegan dan opsi respons.</BaseAlert>
        </section>

        <div class="editor-actions mt-7 flex flex-col-reverse gap-2 border-t pt-5 sm:flex-row sm:justify-end" :inert="imageMetadataOpen" style="border-color:var(--line)"><BaseButton variant="ghost" :disabled="form.processing || uploadState.loading" @click="requestClose">Batal</BaseButton><BaseButton type="submit" :loading="form.processing" :disabled="uploadState.loading">{{ form.processing ? 'Menyimpan…' : uploadState.loading ? 'Menunggu upload…' : `Simpan ${kind}` }}</BaseButton></div>
        <p class="sr-only" aria-live="polite">{{ uploadState.error || uploadState.success || captionError || questionError }}</p>
        <ConfirmationDialog
            :show="decision !== null"
            :title="decision?.kind === 'close' ? 'Tinggalkan perubahan?' : decision?.kind === 'caption' ? 'Hapus caption?' : 'Hapus pertanyaan?'"
            :description="decision?.kind === 'close'
                ? 'Perubahan yang belum disimpan akan hilang jika editor ditutup.'
                : decision?.kind === 'caption'
                    ? `Caption “${decision?.caption?.label ?? ''}” akan dihapus dari video ini.`
                    : 'Pertanyaan akan dihapus dari Quiz ini. Tindakan ini tidak dapat dibatalkan.'"
            :confirm-label="decision?.kind === 'close' ? 'Tinggalkan tanpa menyimpan' : decision?.kind === 'caption' ? 'Hapus caption' : 'Hapus pertanyaan'"
            :processing-label="decision?.kind === 'caption' ? 'Menghapus caption…' : 'Menghapus pertanyaan…'"
            :processing="decisionBusy"
            destructive
            cancel-label="Tetap di sini"
            @cancel="decision = null"
            @confirm="confirmDecision"
        />
    </form>
</template>

<style scoped>
.article-authoring-workspace{min-height:min(92vh,900px)}
.article-authoring-workspace .editor-actions{position:sticky;bottom:-1.75rem;z-index:20;margin-inline:-1.75rem;background:var(--surface);padding:1rem 1.75rem 1.25rem;box-shadow:0 -8px 20px color-mix(in srgb,var(--backdrop) 8%,transparent)}
@media (max-width:640px){.article-authoring-workspace .editor-actions{bottom:-1.25rem;margin-inline:-1.25rem;padding-inline:1.25rem}}
</style>
