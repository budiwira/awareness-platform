<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ report: { type: Object, required: true } });

const statusLabels = { assigned: 'Ditugaskan', in_progress: 'Sedang berjalan', needs_attention: 'Perlu perhatian', completed: 'Selesai', cancelled: 'Dibatalkan' };
const statusClass = status => ({ assigned: 'status-draft', in_progress: 'status-active', needs_attention: 'badge-warn', completed: 'status-completed', cancelled: 'badge-danger' }[status] ?? 'badge-neutral');
const metric = value => value === null || value === undefined ? '—' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });
const date = value => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
</script>

<template>
    <Head :title="`Detail Pembelajaran: ${report.user.name}`" />
    <AppLayout :title="`Detail Pembelajaran: ${report.user.name}`">
        <main class="fade-in space-y-8">
            <Link :href="route('tenant.reports')" class="inline-flex min-h-11 items-center gap-2 rounded-xl px-3 text-sm font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
                Kembali ke laporan
            </Link>

            <header class="card p-6 sm:p-8">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Learner detail</p>
                <h1 class="mt-2 font-display text-3xl font-bold t-ink">{{ report.user.name }}</h1>
                <p class="mt-1 text-sm t-muted">{{ report.user.email }} · {{ report.user.role }}</p>
                <p class="mt-4 max-w-3xl text-sm leading-6 t-muted">Aktivitas Course saat ini dan riwayat Training legacy ditampilkan sebagai sumber evidence yang terpisah. Learning Gain hanya berasal dari assessment Course yang authoritative.</p>
            </header>

            <section aria-labelledby="course-learning-heading">
                <div class="mb-4"><p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Current / Canonical</p><h2 id="course-learning-heading" class="mt-1 font-display text-2xl font-semibold t-ink">Course Learning</h2></div>
                <div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <article class="card p-5"><p class="text-xs t-muted">Total siklus</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ report.course_learning.summary.total_assignments }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Selesai</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ report.course_learning.summary.completed }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Perlu perhatian</p><p class="mt-2 text-right font-display text-3xl font-semibold" style="color: var(--warn)">{{ report.course_learning.summary.needs_attention }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Rata-rata Pretest</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ metric(report.course_learning.summary.average_pretest) }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Rata-rata Learning Gain</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ metric(report.course_learning.summary.average_learning_gain) }}</p></article>
                </div>
                <div class="card overflow-hidden">
                    <div class="border-b b-line px-5 py-4"><h3 class="font-display text-lg font-semibold t-ink">Siklus Course</h3><p class="mt-1 text-sm t-muted">Pretest, Best Posttest, gain, dan percobaan berasal dari assignment yang sama.</p></div>
                    <div v-if="report.course_learning.assignments.length" class="overflow-x-auto">
                        <table class="w-full min-w-[900px] text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Course / versi</th><th class="px-3 py-3">Status</th><th class="px-3 py-3 text-right">Pretest</th><th class="px-3 py-3 text-right">Best Posttest</th><th class="px-3 py-3 text-right">Learning Gain</th><th class="px-3 py-3 text-right">Percobaan</th><th class="px-5 py-3">Selesai</th></tr></thead>
                            <tbody><tr v-for="assignment in report.course_learning.assignments" :key="assignment.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ assignment.course }} <span class="text-xs t-muted">v{{ assignment.course_version }}</span></td><td class="px-3 py-4"><span class="badge" :class="statusClass(assignment.status)">{{ statusLabels[assignment.status] ?? assignment.status }}</span></td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.baseline_pretest_score) }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.best_posttest_score) }}</td><td class="px-3 py-4 text-right font-semibold tabular-nums t-ink">{{ metric(assignment.learning_gain) }}</td><td class="px-3 py-4 text-right tabular-nums t-muted">{{ assignment.posttest_attempts_used }} digunakan · {{ assignment.posttest_attempts_remaining }} tersisa</td><td class="px-5 py-4 t-muted">{{ date(assignment.completed_at) }}</td></tr></tbody></table>
                    </div>
                    <EmptyState v-else title="Belum ada Course" message="Aktivitas Course learner akan muncul di bagian authoritative ini." />
                </div>
            </section>

            <section aria-labelledby="legacy-learning-heading">
                <div class="mb-4"><p class="text-xs font-semibold uppercase tracking-[0.14em] t-muted">Compatibility / Historical</p><h2 id="legacy-learning-heading" class="mt-1 font-display text-2xl font-semibold t-ink">Legacy Training History</h2><p class="mt-1 text-sm t-muted">{{ report.legacy_training.summary.evidence_note }}</p></div>
                <div class="card overflow-hidden">
                    <div v-if="report.legacy_training.assignments.length" class="overflow-x-auto"><table class="w-full min-w-[680px] text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Modul legacy</th><th class="px-3 py-3">Status</th><th class="px-3 py-3 text-right">Skor historis</th><th class="px-5 py-3">Selesai</th></tr></thead><tbody><tr v-for="assignment in report.legacy_training.assignments" :key="assignment.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ assignment.module }}</td><td class="px-3 py-4"><span class="badge" :class="statusClass(assignment.status)">{{ statusLabels[assignment.status] ?? assignment.status }}</span></td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.historical_score) }}</td><td class="px-5 py-4 t-muted">{{ date(assignment.completed_at) }}</td></tr></tbody></table></div>
                    <EmptyState v-else title="Tidak ada riwayat legacy" message="Learner ini tidak memiliki evidence Training legacy." />
                </div>
            </section>

            <section class="card overflow-hidden" aria-labelledby="phishing-history-heading">
                <div class="border-b b-line px-5 py-4"><h2 id="phishing-history-heading" class="font-display text-lg font-semibold t-ink">Riwayat simulasi phishing</h2><p class="mt-1 text-sm t-muted">Tetap terpisah dari metrik Learning Gain.</p></div>
                <div v-if="report.phishing_history.length" class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Kampanye</th><th class="px-3 py-3">Status</th><th class="px-5 py-3">Waktu klik</th></tr></thead><tbody><tr v-for="target in report.phishing_history" :key="target.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ target.campaign_title }}</td><td class="px-3 py-4"><span class="badge" :class="target.clicked_at ? 'badge-warn' : 'badge-ok'">{{ target.clicked_at ? 'Diklik' : 'Tidak diklik' }}</span></td><td class="px-5 py-4 t-muted">{{ date(target.clicked_at) }}</td></tr></tbody></table></div>
                <EmptyState v-else title="Belum ada simulasi" message="Riwayat akan muncul setelah learner menerima simulasi phishing." />
            </section>
        </main>
    </AppLayout>
</template>
