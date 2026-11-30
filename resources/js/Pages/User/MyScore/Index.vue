<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import ScoreRing from '@/Components/ScoreRing.vue';

defineProps({ score: Object, stats: Object, assignments: Array, attempts: Array, learning: Object });

const statusLabels = { assigned: 'Ditugaskan', in_progress: 'Sedang berjalan', needs_attention: 'Perlu perhatian', completed: 'Selesai', cancelled: 'Dibatalkan' };
const metric = value => value === null || value === undefined ? '—' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });
const date = value => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
const progressBarColor = value => value >= 70 ? 'var(--brand)' : value >= 40 ? 'var(--warn)' : 'var(--danger)';
const componentDisplay = item => item.locked ? 'Tidak tersedia' : item.evaluated ? item.score : 'Belum Dinilai';
</script>

<template>
    <Head title="Progres Pembelajaran" />
    <AppLayout title="Progres Pembelajaran">
        <main class="fade-in space-y-8">
            <header class="card p-6 sm:p-8">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Current Course Learning</p>
                <h1 class="mt-2 font-display text-3xl font-bold t-ink">Evidence pembelajaran Anda</h1>
                <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Pretest, Best Posttest, dan Learning Gain dihitung per siklus Course. Riwayat Training lama dan Awareness Score multi-aktivitas tetap tersedia sebagai konteks terpisah.</p>
            </header>

            <section aria-labelledby="current-course-heading">
                <div class="mb-4"><h2 id="current-course-heading" class="font-display text-2xl font-semibold t-ink">Learning / Progress</h2><p class="mt-1 text-sm t-muted">Aktivitas Course authoritative saat ini.</p></div>
                <div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <article class="card p-5"><p class="text-xs t-muted">Course</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ learning.course.summary.total_assignments }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Selesai</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ learning.course.summary.completed }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Perlu perhatian</p><p class="mt-2 text-right font-display text-3xl font-semibold" style="color: var(--warn)">{{ learning.course.summary.needs_attention }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Rata-rata Best Posttest</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ metric(learning.course.summary.average_best_posttest) }}</p></article>
                    <article class="card p-5"><p class="text-xs t-muted">Rata-rata Learning Gain</p><p class="mt-2 text-right font-display text-3xl font-semibold t-ink">{{ metric(learning.course.summary.average_learning_gain) }}</p></article>
                </div>
                <div class="card overflow-hidden">
                    <div v-if="learning.course.assignments.length" class="overflow-x-auto"><table class="w-full min-w-[850px] text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Course</th><th class="px-3 py-3">Status</th><th class="px-3 py-3 text-right">Pretest</th><th class="px-3 py-3 text-right">Best Posttest</th><th class="px-3 py-3 text-right">Learning Gain</th><th class="px-5 py-3 text-right">Percobaan</th></tr></thead><tbody><tr v-for="assignment in learning.course.assignments" :key="assignment.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ assignment.course }} <span class="text-xs t-muted">v{{ assignment.course_version }}</span></td><td class="px-3 py-4 t-muted">{{ statusLabels[assignment.status] ?? assignment.status }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.baseline_pretest_score) }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.best_posttest_score) }}</td><td class="px-3 py-4 text-right font-semibold tabular-nums t-ink">{{ metric(assignment.learning_gain) }}</td><td class="px-5 py-4 text-right tabular-nums t-muted">{{ assignment.posttest_attempts_used }} digunakan · {{ assignment.posttest_attempts_remaining }} tersisa</td></tr></tbody></table></div>
                    <EmptyState v-else title="Belum ada aktivitas Course" message="Course yang ditugaskan akan muncul di sini." />
                </div>
            </section>

            <section class="grid gap-6 lg:grid-cols-[minmax(18rem,0.75fr)_minmax(0,1.5fr)]" aria-labelledby="awareness-context-heading">
                <article class="card p-6">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] t-muted">Legacy multi-activity context</p>
                    <h2 id="awareness-context-heading" class="mt-1 font-display text-xl font-semibold t-ink">Awareness Score</h2>
                    <div v-if="score.assessed" class="mt-5 flex justify-center"><ScoreRing :value="score.overall" /></div>
                    <div v-else class="mt-5 rounded-2xl bg-surface2 p-5 text-center" role="status">
                        <p class="font-display text-2xl font-semibold t-ink">Belum Dinilai</p>
                        <p class="mt-2 text-sm leading-6 t-muted">Selesaikan aktivitas evaluatif yang tersedia untuk membentuk Awareness Score.</p>
                    </div>
                    <p class="mt-4 text-sm leading-6 t-muted">Skor ini memakai metodologi multi-aktivitas historis. Nilainya tidak digabungkan dengan Course Learning Gain.</p>
                </article>
                <article class="card p-6">
                    <h3 class="font-display text-lg font-semibold t-ink">Komponen Awareness Score</h3>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><div v-for="item in score.breakdown" :key="item.key" class="rounded-xl bg-surface2 p-4"><div class="flex items-center justify-between gap-3"><span class="text-xs t-muted">{{ item.label }}</span><strong class="text-right text-sm tabular-nums t-ink">{{ componentDisplay(item) }}</strong></div><div class="mt-3 h-1.5 overflow-hidden rounded-full" style="background: var(--line)"><div class="h-full rounded-full transition-[width] duration-150 motion-reduce:transition-none" :style="{ width: `${item.evaluated ? item.score : 0}%`, background: item.evaluated ? progressBarColor(item.score) : 'var(--line)' }"></div></div><p v-if="item.note" class="mt-2 text-xs t-muted">{{ item.note }}</p></div></div>
                </article>
            </section>

            <section aria-labelledby="legacy-history-heading">
                <div class="mb-4"><p class="text-xs font-semibold uppercase tracking-[0.14em] t-muted">Historical Training</p><h2 id="legacy-history-heading" class="mt-1 font-display text-2xl font-semibold t-ink">Riwayat Training legacy</h2><p class="mt-1 text-sm t-muted">Skor berikut adalah hasil historis, bukan Learning Gain Course.</p></div>
                <div class="card overflow-hidden">
                    <div v-if="learning.legacy.assignments.length" class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Modul</th><th class="px-3 py-3">Status</th><th class="px-3 py-3 text-right">Skor historis</th><th class="px-5 py-3">Selesai</th></tr></thead><tbody><tr v-for="assignment in learning.legacy.assignments" :key="assignment.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ assignment.module }}</td><td class="px-3 py-4 t-muted">{{ statusLabels[assignment.status] ?? assignment.status }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(assignment.historical_score) }}</td><td class="px-5 py-4 t-muted">{{ date(assignment.completed_at) }}</td></tr></tbody></table></div>
                    <EmptyState v-else title="Tidak ada riwayat legacy" message="Anda tidak memiliki evidence Training legacy." />
                </div>
                <div class="card mt-5 overflow-hidden"><div class="border-b b-line px-5 py-4"><h3 class="font-display text-lg font-semibold t-ink">Percobaan Quiz legacy</h3></div><div v-if="learning.legacy.attempts.length" class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Quiz</th><th class="px-3 py-3 text-right">Skor</th><th class="px-3 py-3">Status</th><th class="px-5 py-3">Aksi</th></tr></thead><tbody><tr v-for="attempt in learning.legacy.attempts" :key="attempt.id" class="border-b b-line last:border-0"><td class="px-5 py-4 font-medium t-ink">{{ attempt.quiz_title }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(attempt.score) }}</td><td class="px-3 py-4 t-muted">{{ attempt.passed ? 'Lulus' : 'Belum lulus' }}</td><td class="px-5 py-4"><Link v-if="attempt.review_allowed" :href="route('user.training.quiz.review', attempt.id)" class="inline-flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Review</Link><span v-else class="t-muted">—</span></td></tr></tbody></table></div><EmptyState v-else title="Belum ada percobaan legacy" message="Percobaan Quiz lama akan tampil di sini." /></div>
            </section>
        </main>
    </AppLayout>
</template>
