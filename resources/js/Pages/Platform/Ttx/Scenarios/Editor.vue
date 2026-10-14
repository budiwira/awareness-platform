<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ scenario: { type: Object, default: null }, capabilities: { type: Array, default: () => [] } });
const page = usePage();
const saved = computed(() => !!props.scenario);
const draft = computed(() => props.scenario?.draft_revision ?? null);
const published = computed(() => props.scenario?.published_revision ?? null);
const currentRevision = computed(() => props.scenario?.current_revision ?? null);
const archived = computed(() => props.scenario?.status === 'archived');
const editable = computed(() => !saved.value || (!!draft.value && !archived.value));
const activeInjects = computed(() => (currentRevision.value?.injects ?? []).filter((inject) => inject.status === 'active'));
const archivedInjects = computed(() => (currentRevision.value?.injects ?? []).filter((inject) => inject.status === 'archived'));
const readinessIssues = computed(() => props.scenario?.readiness_issues ?? []);
const serverErrors = computed(() => page.props.errors ?? {});
const revisionLabel = computed(() => draft.value ? `Draft Revision ${draft.value.revision_number}` : published.value ? `Published Revision ${published.value.revision_number}` : 'Belum ada revision');
const activeSection = ref('overview');
const form = useForm({
    title: currentRevision.value?.title ?? '', scenario: currentRevision.value?.scenario ?? '',
    objectives: currentRevision.value?.objectives ?? '', scope: currentRevision.value?.scope ?? '',
    capability_codes: currentRevision.value?.capability_codes ?? [],
});
const injectForm = useForm({ title: '', description: '', capability_codes: [] });
const editingInjectId = ref(null);
const statusBusy = ref(false);
const movingId = ref(null);
const confirmDiscard = ref(false);

watch(currentRevision, (revision) => {
    form.defaults({
        title: revision?.title ?? '', scenario: revision?.scenario ?? '', objectives: revision?.objectives ?? '',
        scope: revision?.scope ?? '', capability_codes: revision?.capability_codes ?? [],
    });
    form.reset();
}, { deep: false });

const formatDate = (value) => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value))
    : 'Belum diterbitkan';

function toggleCode(target, code) {
    target.capability_codes = target.capability_codes.includes(code)
        ? target.capability_codes.filter((value) => value !== code)
        : [...target.capability_codes, code];
}

function saveScenario() {
    if (saved.value) form.put(route('platform.ttx.scenarios.update', props.scenario.id), { preserveScroll: true });
    else form.post(route('platform.ttx.scenarios.store'));
}

function editInject(inject) {
    editingInjectId.value = inject.id;
    injectForm.title = inject.title;
    injectForm.description = inject.description ?? '';
    injectForm.capability_codes = [...(inject.capability_codes ?? [])];
    injectForm.clearErrors();
}

function resetInject() {
    editingInjectId.value = null;
    injectForm.reset();
    injectForm.clearErrors();
}

function saveInject() {
    const options = { preserveScroll: true, onSuccess: resetInject };
    if (editingInjectId.value) injectForm.put(route('platform.ttx.scenarios.injects.update', [props.scenario.id, editingInjectId.value]), options);
    else injectForm.post(route('platform.ttx.scenarios.injects.store', props.scenario.id), options);
}

function archiveInject(inject) {
    statusBusy.value = true;
    router.delete(route('platform.ttx.scenarios.injects.archive', [props.scenario.id, inject.id]), {
        preserveScroll: true, onFinish: () => { statusBusy.value = false; },
    });
}

function moveInject(index, direction) {
    const ids = activeInjects.value.map((inject) => inject.id);
    const next = index + direction;
    if (next < 0 || next >= ids.length) return;
    [ids[index], ids[next]] = [ids[next], ids[index]];
    movingId.value = ids[next];
    router.post(route('platform.ttx.scenarios.injects.reorder', props.scenario.id), { inject_ids: ids }, {
        preserveScroll: true, onFinish: () => { movingId.value = null; },
    });
}

function createDraft() {
    statusBusy.value = true;
    router.post(route('platform.ttx.scenarios.draft.create', props.scenario.id), {}, {
        preserveScroll: true, onFinish: () => { statusBusy.value = false; },
    });
}

function publishDraft() {
    statusBusy.value = true;
    router.post(route('platform.ttx.scenarios.publish', props.scenario.id), { revision_id: draft.value.id }, {
        preserveScroll: true, onFinish: () => { statusBusy.value = false; },
    });
}

