<script setup>
import { onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import EmptyState from '@/Components/EmptyState.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    history: { type: Object, default: () => ({ data: [] }) },
    error: { type: String, default: null },
});

const isLoading = ref(false);
const stopStart = router.on('start', () => { isLoading.value = true; });
const stopFinish = router.on('finish', () => { isLoading.value = false; });

onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const formatDate = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value))
    : 'Tidak tersedia';

const badgeClass = variant => ({
    completed: 'badge-ok',
    warning: 'badge-warn',
    active: 'status-active',
    info: 'status-ready',
    neutral: 'status-archived',
}[variant] ?? 'status-archived');

const retry = () => router.reload({ only: ['history', 'error'] });
</script>

<template>
    <Head title="Learning History" />

    <AppLayout title="Learning History">
        <div class="history-page mx-auto max-w-5xl space-y-7 fade-in" data-testid="learning-history-page">
            <header class="history-hero" aria-labelledby="history-title">
                <div class="history-hero__icon" aria-hidden="true">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12a9 9 0 1 0 9-9 9.8 9.8 0 0 0-6.4 2.5L3 8" /><path stroke-linecap="round" stroke-linejoin="round" d="M3 3v5h5M12 7v5l3 2" /></svg>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color:var(--brand-contrast)">Progres</p>
                    <h1 id="history-title" class="mt-1 font-display text-3xl font-bold t-ink sm:text-4xl">Learning History</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 t-muted sm:text-base">Pantau pembelajaran yang sedang berjalan serta bukti Course yang telah selesai. Setiap siklus penugasan tetap dicatat secara terpisah.</p>
                </div>
            </header>

            <section v-if="isLoading" class="space-y-4" role="status" aria-live="polite" aria-label="Memuat Learning History" data-testid="history-loading">
                <div v-for="item in 5" :key="item" class="card grid gap-4 p-5 sm:grid-cols-[minmax(0,1fr)_12rem] sm:p-6">
                    <div class="space-y-3"><div class="skeleton h-5 w-28" /><div class="skeleton h-6 w-4/5" /><div class="skeleton h-4 w-full" /></div>
                    <div class="space-y-3"><div class="skeleton h-4 w-full" /><div class="skeleton h-11 w-full" /></div>
                </div>
                <span class="sr-only">Learning History sedang dimuat.</span>
            </section>

            <section v-else-if="error" class="card flex flex-col items-start gap-4 p-6" role="alert" aria-labelledby="history-error-title">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl badge-warn" aria-hidden="true">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                </div>
                <div>
                    <h2 id="history-error-title" class="font-display text-xl font-semibold t-ink">Learning History belum dapat dimuat</h2>
                    <p class="mt-1 text-sm leading-6 t-muted">{{ error }}</p>
                </div>
                <button type="button" class="btn btn-primary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" @click="retry">Coba lagi</button>
            </section>

            <template v-else-if="history.data.length">
                <ol class="history-list" aria-label="Riwayat pembelajaran">
                    <li v-for="(entry, index) in history.data" :key="`${entry.course_title}-${entry.assigned_at}-${index}`" class="history-item">
                        <span class="history-marker" aria-hidden="true" />
                        <article class="history-card card p-5 sm:p-6">
                            <div class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-xs font-bold uppercase tracking-[0.12em]" style="color:var(--brand-contrast)">{{ entry.kind_label }}</span>
                                        <span class="badge" :class="badgeClass(entry.badge_variant)">{{ entry.status_label }}</span>
                                    </div>
                                    <h2 class="mt-3 font-display text-xl font-bold leading-snug t-ink">{{ entry.course_title }}</h2>
                                    <p v-if="entry.course_version" class="mt-1 text-sm t-muted">Course {{ entry.course_version }}</p>
                                    <p class="mt-3 max-w-2xl text-sm leading-6 t-muted">{{ entry.status_description }}</p>
                                    <div v-if="entry.continue_url" class="mt-4 max-w-xl" data-testid="history-progress">
                                        <div class="mb-2 flex items-center justify-between gap-4 text-sm">
                                            <span class="font-semibold t-ink">Progres pembelajaran</span>
                                            <span class="font-semibold tabular-nums t-ink">{{ entry.progress.percentage }}%</span>
                                        </div>
                                        <div class="history-progress" role="progressbar" :aria-label="`Progres ${entry.course_title}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="entry.progress.percentage">
                                            <span :style="{ width: `${entry.progress.percentage}%` }" />
                                        </div>
                                        <p class="mt-2 text-xs t-muted">{{ entry.progress.completed_required }} dari {{ entry.progress.required_total }} materi wajib selesai</p>
                                    </div>
                                </div>

                                <Link v-if="entry.continue_url" :href="entry.continue_url" class="btn btn-primary min-h-[44px] self-start" :aria-label="`Lanjutkan ${entry.course_title}`">
                                    Lanjutkan Course
                                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                </Link>
                                <Link v-else-if="entry.certificate_url" :href="entry.certificate_url" class="btn btn-secondary min-h-[44px] self-start focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" :aria-label="`Lihat sertifikat ${entry.course_title}`">
                                    Lihat sertifikat
                                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                </Link>
                            </div>

                            <dl class="mt-5 grid gap-3 border-t pt-4 sm:grid-cols-3" style="border-color:var(--line)">
                                <div class="history-date">
                                    <dt>Ditugaskan</dt>
                                    <dd><time :datetime="entry.assigned_at">{{ formatDate(entry.assigned_at) }}</time></dd>
                                </div>
                                <div v-if="entry.completed_at" class="history-date">
                                    <dt>Diselesaikan</dt>
                                    <dd><time :datetime="entry.completed_at">{{ formatDate(entry.completed_at) }}</time></dd>
                                </div>
                                <div v-if="entry.cancelled_at" class="history-date">
                                    <dt>Dibatalkan</dt>
                                    <dd><time :datetime="entry.cancelled_at">{{ formatDate(entry.cancelled_at) }}</time></dd>
                                </div>
                            </dl>
                        </article>
                    </li>
                </ol>

                <nav v-if="history.last_page > 1" class="pagination-card" aria-label="Paginasi Learning History">
                    <Link v-if="history.prev_page_url" :href="history.prev_page_url" preserve-scroll class="pagination-link" rel="prev">Sebelumnya</Link>
                    <span v-else class="pagination-link is-disabled" aria-disabled="true">Sebelumnya</span>
                    <p class="text-sm tabular-nums t-muted">Halaman {{ history.current_page }} dari {{ history.last_page }}</p>
                    <Link v-if="history.next_page_url" :href="history.next_page_url" preserve-scroll class="pagination-link" rel="next">Berikutnya</Link>
                    <span v-else class="pagination-link is-disabled" aria-disabled="true">Berikutnya</span>
                </nav>
            </template>

            <section v-else class="card" aria-label="Learning History kosong">
                <EmptyState title="Belum ada aktivitas pembelajaran" message="Course yang sedang Anda pelajari atau telah selesai akan muncul di sini.">
                    <template #icon>
                        <svg class="mx-auto mb-3 h-10 w-10" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="var(--brand)" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12a9 9 0 1 0 9-9 9.8 9.8 0 0 0-6.4 2.5L3 8" /><path stroke-linecap="round" stroke-linejoin="round" d="M3 3v5h5M12 7v5l3 2" /></svg>
                    </template>
                </EmptyState>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.history-hero { display:flex; align-items:flex-start; gap:1rem; border:1px solid var(--line); border-radius:var(--r-card); padding:clamp(1.25rem,4vw,2rem); background:linear-gradient(135deg,var(--surface),var(--surface-2)); box-shadow:var(--shadow-sm); }
