<script setup>
import { computed, ref, watch } from 'vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({
    leaderboard: { type: Object, required: true },
    endpoint: { type: String, required: true },
    administrative: { type: Boolean, default: false },
});

const current = ref(props.leaderboard);
const loading = ref(false);
const loadError = ref('');
const failedPage = ref(null);

watch(() => props.leaderboard, (value) => { current.value = value; }, { deep: true });

const privateOwnResult = computed(() => {
    const own = current.value.own;
    if (!own || current.value.mode !== 'individual') return null;

    return current.value.entries.some((entry) => entry.participant_id === own.participant_id) ? null : own;
});
const pagination = computed(() => current.value.pagination);
const canGoBack = computed(() => pagination.value.current_page > 1 && !loading.value);
const canGoForward = computed(() => pagination.value.current_page < pagination.value.last_page && !loading.value);

const formatPoints = (value) => Number(value ?? 0).toLocaleString('id-ID');
const formatDateTime = (value) => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : 'Belum ada penyelesaian';

const loadPage = async (page) => {
    if (loading.value || page < 1 || page > pagination.value.last_page) return;

    loading.value = true;
    loadError.value = '';
    failedPage.value = null;
    try {
        const url = new URL(props.endpoint, window.location.origin);
        url.searchParams.set('page', String(page));
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok) throw new Error('leaderboard_request_failed');
        current.value = await response.json();
    } catch {
        failedPage.value = page;
        loadError.value = 'Leaderboard belum berhasil dimuat. Coba lagi tanpa meninggalkan halaman.';
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <section id="event-leaderboard" class="card overflow-hidden" aria-labelledby="event-leaderboard-title" :aria-busy="loading">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-5 sm:px-6" style="border-color: var(--line)">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider t-muted">{{ administrative ? 'Laporan kompetitif' : 'Kompetisi Event' }}</p>
                <h2 id="event-leaderboard-title" class="mt-1 font-display text-xl t-ink">{{ administrative ? 'Leaderboard kompetitif Event' : 'Leaderboard Event' }}</h2>
                <p v-if="administrative" class="mt-2 max-w-2xl text-sm t-muted">Standing ini terpisah dari roster administratif. Roster tetap menampilkan identitas peserta yang berwenang Anda kelola.</p>
            </div>
            <BaseBadge :variant="current.status === 'active' ? 'active' : current.status === 'completed' ? 'completed' : 'neutral'">
                {{ current.mode === 'team' ? 'Team' : 'Individual' }}
            </BaseBadge>
        </div>

        <div v-if="privateOwnResult" class="border-b bg-surface2 px-5 py-4 sm:px-6" style="border-color: var(--line)">
            <p class="text-xs font-semibold uppercase tracking-wider t-muted">Hasil privat Anda</p>
            <div class="mt-2 grid gap-3 text-sm sm:grid-cols-3">
                <p><span class="t-muted">Peringkat</span><strong class="ml-2 t-ink">#{{ privateOwnResult.rank }}</strong></p>
                <p><span class="t-muted">Poin</span><strong class="ml-2 tabular-nums t-ink">{{ formatPoints(privateOwnResult.total_points) }}</strong></p>
                <p><span class="t-muted">Challenge selesai</span><strong class="ml-2 tabular-nums t-ink">{{ privateOwnResult.challenges_solved }}</strong></p>
            </div>
            <p class="mt-2 text-xs t-muted">Pilihan privasi menyembunyikan Anda dari leaderboard kompetitif yang dilihat learner lain. Hasil privat dan pelaporan Tenant Admin tetap tersedia bagi pihak yang berwenang.</p>
        </div>

        <div v-if="loadError" class="flex flex-col gap-3 border-b px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6" role="alert" style="border-color: var(--line)">
            <p class="text-sm t-ink">{{ loadError }}</p>
            <button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="loadPage(failedPage ?? pagination.current_page)">Coba lagi</button>
        </div>

        <div v-if="loading" class="space-y-3 px-5 py-5 sm:px-6" role="status" aria-live="polite" aria-label="Memuat halaman leaderboard Event">
            <div v-for="item in 5" :key="item" class="skeleton h-12 rounded-xl" />
        </div>

        <div v-else-if="current.entries.length" class="overflow-x-auto" tabindex="0" role="region" aria-label="Tabel leaderboard Event, dapat digulir secara horizontal">
            <table class="min-w-[680px] w-full text-sm">
                <thead class="bg-surface2 t-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 text-right font-semibold">Peringkat</th>
                        <th scope="col" class="px-5 py-3 text-left font-semibold">{{ current.mode === 'team' ? 'Team' : 'Learner' }}</th>
                        <th scope="col" class="px-5 py-3 text-right font-semibold">Poin</th>
                        <th scope="col" class="px-5 py-3 text-right font-semibold">Challenge selesai</th>
                        <th scope="col" class="px-5 py-3 text-left font-semibold">Penyelesaian terakhir</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="entry in current.entries" :key="entry.team_id ?? entry.participant_id" class="border-t transition-colors duration-150 hover:bg-surface2" style="border-color: var(--line)">
                        <td class="px-5 py-4 text-right font-semibold tabular-nums t-ink">#{{ entry.rank }}</td>
                        <td class="px-5 py-4 font-semibold t-ink">{{ entry.team_name ?? entry.display_name }}</td>
                        <td class="px-5 py-4 text-right font-semibold tabular-nums t-ink">{{ formatPoints(entry.total_points) }}</td>
                        <td class="px-5 py-4 text-right tabular-nums t-muted">{{ entry.challenges_solved }}</td>
                        <td class="px-5 py-4 t-muted">{{ formatDateTime(entry.last_solved_at) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <EmptyState v-else title="Leaderboard belum memiliki peserta" message="Peserta atau Team akan muncul setelah roster Event tersedia." />

        <nav v-if="pagination.total > pagination.per_page" class="flex flex-col gap-3 border-t px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6" aria-label="Halaman leaderboard Event" style="border-color: var(--line)">
            <p class="text-sm t-muted">Menampilkan {{ pagination.from }}–{{ pagination.to }} dari {{ pagination.total }}</p>
            <div class="flex gap-2">
                <button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="!canGoBack" @click="loadPage(pagination.current_page - 1)">Sebelumnya</button>
                <span class="inline-flex min-h-11 items-center px-2 text-sm font-semibold t-ink" aria-live="polite">Halaman {{ pagination.current_page }} dari {{ pagination.last_page }}</span>
                <button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="!canGoForward" @click="loadPage(pagination.current_page + 1)">Berikutnya</button>
            </div>
        </nav>

        <p v-if="current.status === 'scheduled'" class="border-t px-5 py-4 text-sm t-muted" style="border-color: var(--line)">
            Event belum dimulai. Peserta yang memilih tampil tetap terlihat dengan skor nol.
        </p>
    </section>
</template>
