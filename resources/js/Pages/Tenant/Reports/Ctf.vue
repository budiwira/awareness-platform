<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({
    analytics: { type: Object, required: true },
});

const loading = ref(false);
const loadError = ref('');
const stopStart = router.on('start', () => {
    loading.value = true;
    loadError.value = '';
});
const stopFinish = router.on('finish', (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) {
        loadError.value = 'CTF Analytics belum berhasil dimuat ulang.';
    }
});

onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const formatNumber = (value) => Number(value).toLocaleString('id-ID');
const formatPercent = (value) => value === null
    ? 'N/A'
    : `${Number(value).toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`;
const formatAverage = (value) => value === null
    ? 'N/A'
    : Number(value).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 2 });

const evidence = computed(() => props.analytics.average_attempts_to_solve);
const solvedRecords = computed(() => props.analytics.historical_totals.challenges_solved);
const categories = computed(() => props.analytics.category_performance ?? []);
const hardestChallenges = computed(() => props.analytics.hardest_challenges ?? []);
const categoryCoverage = computed(() => props.analytics.category_evidence_coverage ?? {});
const hardestEvidence = computed(() => props.analytics.hardest_evidence ?? {});
const hasPartialCoverage = computed(() => (
    evidence.value.results_missing_attempt_evidence > 0
    || evidence.value.results_missing_version_provenance > 0
));
const stateMessage = computed(() => {
    if (props.analytics.current_cohort.eligible_learners === 0) {
        return 'Tidak ada learner yang saat ini memenuhi syarat untuk CTF. Tingkat partisipasi ditampilkan sebagai N/A.';
    }
    if (solvedRecords.value === 0) {
        return 'Belum ada hasil challenge historis untuk organisasi ini.';
    }
    if (props.analytics.solve_rate.attempted_pairs === 0) {
        return 'Hasil historis tersedia, tetapi belum memiliki evidence Attempt yang dapat digunakan untuk menghitung performa.';
    }
    if (hasPartialCoverage.value) {
        return 'Sebagian hasil historis belum memiliki evidence Attempt lengkap. Metrik hanya dihitung dari evidence yang dapat diverifikasi.';
    }
    return 'Seluruh hasil challenge memiliki evidence Attempt yang dapat diverifikasi.';
});

const refresh = () => router.reload({ only: ['analytics'] });
const formatCategory = (value) => String(value)
    .replace(/[-_]+/g, ' ')
    .replace(/\b\w/g, character => character.toUpperCase());
</script>

