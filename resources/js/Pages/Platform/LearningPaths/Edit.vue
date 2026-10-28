<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';

const props = defineProps({ path: Object, course_options: { type: Array, default: () => [] } });
const details = useForm({ name: props.path.name, description: props.path.description ?? '' });
const courses = useForm({ courses: props.path.courses.map(course => ({ course_id: course.course_id, is_required: course.is_required })) });
const selectedCourse = ref('');
const lifecycleBusy = ref(false);
const lifecycleError = ref('');
const optionsById = computed(() => Object.fromEntries(props.course_options.map(course => [course.id, course])));
const available = computed(() => props.course_options.filter(option => !courses.courses.some(entry => entry.course_id === option.id)));
const selectedRows = computed(() => courses.courses.map((entry, index) => ({ ...entry, ...optionsById.value[entry.course_id], position: index + 1 })));
const hasLocalStructuralBlocker = computed(() => !courses.courses.length || !courses.courses.some(entry => entry.is_required));
const statusLabel = { draft: 'Draft', active: 'Aktif', inactive: 'Tidak aktif' };
const statusVariant = { draft: 'neutral', active: 'success', inactive: 'warning' };

function addCourse() { const id = Number(selectedCourse.value); if (!id || courses.courses.some(entry => entry.course_id === id)) return; courses.courses.push({ course_id: id, is_required: courses.courses.length === 0 }); selectedCourse.value = ''; }
function removeCourse(index) { courses.courses.splice(index, 1); }
function move(index, delta) { const target = index + delta; if (target < 0 || target >= courses.courses.length) return; [courses.courses[index], courses.courses[target]] = [courses.courses[target], courses.courses[index]]; }
function saveDetails() { details.patch(route('platform.learning-paths.update', props.path.id), { preserveScroll: true }); }
function saveCourses() { courses.put(route('platform.learning-paths.courses.sync', props.path.id), { preserveScroll: true }); }
function transition(action) { lifecycleBusy.value = true; lifecycleError.value = ''; router.post(route(`platform.learning-paths.${action}`, props.path.id), {}, { preserveScroll: true, onError: errors => { lifecycleError.value = errors.status ?? 'Status Learning Path tidak dapat diperbarui.'; }, onFinish: () => { lifecycleBusy.value = false; } }); }
</script>

