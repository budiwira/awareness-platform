<script setup>
import { onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({
    entries: { type: Array, required: true },
    own: { type: Object, default: null },
    totalParticipants: { type: Number, required: true },
    optedOut: { type: Boolean, required: true },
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
        loadError.value = 'Leaderboard belum berhasil dimuat ulang.';
    }
});

onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const formatDate = (value) => new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
}).format(new Date(value));

const refresh = () => router.reload({ only: ['entries', 'own', 'totalParticipants', 'optedOut'] });
</script>

<template>
    <Head title="Security Lab Leaderboard" />
    <AppLayout title="Security Lab Leaderboard">
        <div class="fade-in mx-auto max-w-5xl space-y-6" aria-labelledby="ctf-leaderboard-title">
            <section class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="ctf-leaderboard-title">
                <p class="text-xs font-bold uppercase tracking-[0.18em] t-on-hero-muted">Kompetisi Security Lab</p>
                <h1 id="ctf-leaderboard-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">Security Lab Leaderboard</h1>
                <p class="mt-3 max-w-2xl text-sm leading-6 t-on-hero-muted">Bandingkan progres Security Lab Anda dengan learner lain di organisasi.</p>
            </section>

            <div v-if="loadError" class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <p class="text-sm t-ink">{{ loadError }}</p>
                <button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="refresh">Coba lagi</button>
            </div>

            <div v-if="loading" class="space-y-4" role="status" aria-live="polite" aria-label="Memuat Security Lab Leaderboard">
                <div class="card p-6"><div class="skeleton h-5 w-36" /><div class="skeleton mt-5 h-16 w-56" /></div>
                <div class="card space-y-3 p-6"><div v-for="item in 5" :key="item" class="skeleton h-16" /></div>
            </div>

            <template v-else>
                <section class="card p-6 sm:p-8" aria-labelledby="your-rank-title">
                    <p id="your-rank-title" class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Posisi CTF Anda</p>

                    <div v-if="optedOut" class="mt-5 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <h2 class="font-display text-2xl t-ink">Privasi leaderboard aktif</h2>
                            <p class="mt-2 text-sm leading-6 t-muted">Anda disembunyikan dari leaderboard kompetitif yang dilihat learner lain. Hasil privat dan pelaporan Tenant Admin tetap tersedia bagi pihak berwenang.</p>
                        </div>
                        <Link :href="route('profile.edit')" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Kelola preferensi profil</Link>
                    </div>

                    <div v-else-if="own" class="mt-5 grid gap-5 sm:grid-cols-3">
                        <div><p class="font-display text-5xl t-brand" :aria-label="`Peringkat ${own.rank}`">#{{ own.rank }}</p><p class="mt-2 text-sm t-muted">Peringkat</p></div>
                        <div class="sm:text-right"><p class="font-display text-3xl t-ink">{{ own.total_points.toLocaleString('id-ID') }} poin</p><p class="mt-2 text-sm t-muted">Poin kompetitif</p></div>
                        <div class="sm:text-right"><p class="font-display text-3xl t-ink">{{ own.challenges_solved }}</p><p class="mt-2 text-sm t-muted">Challenge selesai</p></div>
                    </div>

                    <div v-else class="mt-5 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <h2 class="font-display text-2xl t-ink">Belum berperingkat</h2>
                            <p class="mt-2 text-sm t-muted"><strong class="t-ink">0 poin</strong> · 0 challenge selesai</p>
                        </div>
                        <Link :href="route('user.ctf.index')" class="btn btn-primary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Mulai Security Lab</Link>
                    </div>
                </section>

                <section class="card overflow-hidden" aria-labelledby="top-20-title">
                    <header class="flex flex-col gap-1 border-b px-5 py-5 sm:flex-row sm:items-end sm:justify-between sm:px-6" style="border-color: var(--line)">
                        <div><h2 id="top-20-title" class="font-display text-2xl t-ink">Top 20</h2><p class="mt-1 text-sm t-muted">{{ totalParticipants }} peserta berperingkat</p></div>
                        <p class="text-xs t-muted">Poin berasal dari hasil challenge saat diselesaikan.</p>
                    </header>

                    <div v-if="entries.length" class="divide-y" style="border-color: var(--line)">
                        <article v-for="entry in entries" :key="entry.user_id" class="grid gap-3 px-5 py-4 transition-colors duration-150 hover:bg-surface2 sm:grid-cols-[4rem_minmax(0,1fr)_7rem_7rem_9rem] sm:items-center sm:px-6" :style="entry.user_id === own?.user_id ? 'background: var(--brand-soft)' : undefined">
                            <div class="flex items-center justify-between sm:block">
                                <span class="text-xs font-semibold uppercase tracking-wide t-muted sm:hidden">Peringkat</span>
                                <strong class="font-display text-xl t-ink" :aria-label="`Peringkat ${entry.rank}`">#{{ entry.rank }}</strong>
                            </div>
                            <div class="min-w-0"><p class="truncate font-semibold t-ink">{{ entry.display_name }}</p><p v-if="entry.user_id === own?.user_id" class="mt-1 text-xs font-semibold t-brand">Anda</p></div>
                            <div class="flex items-center justify-between sm:block sm:text-right"><span class="text-xs t-muted sm:hidden">Poin</span><strong class="tabular-nums t-ink">{{ entry.total_points.toLocaleString('id-ID') }}</strong></div>
                            <div class="flex items-center justify-between sm:block sm:text-right"><span class="text-xs t-muted sm:hidden">Selesai</span><span class="tabular-nums t-ink">{{ entry.challenges_solved }}</span></div>
                            <div class="flex items-center justify-between sm:block sm:text-right"><span class="text-xs t-muted sm:hidden">Terakhir selesai</span><time class="text-sm t-muted" :datetime="entry.last_solved_at">{{ formatDate(entry.last_solved_at) }}</time></div>
                        </article>
                    </div>

                    <EmptyState v-else title="Belum ada peserta" message="Belum ada learner yang menyelesaikan challenge dan memilih untuk berpartisipasi.">
                        <template #action><Link :href="route('user.ctf.index')" class="btn btn-primary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Mulai Security Lab</Link></template>
                    </EmptyState>
                </section>

                <aside class="card flex items-start gap-3 p-5" aria-label="Catatan privasi leaderboard">
                    <svg class="mt-0.5 h-5 w-5 shrink-0 t-brand" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z" /><path stroke-linecap="round" stroke-linejoin="round" d="m9 12 2 2 4-4" /></svg>
                    <p class="text-sm leading-6 t-muted">Leaderboard kompetitif hanya menampilkan learner yang memilih untuk tampil. Preferensi ini tidak menyembunyikan hasil privat atau pelaporan administratif yang berwenang.</p>
                </aside>
            </template>
        </div>
    </AppLayout>
</template>
