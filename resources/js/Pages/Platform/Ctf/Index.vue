<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseBadge, BaseButton, BaseTableContainer } from '@/Components';

const props = defineProps({ challenges: { type: Array, default: () => [] } });
const filter = ref('all');
const loading = ref(false);
const loadError = ref('');
const stopStart = router.on('start', () => { loading.value = true; loadError.value = ''; });
const stopFinish = router.on('finish', (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) loadError.value = 'Daftar challenge belum berhasil dimuat ulang.';
});
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const filtered = computed(() => props.challenges.filter((challenge) => {
    if (filter.value === 'all') return true;
    if (filter.value === 'draft') return challenge.draft_version_id !== null;
    if (filter.value === 'published') return challenge.published_version_number !== null && challenge.lifecycle === 'active';
    if (filter.value === 'archived') return challenge.lifecycle === 'archived';
    if (filter.value === 'rekey') return challenge.requires_rekey;
    return true;
}));

const counts = computed(() => ({
    all: props.challenges.length,
    draft: props.challenges.filter((c) => c.draft_version_id !== null).length,
    published: props.challenges.filter((c) => c.published_version_number !== null && c.lifecycle === 'active').length,
    archived: props.challenges.filter((c) => c.lifecycle === 'archived').length,
    rekey: props.challenges.filter((c) => c.requires_rekey).length,
}));

const labels = { all: 'Semua', draft: 'Draft', published: 'Terbit', archived: 'Arsip', rekey: 'Perlu re-key' };
const refresh = () => router.reload({ only: ['challenges'] });
</script>

<template>
    <Head title="Authoring CTF" />
    <AppLayout title="Authoring CTF">
        <section class="fade-in mb-8 rounded-2xl border b-line bg-surface p-6 shadow-sm sm:p-8">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                <div class="max-w-2xl">
                    <p class="text-sm font-semibold uppercase tracking-wider" style="color: var(--brand-contrast)">Challenge dan versi</p>
                    <h1 class="font-display mt-2 text-3xl font-semibold t-ink">Kelola challenge tanpa mengubah riwayat</h1>
                    <p class="mt-3 text-sm leading-6 t-muted">Draft dapat diedit. Versi yang sudah terbit bersifat tetap; perubahan berikutnya dibuat sebagai versi baru.</p>
                </div>
                <Link :href="route('platform.ctf.create')" class="inline-flex min-h-[44px] items-center justify-center rounded-xl bg-[var(--brand)] px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition duration-150 hover:opacity-90 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">
                    Buat challenge
                </Link>
            </div>
        </section>

        <div class="mb-5 flex flex-wrap gap-2" aria-label="Filter status challenge">
            <button v-for="(count, key) in counts" :key="key" type="button" class="min-h-[44px] rounded-xl border px-4 py-2 text-sm font-medium transition duration-150 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]" :class="filter === key ? 'chip-active shadow-sm' : 'b-line bg-surface t-ink hover:bg-app'" @click="filter = key">
                {{ labels[key] }} ({{ count }})
            </button>
        </div>

        <div v-if="loadError" class="card mb-5 flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
            <p class="text-sm t-ink">{{ loadError }}</p>
            <BaseButton type="button" variant="secondary" @click="refresh">Coba lagi</BaseButton>
        </div>
        <div v-if="loading" class="space-y-3" role="status" aria-live="polite" aria-label="Memuat daftar challenge" aria-busy="true">
            <div v-for="i in 4" :key="i" class="skeleton h-16 rounded-xl" />
        </div>
        <BaseTableContainer v-else aria-label="Daftar challenge CTF" tabindex="0" role="region">
            <table class="w-full min-w-[760px] text-sm">
                <thead><tr class="border-b b-line text-left t-muted">
                    <th class="px-5 py-3 font-medium">Challenge</th><th class="px-5 py-3 font-medium">Versi saat ini</th>
                    <th class="px-5 py-3 font-medium">Lifecycle</th><th class="px-5 py-3 font-medium">Draft</th>
                    <th class="px-5 py-3 font-medium">Postur verifier</th><th class="px-5 py-3 text-right font-medium">Poin</th>
                    <th class="px-5 py-3 text-right font-medium">Aksi</th>
                </tr></thead>
                <tbody>
                    <tr v-if="filtered.length === 0"><td colspan="7"><EmptyState message="Tidak ada challenge pada status ini." /></td></tr>
                    <tr v-for="challenge in filtered" :key="challenge.id" class="border-b b-line transition duration-150 hover:bg-app/60">
                        <td class="px-5 py-4"><p class="font-semibold t-ink">{{ challenge.title }}</p><p class="mt-1 text-xs t-muted">Dibuat {{ new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(challenge.created_at)) }}</p></td>
                        <td class="px-5 py-4"><BaseBadge v-if="challenge.published_version_number" variant="published">Terbit v{{ challenge.published_version_number }}</BaseBadge><span v-else class="t-muted">Belum terbit</span></td>
                        <td class="px-5 py-4"><BaseBadge :variant="challenge.lifecycle === 'archived' ? 'archived' : 'published'">{{ challenge.lifecycle === 'archived' ? 'Diarsipkan' : 'Aktif' }}</BaseBadge></td>
                        <td class="px-5 py-4"><BaseBadge v-if="challenge.draft_version_number" variant="draft">Draft v{{ challenge.draft_version_number }}</BaseBadge><span v-else class="t-muted">Tidak ada</span></td>
                        <td class="px-5 py-4"><BaseBadge v-if="challenge.requires_rekey" variant="warning">Perlu re-key</BaseBadge><span v-else-if="challenge.verifier_algorithm === 'hmac-sha256'" class="t-muted">HMAC canonical</span><span v-else class="t-muted">Belum dikonfigurasi</span></td>
                        <td class="px-5 py-4 text-right tabular-nums t-muted">{{ challenge.points ?? '—' }}</td>
                        <td class="px-5 py-4 text-right"><Link :href="route('platform.ctf.edit', challenge.id)" class="inline-flex min-h-[44px] items-center rounded-xl px-3 py-2 font-semibold t-ink transition duration-150 hover:bg-app active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Buka</Link></td>
                    </tr>
                </tbody>
            </table>
        </BaseTableContainer>
    </AppLayout>
</template>
