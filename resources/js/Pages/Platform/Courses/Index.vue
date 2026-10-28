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

const props = defineProps({ courses: { type: Array, default: () => [] }, meta: Object, filters: Object });
const search = ref(props.filters?.search ?? '');
const status = ref(props.filters?.status ?? '');
const loading = ref(false);
const loadError = ref('');
const createOpen = ref(false);
const form = useForm({ title: '', description: '', learning_objectives: [''], estimated_duration_minutes: null });
const hasFilters = computed(() => Boolean(search.value || status.value));
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
const stateText = (course) => {
    const retired = course.retired ? 'Retired · ' : '';
    if (course.published && course.draft) return `${retired}Published v${course.published.version_number} + Draft v${course.draft.version_number}`;
    if (course.published) return `${retired}Published v${course.published.version_number}`;
    if (course.draft) return `${retired}Draft v${course.draft.version_number}`;
    return `${retired}Belum memiliki versi`;
};
const stateVariant = (course) => course.retired ? 'archived' : course.draft ? 'draft' : course.published ? 'published' : 'neutral';

function visit(page = 1) {
    router.get(route('platform.courses.index'), { search: search.value || undefined, status: status.value || undefined, page }, {
        preserveState: true, replace: true,
        onStart: () => { loading.value = true; loadError.value = ''; },
        onError: () => { loadError.value = 'Daftar Course tidak dapat dimuat. Coba lagi.'; },
        onFinish: () => { loading.value = false; },
    });
}
function clearFilters() { search.value = ''; status.value = ''; visit(); }
function closeCreate() { if (!form.processing) { createOpen.value = false; form.clearErrors(); } }
function addObjective() { if (form.learning_objectives.length < 100) form.learning_objectives.push(''); }
function removeObjective(index) { form.learning_objectives.splice(index, 1); if (!form.learning_objectives.length) form.learning_objectives.push(''); }
function submitCreate() {
    form.transform((data) => ({ ...data, learning_objectives: data.learning_objectives.filter((item) => item.trim() !== '') }))
        .post(route('platform.courses.store'), { preserveScroll: true });
}
function createDraft(course) { router.post(route('platform.courses.draft.store', course.id)); }
</script>

