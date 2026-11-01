<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import QuillEditor from '@/Components/QuillEditor.vue';
import { BaseAlert, BaseBadge, BaseButton } from '@/Components';

const props = defineProps({ challenge: { type: Object, default: null }, categories: { type: Array, required: true } });
const draft = computed(() => props.challenge?.draft ?? null);
const published = computed(() => props.challenge?.published ?? null);
const source = draft.value ?? {
    title: '', description: '', category: 'security_investigation', difficulty: 'beginner', points: 100,
    review_required: true, hints: [], review: null,
};
const emptyReview = () => ({
    solution_explanation_html: '', security_concept_html: '', common_mistakes_html: '', remediation_html: '',
});
const form = useForm({
    title: source.title,
    description: source.description ?? '',
    category: source.category,
    difficulty: source.difficulty,
    points: source.points,
    flag: '',
    hints: (source.hints ?? []).map((hint) => ({
        position: hint.position,
        title: hint.title ?? '',
        body_html: hint.body_html ?? '',
        unlock_after_incorrect_attempts: hint.unlock_after_incorrect_attempts ?? 0,
    })),
    review: { ...emptyReview(), ...(source.review ?? {}) },
});
const confirmPublish = ref(false);
const confirmArchive = ref(false);
const creatingDraft = ref(false);
const reviewRequired = computed(() => draft.value?.review_required ?? source.review_required ?? true);
const flagStatus = computed(() => {
    if (draft.value?.requires_rekey) return { label: 'Perlu re-key', variant: 'warning', copy: 'Verifier lama perlu dikonfigurasi ulang. Masukkan flag canonical untuk membuat verifier baru.' };
    if (draft.value?.flag_configured) return { label: 'Terkonfigurasi', variant: 'published', copy: 'Verifier sudah dikonfigurasi. Masukkan flag saat menyimpan untuk konfirmasi aman atau untuk menggantinya; nilai lama tidak pernah ditampilkan kembali.' };
    return { label: 'Belum siap', variant: 'warning', copy: 'Flag belum dikonfigurasi dan tidak akan ditampilkan kembali setelah disimpan.' };
});

const normalizeHintPositions = () => form.hints.forEach((hint, index) => { hint.position = index + 1; });
const addHint = () => {
    if (form.hints.length >= 3) return;
    form.hints.push({ position: form.hints.length + 1, title: '', body_html: '', unlock_after_incorrect_attempts: 0 });
};
const removeHint = (index) => {
    form.hints.splice(index, 1);
    normalizeHintPositions();
};
const moveHint = (index, direction) => {
    const next = index + direction;
    if (next < 0 || next >= form.hints.length) return;
    [form.hints[index], form.hints[next]] = [form.hints[next], form.hints[index]];
    normalizeHintPositions();
};
const hintError = (index, field) => form.errors[`hints.${index}.${field}`] ?? null;
const reviewError = (field) => form.errors[`review.${field}`] ?? null;

const save = () => {
    normalizeHintPositions();
    if (props.challenge === null) {
        form.post(route('platform.ctf.store'), {
            onSuccess: () => { form.flag = ''; },
            onError: () => { form.flag = ''; },
        });
        return;
    }
    form.patch(route('platform.ctf.versions.update', [props.challenge.id, draft.value.id]), {
        preserveScroll: true,
        onSuccess: () => { form.flag = ''; },
        onError: () => { form.flag = ''; },
    });
};
const publish = () => form.post(route('platform.ctf.versions.publish', [props.challenge.id, draft.value.id]), {
    preserveScroll: true,
    onSuccess: () => { form.flag = ''; },
    onError: () => { form.flag = ''; },
    onFinish: () => { confirmPublish.value = false; },
});
const createDraft = () => {
    creatingDraft.value = true;
    form.post(route('platform.ctf.drafts.store', props.challenge.id), {
        preserveState: false,
        onFinish: () => { creatingDraft.value = false; },
    });
};
const archive = () => form.post(route('platform.ctf.archive', props.challenge.id), {
    onFinish: () => { confirmArchive.value = false; },
});
</script>

