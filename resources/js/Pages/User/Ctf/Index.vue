<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ challenges: Array, categories: Array });
const categoryFilter = ref('all');
const filteredChallenges = computed(() => categoryFilter.value === 'all'
    ? props.challenges
    : props.challenges.filter((challenge) => challenge.category_key === categoryFilter.value));
const difficultyBadge = (difficulty) => ({ beginner: 'success', intermediate: 'warning', advanced: 'danger' }[difficulty] ?? 'neutral');
</script>

<template>
    <Head title="CTF" />
    <AppLayout title="Capture The Flag">
        <div class="mb-6 flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
            <p class="text-sm t-muted">Pecahkan tantangan keamanan dan kumpulkan poin. Flag diverifikasi di server.</p>
            <div class="flex flex-wrap gap-2">
                <Link :href="route('user.ctf.events.index')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 2v3m8-3v3M4 9h16M5 4h14a1 1 0 0 1 1 1v15H4V5a1 1 0 0 1 1-1Z" /></svg>
                    Lihat CTF Event Saya
                </Link>
                <Link :href="route('user.ctf.leaderboard')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 21h8m-4-4v4M7 4h10v5a5 5 0 0 1-10 0V4Zm0 2H4v2a4 4 0 0 0 4 4m9-6h3v2a4 4 0 0 1-4 4" /></svg>
                    Lihat Security Lab Leaderboard
                </Link>
            </div>
        </div>
        <div class="mb-5 flex flex-wrap gap-2" aria-label="Filter kategori challenge">
            <button type="button" class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium transition duration-150 hover:bg-app focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="categoryFilter === 'all' ? 'chip-active shadow-sm' : 'b-line bg-surface t-ink'" @click="categoryFilter = 'all'">Semua kategori</button>
            <button v-for="category in categories" :key="category.key" type="button" class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium transition duration-150 hover:bg-app focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="categoryFilter === category.key ? 'chip-active shadow-sm' : 'b-line bg-surface t-ink'" @click="categoryFilter = category.key">{{ category.label }}</button>
        </div>
        <div class="fade-in grid grid-cols-1 gap-4 md:grid-cols-2">
            <article v-for="challenge in filteredChallenges" :key="challenge.id" class="card flex flex-col p-5 sm:p-6">
                <div class="mb-2 flex items-start justify-between gap-3">
                    <h2 class="font-display text-lg t-ink">{{ challenge.title }}</h2>
                    <BaseBadge :variant="difficultyBadge(challenge.difficulty)">{{ challenge.difficulty }}</BaseBadge>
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
    </AppLayout>
</template>
