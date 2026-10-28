<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({ topics: { type: Array, default: () => [] }, audiences: { type: Array, default: () => [] }, filters: Object });
const activeTab = ref('topics');
const search = ref(props.filters?.search ?? '');
const status = ref(props.filters?.status ?? '');
const loading = ref(false);
const loadError = ref('');
const modalOpen = ref(false);
const editing = ref(null);
const mutationKind = ref('topic');
const statusBusy = ref(null);
const form = useForm({ code: '', name: '', description: '' });
const rows = computed(() => activeTab.value === 'topics' ? props.topics : props.audiences);
const noun = computed(() => activeTab.value === 'topics' ? 'Awareness Topic' : 'Audience');

function visit() {
    router.get(route('platform.course-taxonomy.index'), { search: search.value || undefined, status: status.value || undefined }, {
        preserveState: true, replace: true,
        onStart: () => { loading.value = true; loadError.value = ''; },
        onError: () => { loadError.value = 'Course Taxonomy tidak dapat dimuat. Coba lagi.'; },
        onFinish: () => { loading.value = false; },
    });
}
function clearFilters() { search.value = ''; status.value = ''; visit(); }
function openCreate() { editing.value = null; mutationKind.value = activeTab.value === 'topics' ? 'topic' : 'audience'; form.reset(); form.clearErrors(); modalOpen.value = true; }
function openEdit(row) { editing.value = row; mutationKind.value = activeTab.value === 'topics' ? 'topic' : 'audience'; form.code = row.code; form.name = row.name; form.description = row.description ?? ''; form.clearErrors(); modalOpen.value = true; }
function closeModal() { if (!form.processing) { modalOpen.value = false; editing.value = null; form.reset(); } }
function save() {
    const plural = mutationKind.value === 'topic' ? 'topics' : 'audiences';
    const routeName = editing.value ? `platform.course-taxonomy.${plural}.update` : `platform.course-taxonomy.${plural}.store`;
    const method = editing.value ? 'patch' : 'post';
    form[method](route(routeName, editing.value?.id), {
        preserveScroll: true,
        onSuccess: () => {
            modalOpen.value = false;
            editing.value = null;
            form.reset();
        },
    });
}
function setStatus(row) {
    const plural = activeTab.value;
    statusBusy.value = `${plural}-${row.id}`;
    router.patch(route(`platform.course-taxonomy.${plural}.status`, row.id), { is_active: !row.is_active }, {
        preserveScroll: true,
        onError: () => { loadError.value = `${noun.value} tidak dapat diperbarui. Coba lagi.`; },
        onFinish: () => { statusBusy.value = null; },
    });
}
</script>

