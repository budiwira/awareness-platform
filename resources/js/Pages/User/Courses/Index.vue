<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseBadge } from '@/Components';

defineProps({ assignments: { type: Array, required: true }, error: { type: String, default: null } });

const loading = ref(false);
const stopStart = router.on('start', () => { loading.value = true; });
const stopFinish = router.on('finish', () => { loading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const labels = { assigned: 'Ditugaskan', in_progress: 'Sedang dipelajari', needs_attention: 'Perlu perhatian', completed: 'Selesai', cancelled: 'Dibatalkan' };
const variants = { assigned: 'draft', in_progress: 'active', needs_attention: 'warning', completed: 'completed', cancelled: 'danger' };
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
</script>

<template>
    <Head title="Course Saya" />
    <AppLayout title="Course Saya">
        <section class="course-hero fade-in">
            <p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Pembelajaran terarah</p>
            <h1 class="font-display mt-2 text-2xl font-semibold t-ink">Lanjutkan Course Anda</h1>
            <p class="mt-2 max-w-2xl text-sm t-muted">Pelajari materi sesuai urutan yang ditetapkan dan simpan progres secara aman.</p>
        </section>

        <div v-if="loading" class="mt-6 grid gap-4 lg:grid-cols-2" aria-label="Memuat Course">
            <div v-for="index in 4" :key="index" class="card p-6"><div class="skeleton h-5 w-2/3" /><div class="skeleton mt-4 h-4 w-1/3" /><div class="skeleton mt-7 h-10 w-full" /></div>
        </div>
        <div v-else-if="error" class="card mt-6 p-8 text-center fade-in" role="alert">
            <h2 class="font-display text-lg font-semibold t-ink">Course belum dapat dimuat</h2>
            <p class="mt-2 text-sm t-muted">{{ error }}</p>
            <button class="btn btn-secondary mt-5" type="button" @click="router.reload()">Coba lagi</button>
        </div>
        <div v-else-if="assignments.length" class="mt-6 grid gap-4 lg:grid-cols-2">
            <article v-for="assignment in assignments" :key="assignment.id" class="card flex flex-col gap-5 p-6 fade-in">
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-wide t-muted">Course v{{ assignment.version_number ?? '—' }}</p>
                        <h2 class="font-display mt-2 text-lg font-semibold t-ink">{{ assignment.title }}</h2>
                    </div>
                    <BaseBadge :variant="variants[assignment.status] ?? 'neutral'">{{ labels[assignment.status] ?? assignment.status }}</BaseBadge>
                </div>
                <p class="text-sm t-muted">Ditugaskan {{ formatDate(assignment.assigned_at) }}</p>
                <div>
                    <div class="flex items-center justify-between gap-3 text-sm"><span class="t-muted">Progres wajib</span><strong class="tabular-nums t-ink">{{ assignment.progress.percentage }}%</strong></div>
                    <div class="mt-2 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" :aria-label="`Progres ${assignment.title}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="assignment.progress.percentage"><div class="h-full rounded-full transition-[width] duration-200" style="background: var(--brand)" :style="{ width: `${assignment.progress.percentage}%` }" /></div>
                    <p class="mt-2 text-xs t-muted">{{ assignment.progress.required_completed }} dari {{ assignment.progress.required_total }} materi wajib selesai<span v-if="assignment.progress.optional_total"> · {{ assignment.progress.optional_completed }}/{{ assignment.progress.optional_total }} opsional</span></p>
                </div>
                <Link
                    v-if="assignment.runtime_available"
                    :href="route('user.courses.continue', assignment.id)"
                    class="btn btn-primary mt-auto w-full justify-center transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2"
                >
                    {{ assignment.status === 'completed' ? 'Lihat penyelesaian' : assignment.status === 'needs_attention' ? 'Lihat yang perlu perhatian' : 'Lanjutkan belajar' }}
                    <svg class="ml-2 h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                </Link>
                <Link v-if="assignment.certificate_available" :href="route('user.courses.certificate', assignment.id)" class="btn btn-secondary w-full justify-center focus-visible:outline-none focus-visible:ring-2">Lihat sertifikat</Link>
                <p v-else class="rounded-xl px-4 py-3 text-sm t-ink" style="background: var(--surface-2)">Akses belajar sedang dijeda. Progres tetap tersimpan.</p>
            </article>
        </div>
        <div v-else class="card mt-6 fade-in"><EmptyState title="Belum ada Course" message="Course yang ditugaskan admin organisasi akan muncul di sini." /></div>
    </AppLayout>
</template>

<style scoped>
.course-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
</style>