<template>
    <Head :title="`Kelola ${path.name}`" />
    <AppLayout title="Learning Paths"><main class="fade-in mx-auto max-w-6xl space-y-6">
        <header class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-end sm:justify-between sm:p-8"><div><Link :href="route('platform.learning-paths.index')" class="inline-flex min-h-11 items-center gap-2 rounded-xl text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"><svg aria-hidden="true" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6"/></svg>Kembali ke Learning Paths</Link><div class="mt-4 flex flex-wrap items-center gap-3"><h1 class="font-display text-3xl t-ink">{{ path.name }}</h1><BaseBadge :variant="statusVariant[path.status]">{{ statusLabel[path.status] }}</BaseBadge></div><p class="mt-2 font-mono text-xs t-muted">{{ path.code }}</p></div></header>

        <BaseAlert v-if="path.status === 'active'" variant="info" title="Perubahan hanya untuk penugasan mendatang">Perubahan definisi tidak akan mengubah penugasan historis. E2 akan menyimpan snapshot immutable saat Path ditugaskan.</BaseAlert>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
            <div class="space-y-6">
                <form class="card p-6" @submit.prevent="saveDetails"><p class="text-sm font-semibold uppercase tracking-wide t-muted">1. Detail</p><h2 class="font-display mt-2 text-xl t-ink">Identitas katalog</h2><div class="mt-5 grid gap-5"><BaseInput id="edit-path-code" :model-value="path.code" label="Kode stabil" hint="Kode tidak dapat diubah." disabled /><BaseInput id="edit-path-name" v-model="details.name" label="Nama Path" :error="details.errors.name" required /><BaseTextarea id="edit-path-description" v-model="details.description" label="Deskripsi" :rows="4" :error="details.errors.description" /></div><div class="mt-6 flex justify-end"><BaseButton type="submit" :loading="details.processing">{{ details.processing ? 'Menyimpan…' : 'Simpan detail' }}</BaseButton></div></form>

                <form class="card p-6" @submit.prevent="saveCourses"><p class="text-sm font-semibold uppercase tracking-wide t-muted">2. Courses</p><h2 class="font-display mt-2 text-xl t-ink">Urutan linear</h2><p class="mt-2 text-sm leading-6 t-muted">Tambahkan Course stabil, atur urutan, lalu tentukan wajib atau opsional.</p><div class="mt-5 flex flex-col gap-3 sm:flex-row"><label class="min-w-0 flex-1 text-sm t-muted">Pilih Course<select v-model="selectedCourse" class="mt-1 min-h-11 w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-3 t-ink transition focus:border-[var(--brand)] focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"><option value="">Pilih Course</option><option v-for="option in available" :key="option.id" :value="option.id">{{ option.title }} ({{ option.code }}){{ option.retired ? ' — Retired' : !option.published ? ' — Belum published' : '' }}</option></select></label><BaseButton class="sm:self-end" variant="secondary" :disabled="!selectedCourse" @click="addCourse">Tambah Course</BaseButton></div>
                    <p v-if="courses.errors.courses" class="mt-3 text-sm text-[var(--danger)]" role="alert">{{ courses.errors.courses }}</p>
                    <ol v-if="selectedRows.length" class="mt-5 space-y-3"><li v-for="(course, index) in selectedRows" :key="course.course_id" class="rounded-2xl border border-[var(--line)] bg-[var(--surface-2)] p-4"><div class="flex flex-col gap-4 sm:flex-row sm:items-center"><span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--surface)] font-semibold tabular-nums t-ink">{{ course.position }}</span><div class="min-w-0 flex-1"><strong class="block t-ink">{{ course.title }}</strong><span class="font-mono text-xs t-muted">{{ course.code }}</span><BaseAlert v-if="course.retired || !course.published" class="mt-3" variant="warning" title="Course tidak siap untuk penugasan baru">{{ course.retired ? 'Course sudah retired. Ganti Course ini sebelum aktivasi.' : 'Course belum memiliki versi published.' }}</BaseAlert></div><label class="inline-flex min-h-11 items-center gap-2 rounded-xl px-2 text-sm font-semibold t-ink"><input v-model="courses.courses[index].is_required" type="checkbox" class="h-5 w-5 rounded border-[var(--line)] text-[var(--brand)] focus:ring-[var(--brand)]" />Wajib</label><div class="flex gap-2"><button type="button" class="min-h-11 rounded-xl border border-[var(--line)] px-3 t-ink transition hover:border-[var(--brand)] hover:bg-[var(--surface)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px disabled:opacity-40" :disabled="index === 0" :aria-label="`Naikkan ${course.title}`" @click="move(index, -1)">Naik</button><button type="button" class="min-h-11 rounded-xl border border-[var(--line)] px-3 t-ink transition hover:border-[var(--brand)] hover:bg-[var(--surface)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px disabled:opacity-40" :disabled="index === selectedRows.length - 1" :aria-label="`Turunkan ${course.title}`" @click="move(index, 1)">Turun</button><button type="button" class="min-h-11 rounded-xl px-3 text-[var(--danger)] transition hover:bg-[var(--danger-bg)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--danger)] active:translate-y-px" :aria-label="`Hapus ${course.title}`" @click="removeCourse(index)">Hapus</button></div></div></li></ol>
                    <div v-else class="mt-5 rounded-2xl border border-dashed border-[var(--line)] p-8 text-center text-sm t-muted">Belum ada Course. Tambahkan minimal satu Course untuk menyiapkan aktivasi.</div><div class="mt-6 flex justify-end"><BaseButton type="submit" :loading="courses.processing">{{ courses.processing ? 'Menyimpan urutan…' : 'Simpan urutan Course' }}</BaseButton></div>
                </form>
            </div>

            <aside class="card h-fit p-6 lg:sticky lg:top-6"><p class="text-sm font-semibold uppercase tracking-wide t-muted">3. Readiness / Status</p><h2 class="font-display mt-2 text-xl t-ink">Kesiapan aktivasi</h2><div v-if="path.readiness_blockers.length" class="mt-5"><BaseAlert variant="warning" title="Belum siap"><ul class="mt-2 list-disc space-y-1 pl-5"><li v-for="blocker in path.readiness_blockers" :key="blocker">{{ blocker }}</li></ul></BaseAlert></div><BaseAlert v-else class="mt-5" variant="success" title="Siap diaktifkan">Struktur memiliki Course published yang valid dan minimal satu Course wajib.</BaseAlert><BaseAlert v-if="lifecycleError" class="mt-4" variant="danger" title="Status gagal diperbarui">{{ lifecycleError }}</BaseAlert><div class="mt-6"><BaseButton v-if="path.status !== 'active'" class="w-full" :loading="lifecycleBusy" :disabled="hasLocalStructuralBlocker" @click="transition('activate')">{{ lifecycleBusy ? 'Mengaktifkan…' : 'Aktifkan Path' }}</BaseButton><BaseButton v-else class="w-full" variant="danger" :loading="lifecycleBusy" @click="transition('deactivate')">{{ lifecycleBusy ? 'Menonaktifkan…' : 'Nonaktifkan Path' }}</BaseButton></div><p v-if="path.status === 'inactive'" class="mt-4 text-xs leading-5 t-muted">Path tetap tersimpan dan dapat diaktifkan kembali setelah semua blocker diselesaikan.</p></aside>
        </div>
    </main></AppLayout>
</template>
