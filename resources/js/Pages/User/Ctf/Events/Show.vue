<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import CtfEventLeaderboard from '@/Components/CtfEventLeaderboard.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ event: { type: Object, required: true }, leaderboard: { type: Object, required: true } });
const errors = computed(() => usePage().props.errors ?? {});
const statusLabel = computed(() => ({ scheduled: 'Terjadwal', active: 'Aktif', completed: 'Selesai', cancelled: 'Dibatalkan' }[props.event.status] ?? props.event.status));
const statusVariant = computed(() => ({ scheduled: 'ready', active: 'active', completed: 'completed', cancelled: 'danger' }[props.event.status] ?? 'neutral'));
const formatDate = (value) => new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value));
const difficultyLabel = (difficulty) => ({ beginner: 'Pemula', intermediate: 'Menengah', advanced: 'Lanjutan' }[difficulty] ?? difficulty);
const challengeAction = (challenge) => {
    if (props.event.status === 'active') return challenge.solved ? 'Lihat status solve' : 'Buka Challenge';
    if (props.event.status === 'completed') return 'Lihat review';
    return 'Lihat detail';
};
</script>

<template>
    <Head :title="event.title" />
    <AppLayout title="CTF Event">
        <main class="fade-in mx-auto max-w-6xl space-y-6" aria-labelledby="event-title">
            <Link :href="route('user.ctf.events.index')" class="inline-flex min-h-11 items-center gap-2 rounded-lg text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">
                <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6" stroke-linecap="round" stroke-linejoin="round" /></svg>
                Kembali ke Event CTF Saya
            </Link>

            <section class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="event-title">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div><p class="text-sm font-semibold uppercase tracking-wider t-on-hero">{{ event.mode === 'team' ? 'Event Team' : 'Event Individual' }}</p><h1 id="event-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">{{ event.title }}</h1></div>
                    <BaseBadge :variant="statusVariant">{{ statusLabel }}</BaseBadge>
                </div>
                <div class="mt-6 grid gap-3 text-sm t-on-hero-muted sm:grid-cols-3">
                    <p><span class="block text-xs uppercase tracking-wide">Mulai</span><strong class="mt-1 block t-on-hero">{{ formatDate(event.starts_at) }}</strong></p>
                    <p><span class="block text-xs uppercase tracking-wide">Selesai</span><strong class="mt-1 block t-on-hero">{{ formatDate(event.ends_at) }}</strong></p>
                    <p><span class="block text-xs uppercase tracking-wide">Team Anda</span><strong class="mt-1 block t-on-hero">{{ event.team?.name ?? 'Tidak berlaku' }}</strong></p>
                </div>
            </section>

            <div v-if="errors.event" class="card p-4 text-sm" role="alert" style="color: var(--danger)">{{ errors.event }}</div>
            <section v-if="event.status === 'scheduled'" class="card p-5 sm:p-6" role="note" aria-label="Event belum dimulai">
                <h2 class="font-display text-xl t-ink">Bersiap sebelum Event dimulai</h2><p class="mt-2 text-sm leading-6 t-muted">Challenge dapat dipelajari secara ringkas, tetapi submission belum tersedia. Jam browser hanya informasi; server membuka gameplay saat waktunya.</p>
            </section>
            <section v-else-if="event.status === 'completed'" class="card p-5 sm:p-6" role="status">
                <h2 class="font-display text-xl t-ink">Event telah selesai</h2><p class="mt-2 text-sm leading-6 t-muted">Standing final dan review exact-version tersedia. Tidak ada submission baru.</p>
            </section>
            <section v-else-if="event.status === 'cancelled'" class="card p-5 sm:p-6" role="status">
                <h2 class="font-display text-xl t-ink">Event dibatalkan</h2><p class="mt-2 text-sm leading-6 t-muted">Gameplay dan review tidak tersedia. Informasi historis serta standing tetap dapat dilihat.</p>
            </section>

            <section class="space-y-4" aria-labelledby="challenges-title">
                <div><p class="text-xs font-semibold uppercase tracking-wider t-muted">Konten Event</p><h2 id="challenges-title" class="mt-1 font-display text-2xl t-ink">Challenge Event</h2></div>
                <div v-if="event.challenges.length" class="grid gap-4 md:grid-cols-2">
                    <article v-for="challenge in event.challenges" :key="challenge.id" class="card flex flex-col p-5 sm:p-6">
                        <div class="flex items-start justify-between gap-3"><div><p class="text-xs uppercase tracking-wide t-muted">{{ challenge.category_label }} · {{ difficultyLabel(challenge.difficulty) }}</p><h3 class="mt-1 font-display text-lg t-ink">{{ challenge.title }}</h3></div><BaseBadge :variant="challenge.solved ? 'success' : 'neutral'">{{ challenge.solved ? 'Selesai' : `${challenge.points_snapshot} poin` }}</BaseBadge></div>
                        <p class="mt-3 flex-1 text-sm leading-6 t-muted">{{ challenge.description }}</p>
                        <Link :href="route('user.ctf.events.challenges.show', [event.id, challenge.id])" class="btn btn-secondary mt-5 min-h-11 w-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">{{ challengeAction(challenge) }}</Link>
                    </article>
                </div>
                <div v-else class="card"><EmptyState title="Belum ada Challenge" message="Event ini tidak memiliki Challenge yang dapat ditampilkan." /></div>
            </section>

            <CtfEventLeaderboard :leaderboard="leaderboard" :endpoint="route('user.ctf.events.leaderboard', event.id)" />
        </main>
    </AppLayout>
</template>
