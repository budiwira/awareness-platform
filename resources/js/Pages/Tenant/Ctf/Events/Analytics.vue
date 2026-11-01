<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ analytics: { type: Object, required: true } });
const loading = ref(false);
const loadError = ref('');
const stopStart = router.on('start', () => { loading.value = true; loadError.value = ''; });
const stopFinish = router.on('finish', (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) {
        loadError.value = 'Analytics Event belum berhasil dimuat ulang.';
    }
});
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const event = computed(() => props.analytics.event);
const summary = computed(() => props.analytics.summary);
const isTeam = computed(() => event.value.mode === 'team');
const hasActivity = computed(() => summary.value.engaged_unit_count > 0 || summary.value.solve_count > 0);
const statuses = {
    draft: ['Draft', 'badge-neutral'], scheduled: ['Terjadwal', 'chip-brand'], active: ['Aktif', 'badge-success'],
    completed: ['Selesai', 'badge-neutral'], cancelled: ['Cancelled', 'badge-danger'],
};
const number = (value) => Number(value ?? 0).toLocaleString('id-ID');
const percent = (value) => value === null ? '—' : `${Number(value).toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`;
const date = (value) => new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value));
const lastSolve = (value) => value ? date(value) : 'Belum ada';
const refresh = () => router.reload({ only: ['analytics'] });
</script>