<template>
    <Head title="CTF Analytics" />
    <AppLayout title="CTF Analytics">
        <div class="fade-in mx-auto max-w-6xl space-y-6" aria-labelledby="ctf-analytics-title">
            <section class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="ctf-analytics-title">
                <p class="text-xs font-bold uppercase tracking-[0.18em] t-on-hero-muted">Laporan Tenant</p>
                <h1 id="ctf-analytics-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">CTF Analytics</h1>
                <p class="mt-3 max-w-2xl text-sm leading-6 t-on-hero-muted">Kinerja Security Lab di seluruh organisasi berdasarkan evidence server yang tersedia.</p>
            </section>

            <div class="flex">
                <Link :href="route('tenant.reports')" class="inline-flex min-h-11 items-center gap-2 rounded-xl px-3 text-sm font-semibold t-brand transition-colors duration-150 hover:bg-surface2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                    Kembali ke Laporan Tenant
                </Link>
            </div>

            <div v-if="loadError" class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <p class="text-sm t-ink">{{ loadError }}</p>
                <button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="refresh">Coba lagi</button>
            </div>

            <div v-if="loading" class="space-y-5" role="status" aria-live="polite" aria-label="Memuat CTF Analytics">
                <div v-for="section in 5" :key="section" class="card p-6">
                    <div class="skeleton h-6 w-48" />
                    <div class="mt-5 grid gap-4 sm:grid-cols-3"><div v-for="item in 3" :key="item" class="skeleton h-24" /></div>
                </div>
            </div>

            <template v-else>
                <section class="card p-6 sm:p-8" aria-labelledby="participation-title">
                    <div class="mb-5">
                        <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Cohort saat ini</p>
                        <h2 id="participation-title" class="mt-1 font-display text-2xl t-ink">Partisipasi CTF Saat Ini</h2>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Learner Memenuhi Syarat</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ formatNumber(analytics.current_cohort.eligible_learners) }}</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Peserta</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ formatNumber(analytics.current_cohort.participants) }}</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Tingkat Partisipasi</p><p class="mt-2 text-right font-display text-3xl t-brand">{{ formatPercent(analytics.current_cohort.participation_rate) }}</p></div>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="historical-title">
                    <div class="mb-5">
                        <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Evidence sepanjang waktu</p>
                        <h2 id="historical-title" class="mt-1 font-display text-2xl t-ink">Aktivitas Historis</h2>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Learner Menyelesaikan</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ formatNumber(analytics.historical_totals.learners_solved) }}</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Challenge Diselesaikan</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ formatNumber(analytics.historical_totals.challenges_solved) }}</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Poin Kompetitif Diberikan</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ formatNumber(analytics.historical_totals.competitive_points_awarded) }}</p></div>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="performance-title">
                    <div class="mb-5">
                        <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Kualitas evidence</p>
                        <h2 id="performance-title" class="mt-1 font-display text-2xl t-ink">Evidence Performa</h2>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Tingkat Penyelesaian</p><p class="mt-2 text-right font-display text-3xl t-brand">{{ formatPercent(analytics.solve_rate.rate) }}</p><p class="mt-2 text-xs leading-5 t-ink">{{ analytics.solve_rate.solved_attempted_pairs }} dari {{ analytics.solve_rate.attempted_pairs }} pasangan learner-challenge.</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Rata-rata Percobaan hingga Selesai</p><p class="mt-2 text-right font-display text-3xl t-brand">{{ formatAverage(analytics.average_attempts_to_solve.value) }}</p><p class="mt-2 text-xs leading-5 t-ink">Hanya evidence pada versi Result yang tepat.</p></div>
                        <div class="rounded-2xl p-5" style="background: var(--surface-2)"><p class="text-sm font-medium t-ink">Cakupan Evidence Attempt</p><p class="mt-2 text-right font-display text-3xl t-ink">{{ evidence.results_included }} / {{ solvedRecords }}</p><p class="mt-2 text-xs leading-5 t-ink">hasil selesai memiliki evidence Attempt lengkap.</p></div>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="category-performance-title">
                    <div class="mb-5">
                        <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Provenance versi historis</p>
                        <h2 id="category-performance-title" class="mt-1 font-display text-2xl t-ink">Performa per Kategori</h2>
                        <p class="mt-2 max-w-3xl text-sm leading-6 t-muted">Setiap Attempt dan Result tetap terikat pada kategori Version saat evidence dibuat.</p>
                    </div>

                    <EmptyState v-if="categories.length === 0" title="Belum ada evidence kategori" message="Performa kategori akan tersedia setelah ada Attempt atau Result dengan provenance Version yang valid." />
                    <div v-else class="grid gap-4 lg:grid-cols-2">
                        <article v-for="category in categories" :key="category.category" class="rounded-2xl p-5" style="background: var(--surface-2)">
                            <h3 class="font-display text-xl t-ink">{{ formatCategory(category.category) }}</h3>
                            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                                <div><dt class="font-medium t-ink">Solve Rate</dt><dd class="mt-1 text-right text-lg font-semibold t-brand">{{ formatPercent(category.solve_rate) }}</dd></div>
                                <div><dt class="font-medium t-ink">Rata-rata Percobaan</dt><dd class="mt-1 text-right text-lg font-semibold t-brand">{{ formatAverage(category.average_attempts_to_solve) }}</dd></div>
                                <div><dt class="font-medium t-ink">Learner Mencoba</dt><dd class="mt-1 text-right text-lg font-semibold t-ink">{{ formatNumber(category.unique_attempted_learners) }}</dd></div>
                                <div><dt class="font-medium t-ink">Pasangan Learner-Version</dt><dd class="mt-1 text-right text-lg font-semibold t-ink">{{ formatNumber(category.attempted_learner_versions) }}</dd></div>
                            </dl>
                            <p class="mt-4 text-sm leading-6 t-ink">{{ category.solved_attempted_pairs }} dari {{ category.attempted_learner_versions }} pasangan learner-Version terselesaikan.</p>
                            <p class="mt-1 text-sm leading-6 t-ink">Cakupan average: {{ category.attempt_evidence_coverage.results_included }} / {{ category.attempt_evidence_coverage.results_total }} Result.</p>
                            <p v-if="category.attempt_evidence_coverage.results_missing_attempt_evidence > 0" class="mt-1 text-sm leading-6 t-ink">{{ category.attempt_evidence_coverage.results_missing_attempt_evidence }} Result belum memiliki evidence Attempt yang cocok.</p>
                        </article>
                    </div>
                    <p v-if="categoryCoverage.results_missing_version_provenance > 0" class="mt-5 rounded-xl px-4 py-3 text-sm leading-6 t-ink" style="background: var(--surface-2)">{{ categoryCoverage.results_missing_version_provenance }} Result historis tanpa provenance Version tidak dialokasikan ke kategori mana pun.</p>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="hardest-challenges-title">
                    <div class="mb-5">
                        <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Minimum 5 learner mencoba</p>
                        <h2 id="hardest-challenges-title" class="mt-1 font-display text-2xl t-ink">Challenge Tersulit</h2>
                        <p class="mt-2 max-w-3xl text-sm leading-6 t-muted">Urutan menggunakan solve rate, rata-rata percobaan, jumlah peserta, lalu identitas Challenge yang stabil—tanpa skor tersembunyi.</p>
                    </div>

                    <EmptyState v-if="hardestChallenges.length === 0" title="Belum cukup data" message="Belum cukup data untuk menentukan challenge tersulit. Setiap challenge memerlukan sedikitnya 5 learner yang mencoba." />
                    <ol v-else class="space-y-3">
                        <li v-for="(challenge, index) in hardestChallenges" :key="challenge.challenge_id" class="grid gap-4 rounded-2xl p-5 sm:grid-cols-[minmax(0,1fr)_repeat(3,minmax(6rem,auto))] sm:items-center" style="background: var(--surface-2)">
                            <div class="min-w-0">
                                <p class="text-xs font-bold uppercase tracking-[0.14em] t-ink">Urutan {{ index + 1 }}</p>
                                <h3 class="mt-1 font-display text-lg t-ink">{{ challenge.title }}</h3>
                            </div>
                            <dl class="contents">
                                <div><dt class="text-sm font-medium t-ink">Solve Rate</dt><dd class="mt-1 text-right font-semibold t-brand">{{ formatPercent(challenge.solve_rate) }}</dd></div>
                                <div><dt class="text-sm font-medium t-ink">Rata-rata</dt><dd class="mt-1 text-right font-semibold t-ink">{{ formatAverage(challenge.average_attempts_to_solve) }}</dd></div>
                                <div><dt class="text-sm font-medium t-ink">Peserta</dt><dd class="mt-1 text-right font-semibold t-ink">{{ formatNumber(challenge.unique_attempted_learners) }}</dd></div>
                            </dl>
                        </li>
                    </ol>
                    <p v-if="hardestEvidence.insufficient_sample_count > 0" class="mt-5 text-sm leading-6 t-muted">{{ hardestEvidence.insufficient_sample_count }} challenge lain berstatus “Sampel belum mencukupi” dan tidak dimasukkan ke peringkat.</p>
                </section>

                <aside class="card flex items-start gap-3 p-5" aria-label="Catatan kualitas evidence CTF">
                    <svg class="mt-0.5 h-5 w-5 shrink-0 t-brand" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.6 2.5 17.1A2 2 0 0 0 4.2 20h15.6a2 2 0 0 0 1.7-2.9L13.7 3.6a2 2 0 0 0-3.4 0Z" /></svg>
                    <div>
                        <p class="text-sm font-semibold t-ink">Transparansi evidence</p>
                        <p class="mt-1 text-sm leading-6 t-muted">{{ stateMessage }}</p>
                        <p v-if="hasPartialCoverage || analytics.solve_rate.legacy_result_without_attempt_evidence > 0" class="mt-2 text-sm leading-6 t-muted">Sebagian hasil CTF historis mendahului pelacakan Attempt terperinci. Metrik yang tidak tersedia ditampilkan sebagai N/A, bukan nol.</p>
                    </div>
                </aside>
            </template>
        </div>
    </AppLayout>
</template>