<template>
    <Head title="Course Taxonomy" />
    <AppLayout title="Course Taxonomy">
        <main class="fade-in space-y-6">
            <header class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-end sm:justify-between sm:p-8">
                <div><Link :href="route('platform.courses.index')" class="inline-flex min-h-11 items-center gap-2 rounded-xl text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"><svg aria-hidden="true" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6"/></svg>Kembali ke Courses</Link><p class="mt-4 text-sm font-semibold uppercase tracking-wide t-muted">Course governance</p><h1 class="font-display mt-2 text-3xl t-ink">Course Taxonomy</h1><p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Kelola Topic keamanan dan Audience global yang dipakai untuk mengklasifikasikan setiap CourseVersion.</p></div>
                <BaseButton class="w-full sm:w-auto" @click="openCreate">Tambah {{ noun }}</BaseButton>
            </header>

            <section class="card p-2" aria-label="Jenis taxonomy"><div class="grid grid-cols-2 gap-2"><button v-for="tab in [{ key: 'topics', label: 'Topics', count: topics.length }, { key: 'audiences', label: 'Audiences', count: audiences.length }]" :key="tab.key" type="button" class="min-h-11 rounded-2xl px-4 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="activeTab === tab.key ? 'bg-[var(--nav-active-bg)] text-[var(--nav-active-text)]' : 't-muted hover:bg-[var(--surface-2)] hover:t-ink'" :aria-pressed="activeTab === tab.key" @click="activeTab = tab.key"><span>{{ tab.label }}</span><BaseBadge class="ml-2" variant="neutral" size="sm">{{ tab.count }}</BaseBadge></button></div></section>

            <form class="card grid gap-4 p-4 md:grid-cols-[1fr_220px_auto] md:items-end" @submit.prevent="visit">
                <BaseInput id="taxonomy-search" v-model="search" label="Cari taxonomy" placeholder="Nama atau kode" />
                <BaseSelect id="taxonomy-status" v-model="status" label="Status" @update:model-value="visit"><option value="">Semua status</option><option value="active">Aktif</option><option value="inactive">Tidak aktif</option></BaseSelect>
                <div class="flex gap-2"><BaseButton type="submit" :loading="loading">Cari</BaseButton><BaseButton v-if="search || status" variant="ghost" @click="clearFilters">Reset</BaseButton></div>
            </form>
            <BaseAlert v-if="loadError" variant="danger" title="Terjadi kesalahan">{{ loadError }}</BaseAlert>
            <div v-if="loading" class="grid gap-4" aria-label="Memuat Course Taxonomy" aria-live="polite"><div v-for="n in 4" :key="n" class="skeleton h-24 rounded-2xl" /></div>
            <template v-else-if="rows.length">
                <BaseTableContainer class="hidden md:block" :aria-label="`Daftar ${noun}`"><table class="w-full text-left text-sm"><thead><tr><th class="px-5 py-4">Nama</th><th class="px-5 py-4">Kode stabil</th><th class="px-5 py-4">Status</th><th class="px-5 py-4 text-right">Aksi</th></tr></thead><tbody><tr v-for="row in rows" :key="row.id"><td class="px-5 py-4"><strong class="block t-ink">{{ row.name }}</strong><span v-if="row.description" class="mt-1 block max-w-xl t-muted">{{ row.description }}</span></td><td class="px-5 py-4 font-mono text-xs t-muted">{{ row.code }}</td><td class="px-5 py-4"><BaseBadge :variant="row.is_active ? 'success' : 'neutral'">{{ row.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></td><td class="px-5 py-4"><div class="flex justify-end gap-2"><BaseButton size="sm" variant="secondary" @click="openEdit(row)">Edit</BaseButton><BaseButton size="sm" :variant="row.is_active ? 'danger' : 'secondary'" :loading="statusBusy === `${activeTab}-${row.id}`" @click="setStatus(row)">{{ row.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</BaseButton></div></td></tr></tbody></table></BaseTableContainer>
                <div class="grid gap-4 md:hidden"><article v-for="row in rows" :key="row.id" class="card p-5"><div class="flex items-start justify-between gap-3"><div class="min-w-0"><h2 class="font-display break-words text-lg t-ink">{{ row.name }}</h2><p class="mt-1 break-all font-mono text-xs t-muted">{{ row.code }}</p></div><BaseBadge :variant="row.is_active ? 'success' : 'neutral'">{{ row.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></div><p v-if="row.description" class="mt-4 text-sm leading-6 t-muted">{{ row.description }}</p><div class="mt-5 grid grid-cols-2 gap-2"><BaseButton variant="secondary" @click="openEdit(row)">Edit</BaseButton><BaseButton :variant="row.is_active ? 'danger' : 'secondary'" :loading="statusBusy === `${activeTab}-${row.id}`" @click="setStatus(row)">{{ row.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</BaseButton></div></article></div>
            </template>
            <section v-else class="card"><EmptyState :title="activeTab === 'topics' ? 'Tidak ada Awareness Topics tersedia' : 'Tidak ada Audience tersedia'" :message="activeTab === 'topics' ? 'Tambahkan Topic agar Course dapat diklasifikasikan berdasarkan risiko dan materi awareness.' : 'Tambahkan Audience agar relevansi Course dapat dijelaskan dengan jelas.'" /><div class="flex justify-center pb-8"><BaseButton @click="openCreate">Tambah {{ noun }}</BaseButton></div></section>
        </main>

        <Modal :show="modalOpen" max-width="lg" :closeable="!form.processing" @close="closeModal"><form class="p-6 sm:p-8" :aria-labelledby="`${mutationKind}-form-title`" @submit.prevent="save"><h2 :id="`${mutationKind}-form-title`" class="font-display text-2xl t-ink">{{ editing ? `Edit ${noun}` : `Tambah ${noun}` }}</h2><p class="mt-2 text-sm leading-6 t-muted">Kode adalah identitas semantik stabil dan tidak dapat diubah setelah dibuat.</p><div class="mt-6 space-y-5"><BaseInput :id="`${mutationKind}-code`" v-model="form.code" label="Kode" placeholder="contoh: social-engineering" :disabled="Boolean(editing)" :error="form.errors.code" :hint="editing ? 'Kode tidak dapat diubah.' : 'Gunakan huruf kecil, angka, dan tanda hubung.'" required /><BaseInput :id="`${mutationKind}-name`" v-model="form.name" label="Nama" :error="form.errors.name" required /><BaseTextarea :id="`${mutationKind}-description`" v-model="form.description" label="Deskripsi" :error="form.errors.description" :rows="4" /></div><div class="mt-7 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="form.processing" @click="closeModal">Batal</BaseButton><BaseButton type="submit" :loading="form.processing">{{ form.processing ? 'Menyimpan…' : 'Simpan' }}</BaseButton></div></form></Modal>
    </AppLayout>
</template>
