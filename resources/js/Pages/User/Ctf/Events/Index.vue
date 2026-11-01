<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ events: { type: Array, required: true } });

const loading = ref(false);
const loadError = ref('');
const errors = computed(() => usePage().props.errors ?? {});
const displayError = computed(() => loadError.value || errors.value.events || '');
const stopStart = router.on('start', () => { loading.value = true; loadError.value = ''; });
const stopFinish = router.on('finish', (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) loadError.value = 'Daftar Event CTF belum berhasil dimuat ulang.';
});
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const statusLabel = (status) => ({ scheduled: 'Terjadwal', active: 'Aktif', completed: 'Selesai', cancelled: 'Dibatalkan' }[status] ?? status);
const statusVariant = (status) => ({ scheduled: 'ready', active: 'active', completed: 'completed', cancelled: 'danger' }[status] ?? 'neutral');
const actionLabel = (status) => ({ scheduled: 'Lihat Event', active: 'Masuk Event', completed: 'Lihat Hasil', cancelled: 'Lihat Riwayat' }[status] ?? 'Lihat Event');
const formatDate = (value) => new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value));
const refresh = () => router.reload({ only: ['events'] });
</script>

<template>
    <Head title="Event CTF Saya" />
    <AppLayout title="Event CTF Saya">
        <main class="fade-in mx-auto max-w-6xl space-y-6" aria-labelledby="events-title" :aria-busy="loading">
            <section class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="events-title">
                <p class="text-sm font-semibold uppercase tracking-wider t-on-hero">Security Lab</p>
                <h1 id="events-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">Event CTF Saya</h1>
                <p class="mt-3 max-w-2xl text-sm leading-6 t-on-hero-muted">Event yang menempatkan Anda sebagai peserta. Waktu dan status permainan selalu ditentukan server.</p>
            </section>

            <div v-if="displayError" class="card flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <p class="text-sm t-ink">{{ displayError }}</p>
                <button type="button" class="btn btn-secondary min-h-11" @click="refresh">Coba lagi</button>
            </div>

            <div v-if="loading" class="grid gap-4 md:grid-cols-2" role="status" aria-label="Memuat CTF Events">
                <div v-for="item in 4" :key="item" class="card space-y-4 p-5">
                    <div class="skeleton h-5 w-2/3"></div><div class="skeleton h-4 w-1/3"></div><div class="skeleton h-20 w-full"></div>
                </div>
            </div>

            <div v-else-if="events.length" class="grid gap-4 md:grid-cols-2">
                <article v-for="event in events" :key="event.id" class="card flex flex-col p-5 sm:p-6">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider t-muted">{{ event.mode === 'team' ? 'Team' : 'Individual' }}</p>
                            <h2 class="mt-1 font-display text-xl t-ink">{{ event.title }}</h2>
                        </div>
                        <BaseBadge :variant="statusVariant(event.status)">{{ statusLabel(event.status) }}</BaseBadge>
                    </div>
                    <dl class="mt-5 grid grid-cols-2 gap-3 text-sm">
                        <div><dt class="t-muted">Mulai</dt><dd class="mt-1 font-medium t-ink">{{ formatDate(event.starts_at) }}</dd></div>
                        <div><dt class="t-muted">Selesai</dt><dd class="mt-1 font-medium t-ink">{{ formatDate(event.ends_at) }}</dd></div>
                        <div><dt class="t-muted">Challenge</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ event.challenge_count }}</dd></div>
                        <div><dt class="t-muted">Selesai</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ event.solved_count }} / {{ event.challenge_count }}</dd></div>
                    </dl>
                    <p v-if="event.team" class="mt-4 rounded-xl bg-surface2 px-3 py-2 text-sm t-ink">Team Anda: <strong>{{ event.team.name }}</strong></p>
                    <Link :href="route('user.ctf.events.show', event.id)" class="btn btn-secondary mt-5 min-h-11 w-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">
                        {{ actionLabel(event.status) }}
                    </Link>
                </article>
            </div>

            <div v-else class="card">
                <EmptyState title="Belum ada Event CTF" message="Event akan muncul setelah Anda ditambahkan sebagai peserta." />
            </div>
        </main>
    </AppLayout>
</template>
