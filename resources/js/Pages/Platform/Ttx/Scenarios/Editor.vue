<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({
    scenario: { type: Object, default: null },
    capabilities: { type: Array, default: () => [] },
});
const page = usePage();
const saved = computed(() => !!props.scenario);
const draft = computed(() => props.scenario?.draft_revision ?? null);
const published = computed(() => props.scenario?.published_revision ?? null);
const currentRevision = computed(() => props.scenario?.current_revision ?? null);
const editable = computed(() => !saved.value || (!!draft.value && props.scenario.status !== 'archived'));
const activeInjects = computed(() => (currentRevision.value?.injects ?? []).filter((inject) => inject.status === 'active'));
const archivedInjects = computed(() => (currentRevision.value?.injects ?? []).filter((inject) => inject.status === 'archived'));
const serverErrors = computed(() => page.props.errors ?? {});
const form = useForm({
    title: currentRevision.value?.title ?? '',
    scenario: currentRevision.value?.scenario ?? '',
    objectives: currentRevision.value?.objectives ?? '',
    scope: currentRevision.value?.scope ?? '',
    capability_codes: currentRevision.value?.capability_codes ?? [],
});
const injectForm = useForm({ title: '', description: '', capability_codes: [] });
const editingInjectId = ref(null);
const statusBusy = ref(false);
const movingId = ref(null);
const confirmDiscard = ref(false);

watch(currentRevision, (revision) => {
    form.defaults({
        title: revision?.title ?? '', scenario: revision?.scenario ?? '',
        objectives: revision?.objectives ?? '', scope: revision?.scope ?? '',
        capability_codes: revision?.capability_codes ?? [],
    });
    form.reset();
}, { deep: false });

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
    router.post(route('platform.ttx.scenarios.archive', props.scenario.id), {}, {
        onFinish: () => { statusBusy.value = false; },
    });
}
</script>