function discardDraft() {
    statusBusy.value = true;
    router.delete(route('platform.ttx.scenarios.draft.discard', props.scenario.id), {
        data: { revision_id: draft.value.id }, preserveScroll: true,
        onSuccess: () => { confirmDiscard.value = false; },
        onFinish: () => { statusBusy.value = false; },
    });
}

function archiveScenario() {
    statusBusy.value = true;
    router.post(route('platform.ttx.scenarios.archive', props.scenario.id), {}, { onFinish: () => { statusBusy.value = false; } });
}
</script>

<template>
    <Head :title="saved ? 'Kelola Skenario Tabletop' : 'Buat Skenario Tabletop'" />
    <AppLayout title="Katalog Skenario Tabletop">
        <main class="scenario-authoring fade-in space-y-6">
            <header class="authoring-hero card p-6 sm:p-8">
                <Link :href="route('platform.ttx.scenarios.index')" class="back-link min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)] focus-visible:ring-offset-2">
                    <svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                    Kembali ke katalog
                </Link>
                <div class="mt-4 flex flex-col gap-6 xl:flex-row xl:items-start xl:justify-between">
                    <div class="min-w-0 max-w-3xl">
                        <p class="authoring-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">Authoring Platform</p>
                        <h1 class="font-display mt-2 break-words text-2xl leading-tight t-ink sm:text-[1.75rem]">{{ saved ? props.scenario.title : 'Buat skenario Tabletop' }}</h1>
                        <p class="authoring-secondary mt-2 text-sm leading-6">{{ saved ? 'Kelola identitas skenario dan revision tanpa mengubah riwayat yang sudah diterbitkan.' : 'Mulai identitas skenario dan Draft Revision 1 untuk katalog global Platform.' }}</p>
                        <div v-if="saved" class="mt-5 grid gap-3 sm:grid-cols-2">
                            <div class="status-context">
                                <span class="status-context__label">Status skenario</span>
                                <span class="badge" :class="archived ? 'status-archived' : 'scenario-active'">{{ archived ? 'Arsip' : 'Aktif' }}</span>
                                <span class="status-context__hint">Identitas katalog</span>
                            </div>
                            <div class="status-context">
                                <span class="status-context__label">Status revision</span>
                                <span class="badge" :class="draft ? 'status-draft' : 'status-published'">{{ revisionLabel }}</span>
                                <span class="status-context__hint">{{ draft ? 'Dapat diedit' : 'Tidak dapat diubah' }}</span>
                            </div>
                        </div>
                        <div v-if="saved" class="state-note mt-4" :class="archived ? 'state-note--archived' : draft ? 'state-note--draft' : 'state-note--published'">
                            <svg aria-hidden="true" class="mt-0.5 h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86l-7.82 13.5A2 2 0 004.2 20h15.6a2 2 0 001.73-3l-7.82-13.5a2 2 0 00-3.42 0z" /></svg>
                            <p v-if="archived">Skenario diarsipkan. Riwayat revision tetap dapat dibaca, tetapi skenario tidak dapat dimaterialisasi ke Exercise baru.</p>
                            <p v-else-if="draft">Draft Revision {{ draft.revision_number }} dapat diedit dan belum tersedia bagi tenant. Revision terbit {{ published?.revision_number ?? 'belum ada' }} tetap tidak berubah.</p>
                            <p v-else>Revision {{ published?.revision_number }} adalah revision terbit yang otoritatif dan tidak dapat diubah. Buat draft baru untuk melanjutkan authoring.</p>
                        </div>
                    </div>
                    <div v-if="saved" class="hero-actions flex shrink-0 flex-wrap gap-2">
                        <button v-if="published && !draft && !archived" type="button" class="btn action-primary min-h-[44px]" :disabled="statusBusy" @click="createDraft">{{ statusBusy ? 'Membuat draft...' : 'Buat Draft' }}</button>
                        <button v-if="draft" type="button" class="btn btn-secondary min-h-[44px]" :disabled="statusBusy" @click="confirmDiscard = true">Buang Draft</button>
                        <button v-if="!archived" type="button" class="btn btn-secondary min-h-[44px]" :disabled="statusBusy" @click="archiveScenario">{{ statusBusy ? 'Memproses...' : 'Arsipkan' }}</button>
                    </div>
                </div>
            </header>

            <nav v-if="saved" aria-label="Tahap authoring skenario" class="authoring-nav card grid grid-cols-1 gap-2 p-2 sm:grid-cols-3">
                <a v-for="step in [{ id: 'overview', number: 1, title: 'Overview', hint: 'Identitas & tujuan' }, { id: 'injects', number: 2, title: 'Injects', hint: 'Alur kejadian' }, { id: 'review', number: 3, title: 'Review & Publish', hint: 'Validasi final' }]" :key="step.id" :href="`#${step.id}`" class="authoring-step" :class="{ 'is-active': activeSection === step.id }" :aria-current="activeSection === step.id ? 'step' : undefined" @click="activeSection = step.id">
                    <span class="authoring-step__number">{{ step.number }}</span><span><strong>{{ step.title }}</strong><small>{{ step.hint }}</small></span>
                </a>
            </nav>

            <div v-if="Object.keys(serverErrors).length" role="alert" class="authoring-alert authoring-alert--error">
                <svg aria-hidden="true" class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                <span>{{ Object.values(serverErrors)[0] }}</span>
            </div>

            <section v-if="confirmDiscard" role="alertdialog" aria-labelledby="discard-title" aria-describedby="discard-description" class="authoring-alert authoring-alert--error">
                <svg aria-hidden="true" class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86l-7.82 13.5A2 2 0 004.2 20h15.6a2 2 0 001.73-3l-7.82-13.5a2 2 0 00-3.42 0z" /></svg>
                <div class="min-w-0 flex-1"><h2 id="discard-title" class="font-display text-lg t-ink">Buang Draft Revision {{ draft?.revision_number }}?</h2><p id="discard-description" class="mt-1 text-sm t-muted">Konten draft akan dihapus dan nomor revision ini tidak akan digunakan kembali. Revision yang sudah terbit tetap aman.</p><div class="mt-4 flex flex-wrap gap-2"><button type="button" class="btn btn-danger min-h-[44px]" :disabled="statusBusy" @click="discardDraft">{{ statusBusy ? 'Membuang...' : 'Ya, buang draft' }}</button><button type="button" class="btn btn-secondary min-h-[44px]" :disabled="statusBusy" @click="confirmDiscard = false">Batal</button></div></div>
            </section>

            <form id="overview" class="authoring-section card scroll-mt-6 p-6 sm:p-8" @submit.prevent="saveScenario">
                <div class="section-heading">
                    <div><p class="authoring-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">Overview</p><h2 class="font-display mt-1 text-xl t-ink">Identitas dan konteks skenario</h2><p class="authoring-secondary mt-2 text-sm">Informasi dasar yang membantu tenant memahami tujuan latihan sebelum memilih skenario.</p></div>
                    <span v-if="saved" class="badge" :class="draft ? 'status-draft' : 'status-published'">{{ draft ? 'Dapat diedit' : 'Read-only' }}</span>
                </div>
                <div class="mt-6 grid gap-5 sm:grid-cols-2">
                    <div class="sm:col-span-2"><label for="scenario-title" class="field-label">Judul skenario</label><input id="scenario-title" v-model="form.title" class="input mt-2 min-h-[44px]" maxlength="255" required :disabled="!editable" aria-describedby="scenario-title-help" /><p id="scenario-title-help" class="field-help">Gunakan judul singkat yang mudah dikenali di katalog.</p><p v-if="form.errors.title" role="alert" class="field-error">{{ form.errors.title }}</p></div>
                    <div class="sm:col-span-2"><label for="scenario-body" class="field-label">Narasi skenario</label><textarea id="scenario-body" v-model="form.scenario" class="input mt-2" rows="5" maxlength="10000" :disabled="!editable" aria-describedby="scenario-body-help" /><p id="scenario-body-help" class="field-help">Jelaskan situasi awal tanpa membocorkan langkah fasilitasi internal.</p><p v-if="form.errors.scenario" role="alert" class="field-error">{{ form.errors.scenario }}</p></div>
                    <div><label for="scenario-objectives" class="field-label">Tujuan latihan</label><textarea id="scenario-objectives" v-model="form.objectives" class="input mt-2" rows="4" maxlength="5000" :disabled="!editable" /></div>
                    <div><label for="scenario-scope" class="field-label">Ruang lingkup</label><input id="scenario-scope" v-model="form.scope" class="input mt-2 min-h-[44px]" maxlength="100" :disabled="!editable" /></div>
                    <fieldset class="sm:col-span-2">
                        <legend class="field-label">Capability skenario</legend><p class="field-help mt-1">Pilih capability yang paling relevan untuk hasil latihan.</p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><label v-for="capability in props.capabilities" :key="capability.code" class="capability-option" :class="{ 'is-disabled': !editable }"><input type="checkbox" :checked="form.capability_codes.includes(capability.code)" :disabled="!editable" @change="toggleCode(form, capability.code)" /><span><strong class="block t-ink">{{ capability.code }}</strong><span class="text-sm t-muted">{{ capability.label }}</span></span></label></div>
                    </fieldset>
                </div>
                <div v-if="editable" class="section-actions mt-6"><p class="text-sm t-muted">{{ saved ? 'Simpan perubahan sebelum meninjau kesiapan publish.' : 'Skenario baru akan dibuat sebagai draft dan belum terlihat oleh tenant.' }}</p><button type="submit" class="btn action-primary min-h-[44px] min-w-40" :disabled="form.processing">{{ form.processing ? 'Menyimpan...' : saved ? 'Simpan draft' : 'Buat Draft Revision 1' }}</button></div>
            </form>

            <section v-if="saved" id="injects" class="scroll-mt-6 space-y-4" aria-labelledby="inject-heading">
                <div class="section-heading px-1"><div><p class="authoring-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">Injects</p><h2 id="inject-heading" class="font-display mt-1 text-xl t-ink">Alur kejadian</h2><p class="authoring-secondary mt-2 text-sm">Urutan informasi yang disampaikan selama latihan.</p></div><span class="inject-count"><strong>{{ activeInjects.length }}</strong><span>inject aktif</span></span></div>
                <div v-if="!activeInjects.length" class="authoring-empty card"><EmptyState title="Belum ada inject aktif" :message="editable ? 'Tambahkan inject pertama agar draft dapat melewati validasi kesiapan.' : 'Revision ini tidak memiliki inject aktif.'" /></div>
                <article v-for="(inject, index) in activeInjects" :key="inject.id" class="inject-card card p-5 sm:p-6">
                    <div class="inject-order" aria-hidden="true">{{ index + 1 }}</div>
                    <div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-2"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Inject {{ index + 1 }}</p><span class="badge status-active">Aktif</span></div><h3 class="font-display mt-2 break-words text-lg t-ink">{{ inject.title }}</h3><div class="authoring-secondary mt-2 break-words text-sm leading-6" v-html="inject.description" /><div class="mt-4 flex flex-wrap gap-2"><span v-for="code in inject.capability_codes ?? []" :key="code" class="chip cursor-default">{{ code }}</span><span v-if="!(inject.capability_codes ?? []).length" class="text-xs t-muted">Belum ada capability</span></div></div>
                    <div v-if="editable" class="inject-actions flex shrink-0 flex-wrap gap-2"><button type="button" class="icon-action" :disabled="index === 0 || movingId !== null" :aria-label="`Naikkan ${inject.title}`" @click="moveInject(index, -1)"><svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" /></svg><span class="sm:sr-only">Naik</span></button><button type="button" class="icon-action" :disabled="index === activeInjects.length - 1 || movingId !== null" :aria-label="`Turunkan ${inject.title}`" @click="moveInject(index, 1)"><svg aria-hidden="true" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" /></svg><span class="sm:sr-only">Turun</span></button><button type="button" class="btn btn-secondary min-h-[44px]" @click="editInject(inject)">Edit</button><button type="button" class="btn btn-ghost min-h-[44px]" :disabled="statusBusy" @click="archiveInject(inject)">Arsipkan</button></div>
                </article>
                <form v-if="editable" class="inject-form card p-6 sm:p-8" @submit.prevent="saveInject">
                    <div class="section-heading"><div><p class="authoring-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">{{ editingInjectId ? 'Perbarui inject' : 'Inject berikutnya' }}</p><h3 class="font-display mt-1 text-lg t-ink">{{ editingInjectId ? 'Edit inject' : 'Tambah inject' }}</h3></div><button v-if="editingInjectId" type="button" class="btn btn-ghost min-h-[44px]" @click="resetInject">Batal edit</button></div>
                    <div class="mt-5 grid gap-5"><div><label for="inject-title" class="field-label">Judul inject</label><input id="inject-title" v-model="injectForm.title" class="input mt-2 min-h-[44px]" maxlength="255" required /></div><div><label for="inject-description" class="field-label">Isi inject</label><textarea id="inject-description" v-model="injectForm.description" class="input mt-2" rows="4" maxlength="10000" /></div><fieldset><legend class="field-label">Capability inject</legend><div class="mt-3 flex flex-wrap gap-2"><label v-for="capability in props.capabilities" :key="capability.code" class="chip min-h-[44px] cursor-pointer focus-within:ring-2 focus-within:ring-[var(--nav-active-bg)]"><input type="checkbox" :checked="injectForm.capability_codes.includes(capability.code)" @change="toggleCode(injectForm, capability.code)" /> {{ capability.code }}</label></div></fieldset><p v-if="Object.keys(injectForm.errors).length" role="alert" class="field-error">{{ Object.values(injectForm.errors)[0] }}</p><div class="flex flex-wrap gap-2"><button type="submit" class="btn action-primary min-h-[44px] min-w-36" :disabled="injectForm.processing">{{ injectForm.processing ? 'Menyimpan...' : editingInjectId ? 'Simpan inject' : 'Tambah inject' }}</button><button v-if="editingInjectId" type="button" class="btn btn-secondary min-h-[44px]" @click="resetInject">Batal</button></div></div>
                </form>
                <details v-if="archivedInjects.length" class="archived-injects card p-5 text-sm t-muted"><summary class="min-h-[44px] cursor-pointer rounded-lg py-3 font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)]">{{ archivedInjects.length }} inject diarsipkan</summary><ul class="mt-2 space-y-2 border-t b-line pt-4"><li v-for="inject in archivedInjects" :key="inject.id" class="flex items-center gap-2"><span class="h-2 w-2 rounded-full status-archived" aria-hidden="true" />{{ inject.title }}</li></ul></details>
            </section>

            <section v-if="saved" id="review" class="review-panel card scroll-mt-6 overflow-hidden" aria-labelledby="review-heading">
                <div class="review-heading p-6 sm:p-8"><p class="authoring-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">Review &amp; Publish</p><h2 id="review-heading" class="font-display mt-1 text-xl t-ink">Pemeriksaan final revision</h2><p class="authoring-secondary mt-2 max-w-2xl text-sm leading-6">Pastikan metadata dan alur inject sudah final. Revision yang diterbitkan menjadi otoritatif dan tidak dapat diedit.</p></div>
                <div class="grid gap-5 border-t b-line p-6 sm:grid-cols-3 sm:p-8"><div class="review-metric"><span>Revision ditinjau</span><strong>{{ currentRevision?.revision_number ?? '—' }}</strong></div><div class="review-metric"><span>Inject aktif</span><strong>{{ activeInjects.length }}</strong></div><div class="review-metric"><span>Capability</span><strong>{{ currentRevision?.capability_codes?.length ?? 0 }}</strong></div></div>
                <div v-if="draft" class="border-t b-line p-6 sm:p-8">
                    <div v-if="readinessIssues.length" role="alert" class="readiness-card readiness-card--blocked"><svg aria-hidden="true" class="h-6 w-6 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86l-7.82 13.5A2 2 0 004.2 20h15.6a2 2 0 001.73-3l-7.82-13.5a2 2 0 00-3.42 0z" /></svg><div><p class="font-semibold">Belum siap diterbitkan</p><ul class="mt-2 list-inside list-disc text-sm"><li v-for="issue in readinessIssues" :key="issue">{{ issue }}</li></ul></div></div>
                    <div v-else class="readiness-card readiness-card--ready"><svg aria-hidden="true" class="h-6 w-6 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg><div><p class="font-semibold">Draft Revision {{ draft.revision_number }} siap diterbitkan.</p><p class="mt-1 text-sm">Seluruh pemeriksaan kesiapan terpenuhi.</p></div></div>
                    <div class="publish-callout mt-5"><div><h3 class="font-display text-lg t-ink">Terbitkan revision final</h3><p class="mt-1 max-w-2xl text-sm t-muted">Setelah diterbitkan, konten revision ini tidak dapat diubah. Perubahan berikutnya harus dibuat melalui Draft Revision baru.</p></div><button type="button" class="btn action-primary min-h-[48px] min-w-52" :disabled="statusBusy || readinessIssues.length" @click="publishDraft">{{ statusBusy ? 'Menerbitkan...' : `Terbitkan Revision ${draft.revision_number}` }}</button></div>
                </div>
                <div v-else class="border-t b-line p-6 sm:p-8"><div class="readiness-card" :class="archived ? 'readiness-card--archived' : 'readiness-card--published'"><svg aria-hidden="true" class="h-6 w-6 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.6-4.4A9 9 0 1112 3v9z" /></svg><div><p class="font-semibold">{{ archived ? 'Riwayat skenario tersimpan' : `Revision ${published?.revision_number} telah diterbitkan` }}</p><p class="mt-1 text-sm">{{ archived ? 'Skenario ini hanya tersedia untuk pembacaan riwayat.' : 'Skenario terbit tersedia di Katalog Skenario Tenant Admin dan dapat digunakan untuk membuat Exercise organisasi.' }}</p></div></div></div>
                <div v-if="props.scenario.revisions?.length" class="border-t b-line p-6 sm:p-8"><h3 class="font-display text-lg t-ink">Riwayat revision</h3><ul class="mt-4 divide-y b-line"><li v-for="revision in props.scenario.revisions" :key="revision.id" class="revision-row"><div><span class="font-semibold t-ink">Revision {{ revision.revision_number }}</span><time class="mt-1 block text-xs t-muted" :datetime="revision.published_at ?? revision.created_at">{{ formatDate(revision.published_at ?? revision.created_at) }}</time></div><span class="badge" :class="revision.status === 'published' ? 'status-published' : 'status-draft'">{{ revision.status === 'published' ? 'Terbit' : 'Draft' }}</span></li></ul></div>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.authoring-hero,.authoring-section,.inject-card,.inject-form,.review-panel,.authoring-empty{box-shadow:0 1px 2px color-mix(in srgb,var(--nav-active-bg) 8%,transparent)}
