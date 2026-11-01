<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ challenges: Array, categories: Array });
const categoryFilter = ref('all');
const loading = ref(false);
const loadError = ref('');
const stopStart = router.on('start', () => { loading.value = true; loadError.value = ''; });
const stopFinish = router.on('finish', (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) loadError.value = 'Katalog Security Labs belum berhasil dimuat ulang.';
});
onBeforeUnmount(() => { stopStart(); stopFinish(); });
const filteredChallenges = computed(() => categoryFilter.value === 'all'
    ? props.challenges
    : props.challenges.filter((challenge) => challenge.category_key === categoryFilter.value));
const difficultyBadge = (difficulty) => ({ beginner: 'success', intermediate: 'warning', advanced: 'danger' }[difficulty] ?? 'neutral');
const difficultyLabel = (difficulty) => ({ beginner: 'Pemula', intermediate: 'Menengah', advanced: 'Lanjutan' }[difficulty] ?? difficulty);
const refresh = () => router.reload({ only: ['challenges', 'categories'] });
</script>

<template>
    <Head title="CTF" />
    <AppLayout title="Security Labs">
        <main class="fade-in space-y-6" :aria-busy="loading">
        <section class="hero-brand rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="security-labs-title">
            <p class="text-sm font-semibold uppercase tracking-wider t-on-hero-muted">Latihan keamanan praktis</p>
            <h1 id="security-labs-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">Security Labs</h1>
            <p class="mt-3 max-w-2xl text-sm leading-6 t-on-hero-muted">Pecahkan challenge keamanan dari berbagai kategori dan kumpulkan poin. Flag selalu diverifikasi di server.</p>
        </section>
        <div class="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
            <p class="text-sm t-muted">Pilih kategori atau lanjutkan ke kompetisi Event.</p>
            <div class="flex flex-wrap gap-2">
                <Link :href="route('user.ctf.events.index')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 2v3m8-3v3M4 9h16M5 4h14a1 1 0 0 1 1 1v15H4V5a1 1 0 0 1 1-1Z" /></svg>
                    Event CTF Saya
                </Link>
                <Link :href="route('user.ctf.leaderboard')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 21h8m-4-4v4M7 4h10v5a5 5 0 0 1-10 0V4Zm0 2H4v2a4 4 0 0 0 4 4m9-6h3v2a4 4 0 0 1-4 4" /></svg>
                    Lihat Security Lab Leaderboard
                </Link>
            </div>
        </div>
        <div v-if="loadError" class="card flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
            <p class="text-sm t-ink">{{ loadError }}</p>
            <button type="button" class="btn btn-secondary min-h-11" @click="refresh">Coba lagi</button>
        </div>
        <div class="flex flex-wrap gap-2" aria-label="Filter kategori challenge">
            <button type="button" class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium transition duration-150 hover:bg-app focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="categoryFilter === 'all' ? 'chip-active shadow-sm' : 'b-line bg-surface t-ink'" @click="categoryFilter = 'all'">Semua kategori</button>
            <button v-for="category in categories" :key="category.key" type="button" class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium transition duration-150 hover:bg-app focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="categoryFilter === category.key ? 'chip-active shadow-sm' : 'b-line bg-surface t-ink'" @click="categoryFilter = category.key">{{ category.label }}</button>
        </div>
        <div v-if="loading" class="grid grid-cols-1 gap-4 md:grid-cols-2" role="status" aria-live="polite" aria-label="Memuat katalog Security Labs">
            <div v-for="item in 4" :key="item" class="card space-y-4 p-5"><div class="skeleton h-5 w-2/3" /><div class="skeleton h-4 w-1/3" /><div class="skeleton h-20 w-full" /></div>
        </div>
        <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <article v-for="challenge in filteredChallenges" :key="challenge.id" class="card flex flex-col p-5 sm:p-6">
                <div class="mb-2 flex items-start justify-between gap-3">
                    <h2 class="font-display text-lg t-ink">{{ challenge.title }}</h2>
                    <BaseBadge :variant="difficultyBadge(challenge.difficulty)">{{ difficultyLabel(challenge.difficulty) }}</BaseBadge>
                </div>
                <p class="mb-2 flex-1 text-sm t-muted">{{ challenge.description }}</p>
                <p class="mb-4 text-xs t-muted">{{ challenge.category_label }} · {{ challenge.points }} poin</p>
                <div v-if="challenge.solved" class="flex items-center gap-2 text-sm font-medium" style="color: var(--status-completed-fg)">
                    <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" /></svg>
                    Selesai · +{{ challenge.solved_points }} poin
                </div>
                <Link :href="route('user.ctf.show', challenge.id)" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-full border px-4 py-2 text-sm font-semibold transition hover:-translate-y-px focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-0" style="border-color: var(--line); color: var(--ink); outline-color: var(--brand)">
                    {{ challenge.solved ? 'Lihat ringkasan' : 'Buka challenge' }}
                </Link>
            </article>
            <div v-if="filteredChallenges.length === 0" class="card md:col-span-2"><EmptyState :title="challenges.length === 0 ? 'Belum ada challenge' : 'Kategori belum tersedia'" :message="challenges.length === 0 ? 'Challenge aktif akan muncul di halaman ini.' : 'Pilih kategori lain untuk melihat challenge yang tersedia.'" /></div>
        </div>
        </main>
    </AppLayout>
</template>
