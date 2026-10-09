<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';
import CourseContentEditor from '@/Components/CourseContentEditor.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';
import { useToast } from '@/Composables/useToast';

const props = defineProps({ course: Object, curriculum: Object });
const toast = useToast();
const cloneData = (value) => JSON.parse(JSON.stringify(value ?? []));
const modules = ref(cloneData(props.curriculum.modules));
const editable = computed(() => Boolean(props.course.draft));
const itemCount = computed(() => modules.value.reduce((total, module) => total + module.items.length, 0));
const moduleOpen = ref(false);
const moduleEditing = ref(null);
const editorOpen = ref(false);
const editorModule = ref(null);
const editorItem = ref(null);
const editorType = ref('article');
const contentEditor = ref(null);
const deleteTarget = ref(null);
const reorderError = ref('');
const moduleForm = useForm({ title: '', description: '' });

watch(() => props.curriculum.modules, (value) => {
    modules.value = cloneData(value);
    if (editorItem.value) {
        const module = modules.value.find((entry) => entry.id === editorModule.value?.id);
        editorModule.value = module ?? editorModule.value;
        editorItem.value = module?.items.find((entry) => entry.id === editorItem.value.id) ?? editorItem.value;
    }
}, { deep: true });

function openModule(module = null) { moduleEditing.value = module; moduleForm.title = module?.title ?? ''; moduleForm.description = module?.description ?? ''; moduleForm.clearErrors(); moduleOpen.value = true; }
function closeModule() { if (!moduleForm.processing) { moduleOpen.value = false; moduleEditing.value = null; moduleForm.reset(); } }
function saveModule() {
    const options = { preserveScroll: true, onSuccess: closeModule };
    if (moduleEditing.value) moduleForm.patch(route('platform.courses.modules.update', [props.course.id, moduleEditing.value.id]), options);
    else moduleForm.post(route('platform.courses.modules.store', props.course.id), options);
}
function openEditor(module, type, item = null) { editorModule.value = module; editorType.value = type; editorItem.value = item; editorOpen.value = true; }
function closeEditor() { editorOpen.value = false; editorModule.value = null; editorItem.value = null; }
function requestEditorClose() { contentEditor.value?.requestClose?.() ?? closeEditor(); }
function requestDelete(kind, module, item = null) { deleteTarget.value = { kind, module, item }; }
function confirmDelete() {
    const target = deleteTarget.value; if (!target) return;
    const options = { preserveScroll: true, onSuccess: () => { deleteTarget.value = null; }, onError: (errors) => { toast.error(Object.values(errors).flat()[0] ?? 'Konten gagal dihapus.'); } };
    if (target.kind === 'module') router.delete(route('platform.courses.modules.destroy', [props.course.id, target.module.id]), options);
    else router.delete(route('platform.courses.items.destroy', [props.course.id, target.module.id, target.item.id]), options);
}
function moveModule(index, direction) {
    const target = index + direction; if (target < 0 || target >= modules.value.length) return;
    const previous = cloneData(modules.value); const next = [...modules.value]; [next[index], next[target]] = [next[target], next[index]]; modules.value = next; reorderError.value = '';
    router.put(route('platform.courses.modules.reorder', props.course.id), { module_ids: next.map((module) => module.id) }, { preserveScroll: true, only: ['curriculum'], onSuccess: () => toast.success('Urutan modul tersimpan.'), onError: () => { modules.value = previous; reorderError.value = 'Urutan modul gagal disimpan dan telah dikembalikan.'; toast.error(reorderError.value); } });
}
function moveItem(moduleIndex, itemIndex, direction) {
    const target = itemIndex + direction; const module = modules.value[moduleIndex]; if (target < 0 || target >= module.items.length) return;
    const previous = cloneData(module.items); const next = [...module.items]; [next[itemIndex], next[target]] = [next[target], next[itemIndex]]; module.items = next; reorderError.value = '';
    router.put(route('platform.courses.items.reorder', [props.course.id, module.id]), { learning_item_ids: next.map((item) => item.id) }, { preserveScroll: true, only: ['curriculum'], onSuccess: () => toast.success('Urutan item tersimpan.'), onError: () => { module.items = previous; reorderError.value = 'Urutan Learning Item gagal disimpan dan telah dikembalikan.'; toast.error(reorderError.value); } });
}
const typeLabel = { article: 'Article', video: 'Video', quiz: 'Quiz' };
const duration = (seconds) => seconds ? `${Math.ceil(seconds / 60)} mnt` : 'Durasi belum diisi';
const summary = (item) => item.type === 'article' ? 'Rich text + media privat' : item.type === 'video' ? `${item.video.source_type} · ${item.video.duration_seconds} detik` : `${item.quiz.purpose.replaceAll('_', ' ')} · ${item.quiz.questions.length} pertanyaan`;
</script>

