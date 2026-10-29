<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseAlert, BaseBadge } from '@/Components';

const props = defineProps({ assignments: { type: Array, default: () => [] } });

const activeAssignments = computed(() => props.assignments.filter((assignment) => ['assigned', 'in_progress'].includes(assignment.status)));
const historicalAssignments = computed(() => props.assignments.filter((assignment) => ['completed', 'cancelled'].includes(assignment.status)));
const groups = computed(() => [
    { key: 'active', title: 'Training legacy aktif', description: 'Assignment sebelum cutover yang masih dapat Anda selesaikan.', assignments: activeAssignments.value },
    { key: 'history', title: 'Riwayat training legacy', description: 'Hasil selesai dan pembatalan tersimpan sebagai catatan baca-saja.', assignments: historicalAssignments.value },
]);

const statusLabel = (status) => ({ assigned: 'Ditugaskan', in_progress: 'Sedang dikerjakan', completed: 'Selesai', cancelled: 'Dibatalkan' }[status] || 'Ditugaskan');
const statusVariant = (status) => ({ assigned: 'draft', in_progress: 'active', completed: 'completed', cancelled: 'danger' }[status] || 'draft');
const ctaLabel = (status) => ['completed', 'cancelled'].includes(status) ? 'Lihat catatan' : (status === 'in_progress' ? 'Lanjutkan assignment' : 'Mulai assignment');
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '-';
</script>

<template>
    <Head title="Training Legacy" />
    <AppLayout title="Training Legacy">
        <main class="space-y-8 fade-in">
            <header class="card p-6 sm:p-8">
                <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Kompatibilitas pembelajaran</p>
                <h1 class="font-display mt-2 text-3xl font-bold t-ink">Training legacy dan riwayat</h1>
                <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Halaman ini hanya mempertahankan assignment Module yang dibuat sebelum cutover. Semua pembelajaran baru tersedia melalui Course.</p>
                <BaseAlert class="mt-5" variant="info" title="Course adalah alur utama">Assignment legacy aktif tetap dapat diselesaikan. Catatan selesai atau dibatalkan tidak dapat diubah maupun dibuka kembali.</BaseAlert>
                <Link :href="route('user.courses.index')" class="btn btn-primary mt-5 inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">Buka Pembelajaran Saya</Link>
            </header>

            <template v-if="assignments.length">
                <section v-for="group in groups" v-show="group.assignments.length" :key="group.key" :aria-labelledby="`legacy-${group.key}-title`">
                    <div class="mb-4">
                        <h2 :id="`legacy-${group.key}-title`" class="font-display text-xl font-bold t-ink">{{ group.title }}</h2>
                        <p class="mt-1 text-sm t-muted">{{ group.description }}</p>
                    </div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <article v-for="assignment in group.assignments" :key="assignment.id" class="card flex flex-col gap-5 p-6">
                            <div class="flex items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide t-muted">Modul legacy</p>
                                    <h3 class="font-display text-lg font-semibold t-ink">{{ assignment.module.title }}</h3>
                                    <p v-if="assignment.module.description" class="mt-2 line-clamp-2 text-sm t-muted">{{ assignment.module.description }}</p>
                                </div>
                                <BaseBadge class="shrink-0" :variant="statusVariant(assignment.status)">{{ statusLabel(assignment.status) }}</BaseBadge>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm t-muted">
                                <span>{{ assignment.module.duration_minutes }} menit</span>
                                <span>Ditugaskan {{ formatDate(assignment.created_at) }}</span>
                                <span v-if="assignment.score !== null" class="font-medium t-ink">Skor {{ assignment.score }}</span>
                            </div>
                            <Link :href="route('user.training.show', assignment.id)" class="btn mt-auto w-full justify-center transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" :class="group.key === 'active' ? 'btn-primary' : 'btn-secondary'">{{ ctaLabel(assignment.status) }}</Link>
                        </article>
                    </div>
                </section>
            </template>

            <div v-else class="card p-6 sm:p-8">
                <EmptyState title="Tidak ada data training legacy" message="Akun Anda tidak memiliki assignment Module sebelum cutover. Gunakan Pembelajaran Saya untuk Course yang aktif dan riwayat Course." />
                <div class="flex justify-center pb-4"><Link :href="route('user.courses.index')" class="btn btn-primary">Buka Pembelajaran Saya</Link></div>
            </div>
        </main>
    </AppLayout>
</template>