<template>
    <Head :title="challenge ? `CTF · ${draft?.title ?? published?.title}` : 'Buat Challenge CTF'" />
    <AppLayout title="Authoring CTF">
        <main class="ctf-authoring fade-in space-y-6">
            <section class="authoring-hero card p-6 sm:p-8">
                <Link :href="route('platform.ctf.index')" class="back-link min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">
                    <svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                    Kembali ke daftar
                </Link>
                <div class="mt-4 flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                    <div class="max-w-3xl"><p class="authoring-eyebrow">Authoring Platform</p><h1 class="font-display mt-2 text-3xl font-semibold t-ink">{{ draft?.title ?? published?.title ?? 'Buat challenge' }}</h1><p class="mt-3 text-sm leading-6 t-muted">{{ draft ? `Anda sedang mengedit Draft v${draft.version_number}.` : published ? `Versi v${published.version_number} sudah terbit dan hanya-baca.` : 'Challenge dibuat bersama Draft v1 dan belum tersedia untuk learner.' }}</p></div>
                    <div class="flex flex-wrap gap-2"><BaseBadge v-if="draft" variant="draft">Draft v{{ draft.version_number }}</BaseBadge><BaseBadge v-if="published" variant="published">Terbit v{{ published.version_number }}</BaseBadge><BaseBadge v-if="challenge?.lifecycle === 'archived'" variant="archived">Diarsipkan</BaseBadge></div>
                </div>
            </section>

            <BaseAlert v-if="Object.keys(form.errors).length" variant="danger" role="alert">Periksa kembali isian yang ditandai sebelum melanjutkan.</BaseAlert>

            <form v-if="!challenge || draft" class="space-y-6" @submit.prevent="save">
                <section class="card p-6 sm:p-8" aria-labelledby="definition-heading">
                    <div class="section-heading"><div><p class="authoring-eyebrow">Definisi challenge</p><h2 id="definition-heading" class="font-display mt-1 text-xl t-ink">Identitas dan penilaian</h2><p class="mt-2 text-sm t-muted">Konten dasar dan poin kompetitif versi ini.</p></div><BaseBadge variant="draft">Dapat diedit</BaseBadge></div>
                    <div class="mt-6 grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="md:col-span-2"><label for="ctf-title" class="field-label">Judul</label><input id="ctf-title" v-model="form.title" class="input mt-2 w-full" required maxlength="255" :aria-invalid="!!form.errors.title" :aria-describedby="form.errors.title ? 'ctf-title-error' : undefined"><p v-if="form.errors.title" id="ctf-title-error" role="alert" class="field-error">{{ form.errors.title }}</p></div>
                        <div class="md:col-span-2"><label for="ctf-description" class="field-label">Deskripsi tantangan</label><textarea id="ctf-description" v-model="form.description" class="input mt-2 w-full" rows="5" maxlength="2000" /></div>
                        <div><label for="ctf-category" class="field-label">Kategori</label><select id="ctf-category" v-model="form.category" class="input mt-2 w-full"><option v-for="category in categories" :key="category.key" :value="category.key">{{ category.label }}</option></select></div>
                        <div><label for="ctf-difficulty" class="field-label">Kesulitan</label><select id="ctf-difficulty" v-model="form.difficulty" class="input mt-2 w-full"><option value="beginner">Pemula</option><option value="intermediate">Menengah</option><option value="advanced">Lanjutan</option></select></div>
                        <div><label for="ctf-points" class="field-label">Poin</label><input id="ctf-points" v-model.number="form.points" class="input mt-2 w-full text-right tabular-nums" type="number" min="10" max="1000" required></div>
                        <div class="rounded-2xl border b-line bg-app p-5"><div class="flex items-start justify-between gap-3"><div><label for="ctf-flag" class="field-label">Flag rahasia</label><p class="mt-1 text-sm t-muted">{{ flagStatus.copy }}</p></div><BaseBadge :variant="flagStatus.variant">{{ flagStatus.label }}</BaseBadge></div><input id="ctf-flag" v-model="form.flag" class="input mt-4 w-full font-mono" type="password" autocomplete="new-password" maxlength="255" :required="Boolean(draft?.flag_configured || draft?.requires_rekey)"><p class="mt-2 text-xs t-muted">Nilai hanya dipakai untuk verifier dan pemeriksaan kebocoran konten, lalu dibuang.</p><p v-if="form.errors.flag" role="alert" class="field-error">{{ form.errors.flag }}</p></div>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="hints-heading">
                    <div class="section-heading"><div><p class="authoring-eyebrow">Bantuan bertahap</p><h2 id="hints-heading" class="font-display mt-1 text-xl t-ink">Hint</h2><p class="mt-2 text-sm t-muted">Judul hint dapat terlihat sebelum terbuka. Hindari detail yang membocorkan solusi.</p><p class="mt-1 text-sm font-medium" style="color: var(--brand-contrast)">Hint tidak mengurangi poin learner.</p></div><div class="text-right"><strong class="block text-2xl tabular-nums t-ink">{{ form.hints.length }}/3</strong><span class="text-xs t-muted">hint</span></div></div>
                    <div v-if="form.hints.length" class="mt-6 space-y-4">
                        <fieldset v-for="(hint, index) in form.hints" :key="index" class="hint-card rounded-2xl border b-line p-5">
                            <legend class="px-2 font-display font-semibold t-ink">Hint {{ index + 1 }}</legend>
                            <div class="mb-4 flex flex-wrap justify-end gap-2"><button type="button" class="icon-action" :aria-label="`Naikkan Hint ${index + 1}`" :disabled="index === 0 || form.processing" @click="moveHint(index, -1)"><svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" /></svg><span>Naik</span></button><button type="button" class="icon-action" :aria-label="`Turunkan Hint ${index + 1}`" :disabled="index === form.hints.length - 1 || form.processing" @click="moveHint(index, 1)"><svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" /></svg><span>Turun</span></button><button type="button" class="icon-action icon-action--danger" :aria-label="`Hapus Hint ${index + 1}`" :disabled="form.processing" @click="removeHint(index)"><svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12m-10 0l1 12h6l1-12m-6 0V4h4v3" /></svg><span>Hapus</span></button></div>
                            <input v-model.number="hint.position" type="hidden">
                            <div class="grid gap-5 md:grid-cols-2"><div><label :for="`hint-title-${index}`" class="field-label">Judul opsional</label><input :id="`hint-title-${index}`" v-model="hint.title" class="input mt-2 w-full" maxlength="255" :aria-describedby="`hint-title-help-${index}`"><p :id="`hint-title-help-${index}`" class="field-help">Judul dapat terlihat sebelum hint dibuka.</p><p v-if="hintError(index, 'title')" role="alert" class="field-error">{{ hintError(index, 'title') }}</p></div><div><label :for="`hint-threshold-${index}`" class="field-label">Terbuka setelah attempt salah</label><input :id="`hint-threshold-${index}`" v-model.number="hint.unlock_after_incorrect_attempts" class="input mt-2 w-full text-right tabular-nums" type="number" min="0" required><p class="field-help">Harus sama atau lebih besar dari hint sebelumnya.</p><p v-if="hintError(index, 'unlock_after_incorrect_attempts')" role="alert" class="field-error">{{ hintError(index, 'unlock_after_incorrect_attempts') }}</p></div><div class="md:col-span-2"><label class="field-label">Isi hint</label><div class="mt-2"><QuillEditor v-model="hint.body_html" :allow-media="false" compact :aria-label="`Isi Hint ${index + 1}`" placeholder="Tulis petunjuk bertahap tanpa membocorkan flag..." /></div><p v-if="hintError(index, 'body_html')" role="alert" class="field-error">{{ hintError(index, 'body_html') }}</p></div></div>
                        </fieldset>
                    </div>
                    <div v-else class="empty-panel mt-6"><svg aria-hidden="true" class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="M12 18h.01M9.5 9a2.5 2.5 0 115 0c0 1.8-2.5 2-2.5 4" /><circle cx="12" cy="12" r="9" /></svg><div><p class="font-semibold t-ink">Belum ada hint</p><p class="mt-1 text-sm t-muted">Challenge dapat diterbitkan tanpa hint.</p></div></div>
                    <BaseButton class="mt-5" type="button" variant="secondary" :disabled="form.hints.length >= 3 || form.processing" @click="addHint">Tambah Hint</BaseButton><p v-if="form.errors.hints" role="alert" class="field-error">{{ form.errors.hints }}</p>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="review-heading">
                    <div class="section-heading"><div><p class="authoring-eyebrow">Pembelajaran setelah solve</p><h2 id="review-heading" class="font-display mt-1 text-xl t-ink">Post-Solve Review</h2><p class="mt-2 text-sm t-muted">Review hanya tersedia setelah learner menyelesaikan versi challenge yang tepat.</p></div><BaseBadge :variant="reviewRequired ? 'warning' : 'neutral'">{{ reviewRequired ? 'Wajib sebelum terbit' : 'Opsional (grandfathered)' }}</BaseBadge></div>
                    <div class="mt-6 grid gap-6 lg:grid-cols-2"><div><label class="field-label">Solution Explanation <span v-if="reviewRequired" aria-hidden="true">*</span></label><div class="mt-2"><QuillEditor v-model="form.review.solution_explanation_html" :allow-media="false" compact aria-label="Solution Explanation" placeholder="Jelaskan jalur penyelesaian secara aman..." /></div><p v-if="reviewError('solution_explanation_html')" role="alert" class="field-error">{{ reviewError('solution_explanation_html') }}</p></div><div><label class="field-label">Security Concept <span v-if="reviewRequired" aria-hidden="true">*</span></label><div class="mt-2"><QuillEditor v-model="form.review.security_concept_html" :allow-media="false" compact aria-label="Security Concept" placeholder="Jelaskan konsep keamanan yang dipelajari..." /></div><p v-if="reviewError('security_concept_html')" role="alert" class="field-error">{{ reviewError('security_concept_html') }}</p></div><div><label class="field-label">Common Mistakes <span class="font-normal t-muted">(opsional)</span></label><div class="mt-2"><QuillEditor v-model="form.review.common_mistakes_html" :allow-media="false" compact aria-label="Common Mistakes" placeholder="Catat kesalahan umum learner..." /></div><p v-if="reviewError('common_mistakes_html')" role="alert" class="field-error">{{ reviewError('common_mistakes_html') }}</p></div><div><label class="field-label">Remediation <span v-if="reviewRequired" aria-hidden="true">*</span></label><div class="mt-2"><QuillEditor v-model="form.review.remediation_html" :allow-media="false" compact aria-label="Remediation" placeholder="Berikan langkah perbaikan yang dapat dilakukan..." /></div><p v-if="reviewError('remediation_html')" role="alert" class="field-error">{{ reviewError('remediation_html') }}</p></div></div><p v-if="form.errors.review" role="alert" class="field-error">{{ form.errors.review }}</p>
                </section>

                <section class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between"><BaseButton v-if="challenge" type="button" variant="secondary" :disabled="form.processing" @click="confirmArchive = true">Arsipkan challenge</BaseButton><span v-else /><div class="flex flex-col gap-3 sm:flex-row"><BaseButton type="submit" :loading="form.processing" :disabled="form.processing">{{ form.processing ? 'Menyimpan…' : challenge ? 'Simpan Draft' : 'Buat Draft v1' }}</BaseButton><BaseButton v-if="challenge" type="button" variant="secondary" :disabled="form.processing || !draft.flag_configured || !form.flag" @click="confirmPublish = true">Terbitkan Draft</BaseButton></div></section>
            </form>

            <section v-else-if="published" class="card p-6 sm:p-8">
                <div class="grid gap-5 md:grid-cols-2"><div class="md:col-span-2"><p class="text-sm t-muted">Deskripsi</p><p class="mt-2 whitespace-pre-line t-ink">{{ published.description || 'Tidak ada deskripsi.' }}</p></div><div><p class="text-sm t-muted">Kategori</p><p class="mt-1 font-medium t-ink">{{ published.category_label }}</p></div><div><p class="text-sm t-muted">Kesulitan</p><p class="mt-1 font-medium t-ink">{{ published.difficulty }}</p></div><div><p class="text-sm t-muted">Poin</p><p class="mt-1 text-right font-medium tabular-nums t-ink">{{ published.points }}</p></div><div><p class="text-sm t-muted">Verifier</p><p class="mt-1 font-medium t-ink">{{ published.requires_rekey ? 'Perlu re-key' : 'HMAC canonical' }}</p></div></div>
                <div class="mt-8 border-t b-line pt-6"><h2 class="font-display text-xl t-ink">Hints terbit</h2><p v-if="!published.hints.length" class="mt-3 text-sm t-muted">Versi ini tidak memiliki hint.</p><ol v-else class="mt-4 space-y-4"><li v-for="hint in published.hints" :key="hint.id" class="rounded-2xl border b-line p-5"><div class="flex items-center justify-between gap-3"><h3 class="font-semibold t-ink">{{ hint.position }}. {{ hint.title || 'Tanpa judul' }}</h3><span class="text-xs t-muted">{{ hint.unlock_after_incorrect_attempts }} attempt salah</span></div><div class="safe-rich-content mt-3 text-sm t-ink" v-html="hint.body_html" /></li></ol></div>
                <div class="mt-8 border-t b-line pt-6"><h2 class="font-display text-xl t-ink">Post-Solve Review</h2><p v-if="!published.review" class="mt-3 text-sm t-muted">Review tidak tersedia untuk versi historis ini.</p><div v-else class="mt-4 grid gap-5 lg:grid-cols-2"><article v-for="item in [{ label: 'Solution Explanation', value: published.review.solution_explanation_html }, { label: 'Security Concept', value: published.review.security_concept_html }, { label: 'Common Mistakes', value: published.review.common_mistakes_html }, { label: 'Remediation', value: published.review.remediation_html }]" :key="item.label" class="rounded-2xl border b-line p-5"><h3 class="font-semibold t-ink">{{ item.label }}</h3><div v-if="item.value" class="safe-rich-content mt-3 text-sm t-ink" v-html="item.value" /><p v-else class="mt-3 text-sm t-muted">Tidak dikonfigurasi.</p></article></div></div>
                <div class="mt-7 flex flex-col gap-3 border-t b-line pt-5 sm:flex-row sm:justify-between"><BaseButton variant="secondary" @click="confirmArchive = true">Arsipkan challenge</BaseButton><BaseButton :loading="creatingDraft" :disabled="creatingDraft" @click="createDraft">{{ creatingDraft ? 'Membuat Draft…' : 'Buat Draft baru' }}</BaseButton></div>
            </section>
        </main>

        <ConfirmationDialog :show="confirmPublish" title="Terbitkan versi ini?" :description="published ? 'Versi ini akan dibekukan dan menggantikan versi terbit saat ini. Versi sebelumnya akan dipensiunkan.' : 'Versi ini akan dibekukan dan tersedia untuk learner. Perubahan berikutnya harus dibuat sebagai Draft baru.'" confirm-label="Terbitkan versi" processing-label="Menerbitkan…" :processing="form.processing" @cancel="confirmPublish = false" @confirm="publish" />
        <ConfirmationDialog :show="confirmArchive" title="Arsipkan challenge?" description="Challenge akan dihapus dari penemuan learner dan tidak menerima submission baru. Hasil, attempt, dan riwayat versi tetap tersimpan." confirm-label="Arsipkan challenge" processing-label="Mengarsipkan…" :processing="form.processing" destructive @cancel="confirmArchive = false" @confirm="archive" />
    </AppLayout>