<template>
    <Head title="Curriculum Course" />
    <AppLayout title="Course Builder">
        <CourseBuilderShell :course="course" active="curriculum">
            <BaseAlert v-if="!editable" variant="info" title="Published curriculum is immutable">Kurikulum Published v{{ course.published?.version_number }} ditampilkan read-only. Buat draft dari Overview untuk mengedit.</BaseAlert>
            <BaseAlert v-if="reorderError" variant="danger">{{ reorderError }}</BaseAlert>
            <section class="card flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-7" aria-labelledby="curriculum-heading"><div><h2 id="curriculum-heading" class="font-display text-2xl t-ink">Course Curriculum</h2><p class="mt-1 text-sm t-muted">{{ modules.length }} modul · {{ itemCount }} Learning Item</p></div><BaseButton v-if="editable" class="w-full sm:w-auto" @click="openModule()">Add Module</BaseButton></section>
            <div v-if="modules.length" class="space-y-5">
                <article v-for="(module, moduleIndex) in modules" :key="module.id" class="card overflow-hidden">
                    <header class="flex flex-col gap-4 border-b p-5 sm:flex-row sm:items-start sm:justify-between sm:p-6" style="border-color:var(--line)"><div class="flex min-w-0 gap-4"><span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-[var(--brand-soft)] font-bold t-ink">{{ moduleIndex + 1 }}</span><div><h3 class="font-display text-xl t-ink">{{ module.title }}</h3><p v-if="module.description" class="mt-1 text-sm leading-6 t-muted">{{ module.description }}</p><p class="mt-2 text-xs t-muted">{{ module.items.length }} Learning Item</p></div></div><div v-if="editable" class="flex flex-wrap gap-2"><BaseButton size="sm" variant="ghost" :disabled="moduleIndex === 0" @click="moveModule(moduleIndex, -1)">Move Up</BaseButton><BaseButton size="sm" variant="ghost" :disabled="moduleIndex === modules.length - 1" @click="moveModule(moduleIndex, 1)">Move Down</BaseButton><BaseButton size="sm" variant="secondary" @click="openModule(module)">Edit</BaseButton><BaseButton size="sm" variant="danger" @click="requestDelete('module', module)">Delete</BaseButton></div></header>
                    <div class="p-4 sm:p-6">
                        <div v-if="module.items.length" class="space-y-3"><article v-for="(item, itemIndex) in module.items" :key="item.id" class="rounded-2xl border p-4" style="border-color:var(--line);background:var(--surface-2)"><div class="flex flex-col gap-4 lg:flex-row lg:items-center"><div class="flex min-w-0 flex-1 items-start gap-3"><span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[var(--brand-soft)]" aria-hidden="true"><svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8"><path v-if="item.type === 'article'" d="M6 3h9l3 3v15H6zM9 11h6M9 15h6"/><path v-else-if="item.type === 'video'" d="M4 6h12v12H4zM16 10l4-2v8l-4-2z"/><path v-else d="M6 3h12v18H6zM9 8h6M9 12h6M9 16h3"/></svg></span><div class="min-w-0"><div class="flex flex-wrap items-center gap-2"><h4 class="font-semibold t-ink">{{ item.title }}</h4><BaseBadge variant="neutral" size="sm">{{ typeLabel[item.type] }}</BaseBadge><BaseBadge :variant="item.is_required ? 'brand' : 'neutral'" size="sm">{{ item.is_required ? 'Required' : 'Optional' }}</BaseBadge></div><p class="mt-1 text-sm t-muted">{{ summary(item) }} · {{ duration(item.estimated_duration_seconds) }} · Posisi {{ itemIndex + 1 }}</p></div></div><div v-if="editable" class="flex flex-wrap gap-2"><BaseButton size="sm" variant="ghost" :disabled="itemIndex === 0" @click="moveItem(moduleIndex, itemIndex, -1)">Move Up</BaseButton><BaseButton size="sm" variant="ghost" :disabled="itemIndex === module.items.length - 1" @click="moveItem(moduleIndex, itemIndex, 1)">Move Down</BaseButton><BaseButton size="sm" variant="secondary" @click="openEditor(module, item.type, item)">Edit</BaseButton><BaseButton size="sm" variant="danger" @click="requestDelete('item', module, item)">Delete</BaseButton></div></div></article></div>
                        <div v-else class="rounded-2xl border border-dashed" style="border-color:var(--line)"><EmptyState title="Modul masih kosong" message="Tambahkan Article, Video, atau Quiz." /></div>
                        <div v-if="editable" class="mt-5 flex flex-col gap-2 border-t pt-5 sm:flex-row sm:flex-wrap" style="border-color:var(--line)"><span class="self-center text-sm font-semibold t-muted sm:mr-2">Add Content</span><BaseButton size="sm" variant="secondary" @click="openEditor(module, 'article')">Article</BaseButton><BaseButton size="sm" variant="secondary" @click="openEditor(module, 'video')">Video</BaseButton><BaseButton size="sm" variant="secondary" @click="openEditor(module, 'quiz')">Quiz</BaseButton></div>
                    </div>
                </article>
            </div>
            <div v-else class="card"><EmptyState title="Belum ada modul" message="Tambahkan modul pertama untuk mulai menyusun kurikulum." /><div v-if="editable" class="flex justify-center pb-8"><BaseButton @click="openModule()">Add Module</BaseButton></div></div>
            <p class="sr-only" aria-live="polite">{{ reorderError }}</p>

            <Modal :show="moduleOpen" max-width="lg" @close="closeModule"><form class="p-6" aria-labelledby="module-dialog-title" @submit.prevent="saveModule"><h2 id="module-dialog-title" class="font-display text-2xl t-ink">{{ moduleEditing ? 'Edit Module' : 'Add Module' }}</h2><p class="mt-1 text-sm t-muted">Modul adalah grup datar; submodul tidak digunakan.</p><div class="mt-5 space-y-4"><BaseInput id="module-title" v-model="moduleForm.title" label="Judul modul" :error="moduleForm.errors.title" required /><BaseTextarea id="module-description" v-model="moduleForm.description" label="Deskripsi" :error="moduleForm.errors.description" /></div><div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="moduleForm.processing" @click="closeModule">Batal</BaseButton><BaseButton type="submit" :loading="moduleForm.processing">{{ moduleForm.processing ? 'Menyimpan…' : 'Simpan Module' }}</BaseButton></div></form></Modal>
            <Modal :show="editorOpen" :max-width="editorType === 'article' ? 'course' : '2xl'" @close="requestEditorClose"><CourseContentEditor v-if="editorOpen" ref="contentEditor" :key="`${editorType}-${editorItem?.id ?? 'new'}`" :course="course" :version="curriculum.version" :module="editorModule" :item="editorItem" :type="editorType" @close="closeEditor" /></Modal>
            <Modal :show="Boolean(deleteTarget)" max-width="lg" @close="deleteTarget = null"><div class="p-6" aria-labelledby="delete-content-title"><h2 id="delete-content-title" class="font-display text-2xl t-ink">Konfirmasi delete</h2><p class="mt-3 text-sm leading-6 t-muted">{{ deleteTarget?.kind === 'module' ? 'Deleting this module also deletes its contained learning items.' : `Hapus Learning Item “${deleteTarget?.item?.title}”?` }}</p><BaseAlert class="mt-4" variant="warning">Backend dapat menolak penghapusan jika Quiz memiliki final attempts.</BaseAlert><div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" @click="deleteTarget = null">Batal</BaseButton><BaseButton variant="danger" @click="confirmDelete">Delete</BaseButton></div></div></Modal>
        </CourseBuilderShell>
    </AppLayout>
</template>