<template>
    <Head :title="`Analytics — ${event.title}`" />
    <AppLayout title="Analytics CTF Event">
        <main class="fade-in mx-auto max-w-7xl space-y-6" aria-labelledby="event-analytics-title">
            <header class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8">
                <div class="flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="badge" :class="statuses[event.status][1]">{{ statuses[event.status][0] }}</span>
                            <span class="badge badge-neutral">{{ isTeam ? 'Team' : 'Individual' }}</span>
                        </div>
                        <p class="mt-4 text-xs font-bold uppercase tracking-[0.18em] t-on-hero-muted">Applied-skills Event analytics</p>
                        <h1 id="event-analytics-title" class="mt-2 font-display text-3xl font-bold t-on-hero sm:text-4xl">{{ event.title }}</h1>
                        <p class="mt-3 max-w-3xl text-sm leading-6 t-on-hero-muted">Evidence operasional Event dari roster, Attempt, Solve, dan snapshot kompetitif yang authoritative.</p>
                    </div>
                    <Link :href="route('tenant.ctf.events.show', event.id)" class="btn btn-secondary min-h-11 shrink-0 focus-visible:ring-2 focus-visible:ring-white active:translate-y-px">
                        <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                        Kelola Event
                    </Link>
                </div>
                <dl class="mt-7 grid gap-4 border-t border-white/20 pt-5 sm:grid-cols-2 lg:grid-cols-4">
                    <div><dt class="text-xs font-semibold uppercase tracking-wider t-on-hero-muted">Mulai</dt><dd class="mt-1 font-medium t-on-hero">{{ date(event.starts_at) }}</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wider t-on-hero-muted">Selesai</dt><dd class="mt-1 font-medium t-on-hero">{{ date(event.ends_at) }}</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wider t-on-hero-muted">Unit kompetisi</dt><dd class="mt-1 font-medium t-on-hero">{{ isTeam ? 'Team' : 'Participant' }}</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wider t-on-hero-muted">Poin maksimum / unit</dt><dd class="mt-1 text-right font-semibold tabular-nums t-on-hero">{{ number(summary.total_possible_snapshot_points) }}</dd></div>
                </dl>
            </header>

            <div v-if="loadError" class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <p class="text-sm t-ink">{{ loadError }}</p>
                <button type="button" class="btn btn-secondary min-h-11 focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" @click="refresh">Coba lagi</button>
            </div>
            <div v-if="loading" class="space-y-5" role="status" aria-live="polite" aria-label="Memuat analytics Event">
                <div v-for="section in 5" :key="section" class="card p-6"><div class="skeleton h-6 w-48" /><div class="mt-5 grid gap-4 sm:grid-cols-3"><div v-for="item in 3" :key="item" class="skeleton h-24" /></div></div>
            </div>

            <template v-else>
                <aside class="card flex items-start gap-3 p-5" :class="event.status === 'cancelled' ? 'border-[var(--danger)]' : ''" aria-label="Status aktivitas Event">
                    <svg class="mt-0.5 h-5 w-5 shrink-0 t-brand" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.6 2.5 17.1A2 2 0 0 0 4.2 20h15.6a2 2 0 0 0 1.7-2.9L13.7 3.6a2 2 0 0 0-3.4 0Z" /></svg>
                    <div><p class="text-sm font-semibold t-ink">{{ hasActivity ? 'Evidence tersedia' : 'Belum ada aktivitas' }}</p><p class="mt-1 text-sm leading-6 t-muted">{{ analytics.state_message }}</p></div>
                </aside>

                <section class="card p-6 sm:p-8" aria-labelledby="summary-title">
                    <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Ringkasan Event</p>
                    <h2 id="summary-title" class="mt-1 font-display text-2xl font-semibold t-ink">Cakupan dan aktivitas</h2>
                    <div class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Challenge</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.challenge_count) }}</p></div>
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Participant</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.participant_count) }}</p></div>
                        <div v-if="isTeam" class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Team</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.team_count) }}</p></div>
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Solve authoritative</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.solve_count) }}</p></div>
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Wrong Attempts</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.incorrect_attempt_count) }}</p></div>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="engagement-title">
                    <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Engagement</p>
                    <h2 id="engagement-title" class="mt-1 font-display text-2xl font-semibold t-ink">Unit kompetisi yang terlibat</h2>
                    <div class="mt-5 grid gap-4 sm:grid-cols-3">
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Eligible {{ isTeam ? 'Team' : 'Participant' }}</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.eligible_unit_count) }}</p></div>
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Engaged {{ isTeam ? 'Team' : 'Participant' }}</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-ink">{{ number(summary.engaged_unit_count) }}</p></div>
                        <div class="rounded-2xl p-5 bg-surface2"><p class="text-sm font-medium t-ink">Engagement rate</p><p class="mt-2 text-right font-display text-3xl tabular-nums t-brand">{{ percent(summary.engagement_rate) }}</p></div>
                    </div>
                </section>

                <section class="card overflow-hidden" aria-labelledby="challenge-title">
                    <div class="p-6 sm:p-8"><p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Pinned ChallengeVersion</p><h2 id="challenge-title" class="mt-1 font-display text-2xl font-semibold t-ink">Performa Challenge</h2><p class="mt-2 text-sm leading-6 t-muted">Wrong Attempts adalah Attempt berstatus incorrect; Solve berasal hanya dari evidence Solve authoritative.</p></div>
                    <EmptyState v-if="analytics.challenges.length === 0" title="Belum ada Challenge" message="Tambahkan Challenge pada konfigurasi Event untuk melihat breakdown." />
                    <div v-else class="overflow-x-auto">
                        <table class="min-w-[900px] w-full text-sm"><thead class="bg-surface2"><tr><th scope="col" class="px-5 py-3 text-left">Posisi</th><th scope="col" class="px-5 py-3 text-left">Challenge</th><th scope="col" class="px-5 py-3 text-left">Kategori / Difficulty</th><th scope="col" class="px-5 py-3 text-right">Poin</th><th scope="col" class="px-5 py-3 text-right">Solved / Eligible</th><th scope="col" class="px-5 py-3 text-right">Solve rate</th><th scope="col" class="px-5 py-3 text-right">Wrong Attempts</th><th scope="col" class="px-5 py-3 text-left">Status</th></tr></thead>
                            <tbody class="divide-y b-line"><tr v-for="challenge in analytics.challenges" :key="challenge.event_challenge_id"><td class="px-5 py-4 tabular-nums t-muted">{{ challenge.position }}</td><td class="px-5 py-4 font-semibold t-ink">{{ challenge.title }}</td><td class="px-5 py-4 t-muted">{{ challenge.category }} · {{ challenge.difficulty }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(challenge.points_snapshot) }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ challenge.solved_units }} / {{ challenge.eligible_units }}</td><td class="px-5 py-4 text-right font-semibold tabular-nums t-brand">{{ percent(challenge.solve_rate) }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(challenge.incorrect_attempts) }}</td><td class="px-5 py-4"><span class="badge badge-neutral">{{ challenge.status_label }}</span></td></tr></tbody>
                        </table>
                    </div>
                </section>

                <section class="card p-6 sm:p-8" aria-labelledby="hardest-title">
                    <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Signal deterministik</p><h2 id="hardest-title" class="mt-1 font-display text-2xl font-semibold t-ink">Challenge tersulit</h2>
                    <EmptyState v-if="!analytics.hardest_challenge" title="Belum cukup data" message="Signal tersedia setelah sedikitnya satu Challenge memiliki evidence Attempt atau Solve." />
                    <div v-else class="mt-5 grid gap-4 rounded-2xl p-5 bg-surface2 sm:grid-cols-[minmax(0,1fr)_repeat(2,minmax(7rem,auto))] sm:items-center"><div><p class="font-display text-xl font-semibold t-ink">{{ analytics.hardest_challenge.title }}</p><p class="mt-1 text-sm t-ink">Posisi {{ analytics.hardest_challenge.position }} · {{ analytics.hardest_challenge.category }}</p></div><div><p class="text-sm t-ink">Solve rate</p><p class="mt-1 text-right text-xl font-semibold t-brand">{{ percent(analytics.hardest_challenge.solve_rate) }}</p></div><div><p class="text-sm t-ink">Wrong Attempts</p><p class="mt-1 text-right text-xl font-semibold t-ink">{{ number(analytics.hardest_challenge.incorrect_attempts) }}</p></div></div>
                </section>

                <section class="card overflow-hidden" aria-labelledby="category-title">
                    <div class="p-6 sm:p-8"><p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Pinned category</p><h2 id="category-title" class="mt-1 font-display text-2xl font-semibold t-ink">Performa kategori</h2></div>
                    <EmptyState v-if="analytics.categories.length === 0" title="Belum ada kategori" message="Kategori akan mengikuti metadata versi yang dipin oleh Event." />
                    <div v-else class="overflow-x-auto"><table class="min-w-[680px] w-full text-sm"><thead class="bg-surface2"><tr><th scope="col" class="px-5 py-3 text-left">Kategori</th><th scope="col" class="px-5 py-3 text-right">Challenge</th><th scope="col" class="px-5 py-3 text-right">Peluang solve</th><th scope="col" class="px-5 py-3 text-right">Solve</th><th scope="col" class="px-5 py-3 text-right">Solve rate</th></tr></thead><tbody class="divide-y b-line"><tr v-for="category in analytics.categories" :key="category.category"><td class="px-5 py-4 font-semibold t-ink">{{ category.category }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(category.challenge_count) }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(category.solve_opportunities) }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(category.successful_solves) }}</td><td class="px-5 py-4 text-right font-semibold tabular-nums t-brand">{{ percent(category.solve_rate) }}</td></tr></tbody></table></div>
                </section>

                <section class="card overflow-hidden" aria-labelledby="standings-title">
                    <div class="p-6 sm:p-8"><p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Ringkasan kompetitif</p><h2 id="standings-title" class="mt-1 font-display text-2xl font-semibold t-ink">20 peringkat teratas Event</h2><p class="mt-2 text-sm t-muted">Gunakan halaman pengelolaan Event untuk leaderboard administratif yang dapat dipaginasi.</p></div>
                    <EmptyState v-if="analytics.leaderboard.entries.length === 0" :title="event.status === 'draft' ? 'Standings tersedia setelah Event dijadwalkan' : 'Belum ada unit kompetisi'" message="Zero-score unit akan tetap ditampilkan setelah roster Event tersedia." />
                    <div v-else class="overflow-x-auto" tabindex="0" role="region" aria-label="Tabel ringkasan peringkat Event, dapat digulir secara horizontal"><table class="min-w-[720px] w-full text-sm"><thead class="bg-surface2"><tr><th scope="col" class="px-5 py-3 text-right">Peringkat</th><th scope="col" class="px-5 py-3 text-left">{{ isTeam ? 'Team' : 'Learner' }}</th><th scope="col" class="px-5 py-3 text-right">Poin</th><th scope="col" class="px-5 py-3 text-right">Challenge selesai</th><th scope="col" class="px-5 py-3 text-right">Penyelesaian terakhir</th></tr></thead><tbody class="divide-y b-line"><tr v-for="entry in analytics.leaderboard.entries" :key="entry.participant_id ?? entry.team_id"><td class="px-5 py-4 text-right font-semibold tabular-nums t-ink">{{ entry.rank }}</td><td class="px-5 py-4 font-semibold t-ink">{{ isTeam ? entry.team_name : entry.display_name }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(entry.total_points) }}</td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ number(entry.challenges_solved) }}</td><td class="px-5 py-4 text-right t-muted">{{ lastSolve(entry.last_solved_at) }}</td></tr></tbody></table></div>
                </section>
            </template>
        </main>
    </AppLayout>
</template>