.authoring-eyebrow{color:var(--nav-hover-text)}.authoring-secondary{color:var(--secondary-text)}
.back-link{display:inline-flex;align-items:center;gap:.375rem;border-radius:.75rem;color:var(--secondary-text);font-size:.875rem;font-weight:600;transition:color 150ms ease,background-color 150ms ease}.back-link:hover{color:var(--nav-hover-text)}.back-link:active{transform:translateY(1px)}
.status-context{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:.25rem .75rem;border:1px solid var(--line);border-radius:1rem;padding:.75rem 1rem;background:var(--surface)}.status-context__label{color:var(--secondary-text);font-size:.75rem;font-weight:600;text-transform:uppercase;letter-spacing:.06em}.status-context__hint{color:var(--secondary-text);font-size:.75rem}.scenario-active{background:var(--nav-hover-bg);color:var(--nav-hover-text)}
.state-note{display:flex;gap:.75rem;border-radius:1rem;padding:.875rem 1rem;font-size:.875rem;line-height:1.5}.state-note--draft{background:var(--status-draft-bg);color:var(--status-draft-fg)}.state-note--published{background:var(--status-published-bg);color:var(--status-published-fg)}.state-note--archived{background:var(--status-archived-bg);color:var(--status-archived-fg)}
.authoring-nav{box-shadow:0 1px 2px color-mix(in srgb,var(--nav-active-bg) 8%,transparent)}.authoring-step{display:flex;min-height:58px;align-items:center;gap:.75rem;border-radius:1rem;padding:.625rem .875rem;color:var(--secondary-text);transition:background-color 150ms ease,color 150ms ease,transform 150ms ease}.authoring-step:hover{background:var(--nav-hover-bg);color:var(--nav-hover-text)}.authoring-step:focus-visible{outline:2px solid var(--nav-active-bg);outline-offset:2px}.authoring-step:active{transform:translateY(1px)}.authoring-step.is-active{background:var(--nav-active-bg);color:var(--nav-active-text)}.authoring-step span:last-child{min-width:0}.authoring-step strong,.authoring-step small{display:block}.authoring-step small{margin-top:.125rem;font-size:.7rem}.authoring-step__number{display:grid;width:2rem;height:2rem;flex:0 0 auto;place-items:center;border:1px solid currentColor;border-radius:999px;font-size:.75rem;font-weight:700}
.authoring-alert{display:flex;gap:.75rem;border:1px solid var(--line);border-radius:var(--r-card);padding:1.25rem;background:var(--surface)}.authoring-alert--error{border-color:var(--danger);color:var(--danger)}.section-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem}
.field-label{display:block;color:var(--ink);font-size:.875rem;font-weight:600}.field-help{margin-top:.375rem;color:var(--secondary-text);font-size:.75rem}.field-error{margin-top:.375rem;color:var(--danger);font-size:.875rem}.input:disabled{cursor:not-allowed;opacity:.72;background:var(--surface-2)}.input:hover:not(:disabled),.input:active:not(:disabled){border-color:var(--nav-active-bg)}.input:focus-visible,input[type='checkbox']:focus-visible{outline:2px solid var(--nav-active-bg);outline-offset:2px}input[type='checkbox']{accent-color:var(--action-primary);transition:outline-color 150ms ease}input[type='checkbox']:hover:not(:disabled),input[type='checkbox']:active:not(:disabled){outline:1px solid var(--nav-active-bg)}
.capability-option{display:flex;min-height:66px;cursor:pointer;gap:.75rem;border:1px solid var(--line);border-radius:1rem;padding:.875rem;background:var(--surface);transition:border-color 150ms ease,background-color 150ms ease,transform 150ms ease}.capability-option:hover:not(.is-disabled){border-color:var(--nav-active-bg);background:var(--nav-hover-bg)}.capability-option:focus-within{outline:2px solid var(--nav-active-bg);outline-offset:2px}.capability-option:active:not(.is-disabled){transform:translateY(1px)}.capability-option.is-disabled{cursor:not-allowed;opacity:.76}.section-actions{display:flex;align-items:center;justify-content:space-between;gap:1rem;border-top:1px solid var(--line);padding-top:1.5rem}
.inject-count{display:flex;min-width:5.5rem;flex-direction:column;align-items:flex-end;color:var(--secondary-text);font-size:.75rem}.inject-count strong{color:var(--ink);font-size:1.5rem;line-height:1}.inject-card{display:flex;align-items:flex-start;gap:1rem}.inject-order{display:grid;width:2.5rem;height:2.5rem;flex:0 0 auto;place-items:center;border-radius:.875rem;background:var(--nav-hover-bg);color:var(--nav-hover-text);font-weight:700}.icon-action{display:inline-flex;min-width:44px;min-height:44px;align-items:center;justify-content:center;gap:.375rem;border:1px solid var(--line);border-radius:999px;background:var(--surface);color:var(--ink);font-size:.75rem;transition:background-color 150ms ease,color 150ms ease,transform 150ms ease}.icon-action:hover:not(:disabled){background:var(--nav-hover-bg);color:var(--nav-hover-text)}.icon-action:focus-visible{outline:2px solid var(--nav-active-bg);outline-offset:2px}.icon-action:active:not(:disabled){transform:translateY(1px)}.icon-action:disabled{cursor:not-allowed;opacity:.45}.archived-injects summary:hover{color:var(--ink)}
.review-heading{background:var(--surface)}.review-metric{border-left:3px solid var(--nav-active-bg);padding-left:1rem}.review-metric span{display:block;color:var(--secondary-text);font-size:.75rem}.review-metric strong{display:block;margin-top:.25rem;color:var(--ink);font-size:1.5rem}.readiness-card{display:flex;gap:.75rem;border-radius:1rem;padding:1rem}.readiness-card--blocked{background:var(--danger-bg);color:var(--danger)}.readiness-card--ready,.readiness-card--published{background:var(--status-published-bg);color:var(--status-published-fg)}.readiness-card--archived{background:var(--status-archived-bg);color:var(--status-archived-fg)}.publish-callout{display:flex;align-items:center;justify-content:space-between;gap:1.5rem;border:1px solid var(--line);border-radius:1rem;padding:1.25rem;background:var(--surface-2)}.revision-row{display:flex;min-height:64px;align-items:center;justify-content:space-between;gap:1rem;padding:.75rem 0}.hero-actions .btn:disabled,.publish-callout .btn:disabled{cursor:not-allowed;opacity:.6}.btn:focus-visible{outline:2px solid var(--nav-active-bg);outline-offset:2px}
@media(max-width:639px){.hero-actions,.hero-actions .btn,.section-actions,.section-actions .btn,.publish-callout,.publish-callout .btn{width:100%}.section-actions,.publish-callout{align-items:stretch;flex-direction:column}.inject-card{flex-wrap:wrap}.inject-actions{width:100%;padding-left:3.5rem}.inject-actions .btn{flex:1 1 auto}}
@media(prefers-reduced-motion:reduce){*{scroll-behavior:auto!important;transition-duration:.01ms!important}}
</style>
