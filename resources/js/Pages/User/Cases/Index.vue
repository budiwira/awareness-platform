<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ cases: { type: Array, default: () => [] } });
const difficultyBadge = (difficulty) => ({ beginner: 'success', intermediate: 'warning', advanced: 'danger' }[difficulty] ?? 'neutral');
</script>

<template>
    <Head title="Riwayat Case Study" />
    <AppLayout title="Riwayat Case Study">
        <section class="card mb-6 p-5 sm:p-6 fade-in">
            <p class="text-xs font-semibold uppercase tracking-wider t-muted">Kompatibilitas legacy</p>
            <h2 class="mt-2 font-display text-2xl font-bold t-ink">Partisipasi Case Study standalone</h2>
            <p class="mt-2 max-w-3xl text-sm leading-6 t-muted">Halaman ini hanya menampilkan Case Study yang pernah Anda mulai. Aktivitas baru kini tersedia melalui Course.</p>
            <BaseAlert class="mt-5" variant="info" title="Histori tetap tersedia">
                Hasil yang sudah selesai bersifat baca-saja. Partisipasi yang masih berjalan hanya dapat dilanjutkan selama akses organisasi Anda aktif.
            </BaseAlert>
            <Link :href="route('user.courses.index')" class="btn btn-secondary mt-5 inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Lihat Course Saya</Link>
        </section>

        <div v-if="cases.length" class="grid grid-cols-1 gap-4 md:grid-cols-2 fade-in">
            <article v-for="caseStudy in cases" :key="caseStudy.id" class="card flex flex-col p-5 sm:p-6">
                <div class="mb-2 flex items-start justify-between gap-3">
                    <h3 class="font-display text-lg font-semibold t-ink">{{ caseStudy.title }}</h3>
                    <BaseBadge :variant="difficultyBadge(caseStudy.difficulty)">{{ caseStudy.difficulty }}</BaseBadge>
                </div>
                <p class="mb-4 flex-1 text-sm leading-6 t-muted">{{ caseStudy.description || 'Tidak ada deskripsi.' }}</p>
                <div class="mb-4 text-xs tabular-nums t-muted">{{ caseStudy.scenes_count }} scene · {{ caseStudy.duration_minutes }} menit</div>
                <div class="flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <BaseBadge :variant="caseStudy.participation.status === 'completed' ? 'success' : 'info'">
                        {{ caseStudy.participation.status === 'completed' ? `Selesai · Skor ${caseStudy.participation.score}` : 'Sedang dikerjakan' }}
                    </BaseBadge>
                    <Link v-if="caseStudy.participation.status === 'completed'" :href="route('user.cases.result', caseStudy.participation.id)" class="btn btn-secondary inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Lihat Hasil</Link>
                    <Link v-else-if="caseStudy.participation.can_continue" :href="route('user.cases.run', caseStudy.participation.id)" class="btn btn-primary inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Lanjutkan</Link>
                </div>
                <BaseAlert v-if="caseStudy.participation.status === 'in_progress' && !caseStudy.participation.can_continue" class="mt-4" variant="warning" title="Akses lanjutan tidak tersedia">
                    Hubungi admin organisasi jika akses legacy ini perlu dipulihkan.
                </BaseAlert>
            </article>
        </div>
        <div v-else class="card fade-in">
            <EmptyState title="Belum ada riwayat legacy" message="Anda belum pernah memulai Case Study standalone. Pembelajaran baru tersedia melalui Course.">
                <template #action><Link :href="route('user.courses.index')" class="btn btn-secondary inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Buka Course</Link></template>
            </EmptyState>
        </div>
    </AppLayout>
</template>