.history-hero__icon { display:grid; width:3rem; height:3rem; flex:none; place-items:center; border-radius:1rem; background:var(--brand-soft); color:var(--brand-contrast); }
.history-list { position:relative; display:grid; gap:1rem; }.history-list::before { position:absolute; top:1.5rem; bottom:1.5rem; left:.35rem; width:1px; background:var(--line); content:""; }.history-item { position:relative; padding-left:1.5rem; }.history-marker { position:absolute; top:1.7rem; left:0; z-index:1; width:.75rem; height:.75rem; border:2px solid var(--surface); border-radius:999px; background:var(--brand); box-shadow:0 0 0 2px var(--brand-soft); }
.history-card { box-shadow:var(--shadow-sm); transition:border-color 180ms ease,box-shadow 180ms ease,transform 180ms ease; }.history-card:hover { border-color:var(--card-hover); box-shadow:var(--shadow-md); transform:translateY(-2px); }
.history-progress { height:.55rem; overflow:hidden; border-radius:999px; background:var(--track); }.history-progress span { display:block; height:100%; border-radius:inherit; background:var(--brand); transition:width 180ms ease; }
.history-date dt { color:var(--ink); font-size:.75rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; }.history-date dd { margin-top:.3rem; color:var(--ink); font-size:.875rem; font-weight:600; }
.pagination-card { display:flex; align-items:center; justify-content:space-between; gap:.75rem; border:1px solid var(--line); border-radius:1.25rem; padding:.75rem; background:var(--surface); }
.pagination-link { display:inline-flex; min-height:44px; align-items:center; justify-content:center; border-radius:999px; padding:.55rem 1rem; color:var(--ink); font-size:.875rem; font-weight:600; transition:background-color 150ms ease,transform 150ms ease; }.pagination-link:hover { background:var(--surface-2); }.pagination-link:active { transform:translateY(1px); }.pagination-link:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }.pagination-link.is-disabled { color:var(--muted); opacity:.6; }
@media (max-width:480px) { .history-hero { flex-direction:column; }.pagination-card { flex-wrap:wrap; }.pagination-card p { order:-1; width:100%; text-align:center; } }
@media (prefers-reduced-motion:reduce) { .history-card,.history-progress span { transition:none; }.history-card:hover { transform:none; } }
</style>