<template>
    <Head title="Courses" />
    <AppLayout title="Courses">
        <main class="fade-in space-y-6">
            <header class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8">
                <div><p class="text-sm font-semibold uppercase tracking-wide t-muted">Content</p><h2 class="font-display mt-2 text-3xl t-ink">Courses</h2><p class="mt-2 max-w-2xl text-sm t-muted">Bangun kurikulum terstruktur dan terbitkan versi yang siap digunakan organisasi.</p></div>
                <div class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row"><Link :href="route('platform.course-taxonomy.index')" class="btn btn-secondary w-full sm:w-auto">Kelola Taxonomy</Link><BaseButton class="w-full sm:w-auto" @click="createOpen = true">Create Course</BaseButton></div>
            </header>
            <form class="card grid gap-4 p-4 md:grid-cols-[1fr_220px_auto] md:items-end" @submit.prevent="visit()">
                <BaseInput id="course-search" v-model="search" label="Cari Course" placeholder="Judul atau kode Course" />
                <BaseSelect id="course-status" v-model="status" label="Status" @update:model-value="visit()"><option value="">All</option><option value="draft">Draft</option><option value="published">Published</option><option value="retired">Retired</option></BaseSelect>
                <div class="flex gap-2"><BaseButton type="submit" :loading="loading">Cari</BaseButton><BaseButton v-if="hasFilters" variant="ghost" @click="clearFilters">Reset</BaseButton></div>
            </form>
            <BaseAlert v-if="loadError" variant="danger" title="Gagal memuat">{{ loadError }}</BaseAlert>
            <div v-if="loading" class="grid gap-4" aria-live="polite" aria-label="Memuat Courses"><div v-for="n in 4" :key="n" class="skeleton h-24 rounded-2xl" /></div>
            <template v-else-if="courses.length">
                <BaseTableContainer class="hidden md:block" aria-label="Daftar Course">
                    <table class="w-full text-left text-sm"><thead><tr><th class="px-5 py-4">Course</th><th class="px-5 py-4">Status</th><th class="px-5 py-4 text-right">Modul</th><th class="px-5 py-4 text-right">Item</th><th class="px-5 py-4">Diperbarui</th><th class="px-5 py-4 text-right">Aksi</th></tr></thead><tbody><tr v-for="course in courses" :key="course.id"><td class="px-5 py-4"><strong class="block t-ink">{{ course.title }}</strong><span class="font-mono text-xs t-muted">{{ course.code }}</span></td><td class="px-5 py-4"><BaseBadge :variant="stateVariant(course)">{{ stateText(course) }}</BaseBadge></td><td class="px-5 py-4 text-right tabular-nums">{{ course.module_count }}</td><td class="px-5 py-4 text-right tabular-nums">{{ course.learning_item_count }}</td><td class="px-5 py-4"><time :datetime="course.updated_at">{{ formatDate(course.updated_at) }}</time></td><td class="px-5 py-4"><div class="flex justify-end gap-2"><Link :href="route('platform.courses.show', course.id)" class="btn btn-primary">Open Builder</Link><BaseButton v-if="course.published && !course.draft && !course.retired" size="sm" variant="secondary" @click="createDraft(course)">Create Draft</BaseButton></div></td></tr></tbody></table>
                </BaseTableContainer>
                <div class="grid gap-4 md:hidden"><article v-for="course in courses" :key="course.id" class="card p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="font-display text-lg t-ink">{{ course.title }}</h2><p class="mt-1 font-mono text-xs t-muted">{{ course.code }}</p></div><BaseBadge :variant="stateVariant(course)">{{ stateText(course) }}</BaseBadge></div><dl class="mt-5 grid grid-cols-3 gap-3 text-sm"><div><dt class="t-muted">Modul</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ course.module_count }}</dd></div><div><dt class="t-muted">Item</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ course.learning_item_count }}</dd></div><div><dt class="t-muted">Update</dt><dd class="mt-1 text-right t-ink">{{ formatDate(course.updated_at) }}</dd></div></dl><div class="mt-5 grid gap-2"><Link :href="route('platform.courses.show', course.id)" class="btn btn-primary w-full">Open Builder</Link><BaseButton v-if="course.published && !course.draft && !course.retired" variant="secondary" class="w-full" @click="createDraft(course)">Create Draft</BaseButton></div></article></div>
                <nav v-if="meta.last_page > 1" class="flex items-center justify-between gap-4" aria-label="Pagination Courses"><BaseButton variant="secondary" :disabled="meta.current_page <= 1" @click="visit(meta.current_page - 1)">Sebelumnya</BaseButton><span class="text-sm t-muted">Halaman {{ meta.current_page }} dari {{ meta.last_page }}</span><BaseButton variant="secondary" :disabled="meta.current_page >= meta.last_page" @click="visit(meta.current_page + 1)">Berikutnya</BaseButton></nav>
            </template>
            <div v-else class="card"><EmptyState :title="hasFilters ? 'Course tidak ditemukan' : 'Belum ada Course'" :message="hasFilters ? 'Ubah pencarian atau filter untuk melihat hasil lain.' : 'Buat Course pertama untuk memulai authoring.'" /><div class="flex justify-center pb-8"><BaseButton v-if="hasFilters" variant="secondary" @click="clearFilters">Reset filter</BaseButton><BaseButton v-else @click="createOpen = true">Create Course</BaseButton></div></div>
        </main>
        <Modal :show="createOpen" max-width="2xl" @close="closeCreate"><form class="p-5 sm:p-7" aria-labelledby="create-course-title" @submit.prevent="submitCreate"><div class="flex items-start justify-between gap-4"><div><h2 id="create-course-title" class="font-display text-2xl t-ink">Create Course</h2><p class="mt-1 text-sm t-muted">Course baru dimulai sebagai Draft v1. Kode Course dibuat otomatis oleh server.</p></div><button type="button" class="flex h-11 w-11 items-center justify-center rounded-xl t-muted hover:bg-[var(--surface-2)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]" aria-label="Tutup dialog" @click="closeCreate">×</button></div><div class="mt-6 grid gap-5"><BaseInput id="new-course-title" v-model="form.title" label="Judul" :error="form.errors.title" required /><BaseTextarea id="new-course-description" v-model="form.description" label="Deskripsi" :error="form.errors.description" /><BaseInput id="new-course-duration" v-model.number="form.estimated_duration_minutes" type="number" label="Estimasi durasi (menit)" :error="form.errors.estimated_duration_minutes" /><fieldset><legend class="text-sm font-medium t-muted">Learning objectives</legend><div class="mt-2 space-y-3"><div v-for="(_, index) in form.learning_objectives" :key="index" class="flex items-start gap-2"><BaseInput :id="`objective-${index}`" v-model="form.learning_objectives[index]" :label="`Objective ${index + 1}`" :error="form.errors[`learning_objectives.${index}`]" class="flex-1" /><BaseButton variant="ghost" :aria-label="`Hapus objective ${index + 1}`" @click="removeObjective(index)">Hapus</BaseButton></div></div><BaseButton class="mt-3" variant="secondary" :disabled="form.learning_objectives.length >= 100" @click="addObjective">Tambah objective</BaseButton></fieldset></div><div class="mt-7 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="form.processing" @click="closeCreate">Batal</BaseButton><BaseButton type="submit" :loading="form.processing">{{ form.processing ? 'Creating Course…' : 'Create Course' }}</BaseButton></div></form></Modal>
    </AppLayout>
</template>