</template>

<style scoped>
.authoring-hero,.hint-card{box-shadow:0 1px 2px color-mix(in srgb,var(--brand) 8%,transparent)}
.authoring-eyebrow{color:var(--brand-contrast);font-size:.75rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase}
.back-link{display:inline-flex;align-items:center;gap:.375rem;border-radius:.75rem;color:var(--secondary-text);font-size:.875rem;font-weight:600;transition:color 150ms ease,background-color 150ms ease,transform 150ms ease}.back-link:hover{color:var(--brand-contrast)}.back-link:active{transform:translateY(1px)}
.section-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem}.field-label{display:block;color:var(--ink);font-size:.875rem;font-weight:600}.field-help{margin-top:.375rem;color:var(--secondary-text);font-size:.75rem}.field-error{margin-top:.375rem;color:var(--danger);font-size:.875rem}
.input:hover:not(:disabled),.input:active:not(:disabled){border-color:var(--brand)}.input:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.icon-action{display:inline-flex;min-height:44px;align-items:center;justify-content:center;gap:.35rem;border:1px solid var(--line);border-radius:.75rem;padding:.5rem .75rem;background:var(--surface);color:var(--ink);font-size:.75rem;font-weight:600;transition:background-color 150ms ease,color 150ms ease,transform 150ms ease}.icon-action:hover:not(:disabled){background:var(--nav-hover-bg);color:var(--nav-hover-text)}.icon-action:focus-visible{outline:2px solid var(--brand);outline-offset:2px}.icon-action:active:not(:disabled){transform:translateY(1px)}.icon-action:disabled{cursor:not-allowed;opacity:.45}.icon-action--danger:hover:not(:disabled){background:var(--danger-bg);color:var(--danger)}
.empty-panel{display:flex;align-items:center;gap:1rem;border:1px dashed var(--line);border-radius:1rem;padding:1.25rem;color:var(--secondary-text);background:var(--surface-2)}
.safe-rich-content :deep(a){color:var(--brand-contrast);text-decoration:underline}.safe-rich-content :deep(ul),.safe-rich-content :deep(ol){padding-left:1.25rem}.safe-rich-content :deep(ul){list-style:disc}.safe-rich-content :deep(ol){list-style:decimal}.safe-rich-content :deep(blockquote){border-left:3px solid var(--brand);padding-left:1rem;color:var(--secondary-text)}
@media(max-width:639px){.section-heading{flex-direction:column}.ctf-authoring :deep(.ql-toolbar){display:flex;flex-wrap:wrap}.ctf-authoring :deep(.ql-formats){margin-right:.25rem}}
@media(prefers-reduced-motion:reduce){*{transition-duration:.01ms!important}}
</style>