<template>
    <Head :title="saved ? 'Kelola Skenario Tabletop' : 'Buat Skenario Tabletop'" />
    <AppLayout title="Katalog Skenario Tabletop">
        <main class="fade-in space-y-6">
            <header class="card p-6 sm:p-8">
                <Link :href="route('platform.ttx.scenarios.index')" class="text-sm font-semibold t-muted transition duration-150 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:opacity-75">Kembali ke katalog</Link>
                <div class="mt-4 flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <p class="text-sm font-semibold uppercase tracking-wide" style="color: var(--brand-contrast)">Editor Platform</p>
                        <h1 class="font-display mt-2 text-2xl t-ink">{{ saved ? props.scenario.title : 'Skenario baru' }}</h1>
                        <div v-if="saved" class="mt-3 flex flex-wrap gap-2 text-xs">
                            <span v-if="published" class="badge badge-ok">Published Revision {{ published.revision_number }}</span>
                            <span v-if="draft" class="badge badge-warn">Draft Revision {{ draft.revision_number }}</span>
                            <span v-if="props.scenario.status === 'archived'" class="badge badge-danger">Arsip</span>
                        </div>
                        <p v-if="saved && published && !draft && props.scenario.status !== 'archived'" class="mt-3 max-w-2xl text-sm t-muted">Revision terbit bersifat read-only. Buat draft untuk mengubah konten tanpa memengaruhi Exercise yang sudah dibuat.</p>
                        <p v-else-if="draft" class="mt-3 max-w-2xl text-sm t-muted">Anda sedang mengedit Draft Revision {{ draft.revision_number }}. Published Revision {{ published?.revision_number ?? 'belum ada' }} tetap tidak berubah.</p>
                    </div>
                    <div v-if="saved" class="flex flex-wrap gap-2">
                        <button v-if="published && !draft && props.scenario.status !== 'archived'" type="button" class="btn btn-primary focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :disabled="statusBusy" @click="createDraft">{{ statusBusy ? 'Membuat draft...' : 'Buat Draft' }}</button>
                        <button v-if="draft" type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :disabled="statusBusy" @click="confirmDiscard = true">Buang Draft</button>
                        <button v-if="props.scenario.status !== 'archived'" type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :disabled="statusBusy" @click="archiveScenario">{{ statusBusy ? 'Memproses...' : 'Arsipkan' }}</button>
                    </div>
                </div>
            </header>

            <nav v-if="saved" aria-label="Bagian editor" class="card flex flex-wrap gap-2 p-3">
                <a href="#overview" class="btn btn-ghost focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Overview</a>
                <a href="#injects" class="btn btn-ghost focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Injects</a>
                <a href="#review" class="btn btn-ghost focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Review &amp; Publish</a>
            </nav>

            <p v-if="Object.keys(serverErrors).length" role="alert" class="card badge-danger p-4 text-sm">{{ Object.values(serverErrors)[0] }}</p>
            <section v-if="confirmDiscard" role="alertdialog" aria-labelledby="discard-title" aria-describedby="discard-description" class="card border p-5" style="border-color: var(--danger)">
                <h2 id="discard-title" class="font-display text-lg t-ink">Buang Draft Revision {{ draft?.revision_number }}?</h2>
                <p id="discard-description" class="mt-2 text-sm t-muted">Konten draft akan dihapus dan nomor revision ini tidak akan digunakan kembali. Revision yang sudah terbit tetap aman.</p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="statusBusy" @click="discardDraft">{{ statusBusy ? 'Membuang...' : 'Ya, buang draft' }}</button>
                    <button type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="statusBusy" @click="confirmDiscard = false">Batal</button>
                </div>
            </section>

            <form id="overview" class="card grid scroll-mt-6 gap-5 p-6 sm:grid-cols-2" @submit.prevent="saveScenario">
                <div class="sm:col-span-2">
                    <p class="text-sm font-semibold uppercase tracking-wide t-muted">Overview</p>
                    <h2 class="font-display mt-1 text-xl t-ink">Isi skenario</h2>
                </div>
                <div class="sm:col-span-2">
                    <label for="scenario-title" class="text-sm font-semibold t-ink">Judul skenario</label>
                    <input id="scenario-title" v-model="form.title" class="input mt-2" maxlength="255" required :disabled="!editable" />
                    <p v-if="form.errors.title" role="alert" class="mt-1 text-sm badge-danger">{{ form.errors.title }}</p>
                </div>
                <div class="sm:col-span-2">
                    <label for="scenario-body" class="text-sm font-semibold t-ink">Narasi skenario</label>
                    <textarea id="scenario-body" v-model="form.scenario" class="input mt-2" rows="5" maxlength="10000" :disabled="!editable" />
                    <p v-if="form.errors.scenario" role="alert" class="mt-1 text-sm badge-danger">{{ form.errors.scenario }}</p>
                </div>
                <div>
                    <label for="scenario-objectives" class="text-sm font-semibold t-ink">Tujuan latihan</label>
                    <textarea id="scenario-objectives" v-model="form.objectives" class="input mt-2" rows="3" maxlength="5000" :disabled="!editable" />
                </div>
                <div>
                    <label for="scenario-scope" class="text-sm font-semibold t-ink">Ruang lingkup</label>
                    <input id="scenario-scope" v-model="form.scope" class="input mt-2" maxlength="100" :disabled="!editable" />
                </div>
                <fieldset class="sm:col-span-2">
                    <legend class="text-sm font-semibold t-ink">Capability skenario</legend>
                    <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        <label v-for="capability in props.capabilities" :key="capability.code" class="card flex cursor-pointer gap-3 p-3 text-sm t-ink transition duration-150 hover:shadow-md focus-within:ring-2 focus-within:ring-[var(--brand)] active:opacity-75">
                            <input type="checkbox" :checked="form.capability_codes.includes(capability.code)" :disabled="!editable" @change="toggleCode(form, capability.code)" />
                            <span><strong>{{ capability.code }}</strong> {{ capability.label }}</span>
                        </label>
                    </div>
                </fieldset>
                <div v-if="editable" class="sm:col-span-2 flex justify-end">
                    <button type="submit" class="btn btn-primary focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :disabled="form.processing">{{ form.processing ? 'Menyimpan...' : saved ? 'Simpan draft' : 'Buat Draft Revision 1' }}</button>
                </div>
            </form>

            <section v-if="saved" id="injects" class="scroll-mt-6 space-y-4" aria-labelledby="inject-heading">
                <div class="flex items-center justify-between gap-4">
                    <div><p class="text-sm font-semibold uppercase tracking-wide t-muted">Injects</p><h2 id="inject-heading" class="font-display mt-1 text-xl t-ink">Alur kejadian</h2></div>
                    <span class="badge badge-ok">{{ activeInjects.length }} aktif</span>
                </div>
                <div v-if="!activeInjects.length" class="card"><EmptyState title="Belum ada inject aktif" :message="editable ? 'Tambahkan inject agar draft siap diterbitkan.' : 'Revision ini tidak memiliki inject aktif.'" /></div>
                <article v-for="(inject, index) in activeInjects" :key="inject.id" class="card flex flex-col gap-3 p-5 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0"><p class="text-xs font-semibold t-muted">INJECT {{ index + 1 }}</p><h3 class="font-display mt-1 t-ink">{{ inject.title }}</h3><div class="mt-2 break-words text-sm t-muted" v-html="inject.description" /><p class="mt-2 text-xs t-muted">{{ (inject.capability_codes ?? []).join(', ') || 'Belum ada capability' }}</p></div>
                    <div v-if="editable" class="flex shrink-0 flex-wrap gap-2">
                        <button type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="index === 0 || movingId !== null" :aria-label="`Naikkan ${inject.title}`" @click="moveInject(index, -1)">Naik</button>
                        <button type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="index === activeInjects.length - 1 || movingId !== null" :aria-label="`Turunkan ${inject.title}`" @click="moveInject(index, 1)">Turun</button>
                        <button type="button" class="btn btn-secondary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" @click="editInject(inject)">Edit</button>
                        <button type="button" class="btn btn-ghost focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="statusBusy" @click="archiveInject(inject)">Arsipkan</button>
                    </div>
                </article>
                <form v-if="editable" class="card grid gap-4 p-6" @submit.prevent="saveInject">
                    <h3 class="font-display text-lg t-ink">{{ editingInjectId ? 'Edit inject' : 'Tambah inject' }}</h3>
                    <div><label for="inject-title" class="text-sm font-semibold t-ink">Judul inject</label><input id="inject-title" v-model="injectForm.title" class="input mt-2" maxlength="255" required /></div>
                    <div><label for="inject-description" class="text-sm font-semibold t-ink">Isi inject</label><textarea id="inject-description" v-model="injectForm.description" class="input mt-2" rows="4" maxlength="10000" /></div>
                    <fieldset><legend class="text-sm font-semibold t-ink">Capability inject</legend><div class="mt-2 flex flex-wrap gap-2"><label v-for="capability in props.capabilities" :key="capability.code" class="chip cursor-pointer focus-within:ring-2 focus-within:ring-[var(--brand)]"><input type="checkbox" :checked="injectForm.capability_codes.includes(capability.code)" @change="toggleCode(injectForm, capability.code)" /> {{ capability.code }}</label></div></fieldset>
                    <p v-if="Object.keys(injectForm.errors).length" role="alert" class="text-sm badge-danger">{{ Object.values(injectForm.errors)[0] }}</p>
                    <div class="flex gap-2"><button type="submit" class="btn btn-primary focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :disabled="injectForm.processing">{{ injectForm.processing ? 'Menyimpan...' : editingInjectId ? 'Simpan inject' : 'Tambah inject' }}</button><button v-if="editingInjectId" type="button" class="btn btn-secondary" @click="resetInject">Batal</button></div>
                </form>
                <details v-if="archivedInjects.length" class="card p-5 text-sm t-muted"><summary class="cursor-pointer focus-visible:ring-2 focus-visible:ring-[var(--brand)]">{{ archivedInjects.length }} inject diarsipkan</summary><ul class="mt-3 list-inside list-disc"><li v-for="inject in archivedInjects" :key="inject.id">{{ inject.title }}</li></ul></details>
            </section>

            <section v-if="saved" id="review" class="card scroll-mt-6 p-6" aria-labelledby="review-heading">
                <p class="text-sm font-semibold uppercase tracking-wide t-muted">Review &amp; Publish</p>
                <h2 id="review-heading" class="font-display mt-1 text-xl t-ink">Kesiapan revision</h2>
                <template v-if="draft">
                    <div v-if="props.scenario.readiness_issues?.length" role="alert" class="mt-4 rounded-xl p-4 badge-danger"><p class="font-semibold">Belum siap diterbitkan</p><ul class="mt-2 list-inside list-disc text-sm"><li v-for="issue in props.scenario.readiness_issues" :key="issue">{{ issue }}</li></ul></div>
                    <div v-else class="mt-4 rounded-xl p-4 badge-ok"><p class="font-semibold">Draft Revision {{ draft.revision_number }} siap diterbitkan.</p></div>
                    <button type="button" class="btn btn-primary mt-5 focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :disabled="statusBusy || props.scenario.readiness_issues?.length" @click="publishDraft">{{ statusBusy ? 'Menerbitkan...' : `Terbitkan Revision ${draft.revision_number}` }}</button>
                </template>
                <p v-else class="mt-3 text-sm t-muted">Tidak ada draft aktif. Revision terbit tidak dapat diubah.</p>
                <div v-if="props.scenario.revisions?.length" class="mt-6 border-t b-line pt-5"><h3 class="font-semibold t-ink">Riwayat revision</h3><ul class="mt-3 space-y-2 text-sm t-muted"><li v-for="revision in props.scenario.revisions" :key="revision.id" class="flex justify-between gap-4"><span>Revision {{ revision.revision_number }}</span><span>{{ revision.status === 'published' ? 'Published' : 'Draft' }}</span></li></ul></div>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.input:hover, .input:active { border-color: var(--brand); }
.input:focus-visible, input[type='checkbox']:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
input[type='checkbox'] { accent-color: var(--brand); transition: outline-color 150ms ease; }
input[type='checkbox']:hover, input[type='checkbox']:active { outline: 1px solid var(--brand); }
@media (prefers-reduced-motion: reduce) { * { scroll-behavior: auto !important; transition-duration: 0.01ms !important; } }
</style>
