<script setup>
import BaseBadge from '@/Components/BaseBadge.vue';

defineProps({ leaderboard: { type: Object, required: true } });

const formatPoints = (value) => Number(value ?? 0).toLocaleString('id-ID');
const formatDateTime = (value) => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : 'Belum ada solve';
</script>

<template>
    <section id="event-leaderboard" class="card overflow-hidden" aria-labelledby="event-leaderboard-title">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-5 sm:px-6" style="border-color: var(--line)">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider t-muted">Standing authoritative</p>
                <h2 id="event-leaderboard-title" class="mt-1 font-display text-xl t-ink">Leaderboard Event</h2>
            </div>
            <BaseBadge :variant="leaderboard.status === 'active' ? 'active' : leaderboard.status === 'completed' ? 'completed' : 'neutral'">
                {{ leaderboard.mode === 'team' ? 'Team' : 'Individual' }}
            </BaseBadge>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-[680px] w-full text-sm">
                <thead class="bg-surface2 t-muted">
                    <tr>
                        <th class="px-5 py-3 text-left font-semibold">Rank</th>
                        <th class="px-5 py-3 text-left font-semibold">{{ leaderboard.mode === 'team' ? 'Team' : 'Learner' }}</th>
                        <th class="px-5 py-3 text-right font-semibold">Points</th>
                        <th class="px-5 py-3 text-right font-semibold">Challenge selesai</th>
                        <th class="px-5 py-3 text-left font-semibold">Last Solve</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="entry in leaderboard.entries" :key="entry.team_id ?? entry.participant_id" class="border-t transition-colors hover:bg-surface2" style="border-color: var(--line)">
                        <td class="px-5 py-4 font-semibold t-ink">#{{ entry.rank }}</td>
                        <td class="px-5 py-4 font-semibold t-ink">{{ entry.team_name ?? entry.display_name }}</td>
                        <td class="px-5 py-4 text-right font-semibold tabular-nums t-ink">{{ formatPoints(entry.total_points) }}</td>
                        <td class="px-5 py-4 text-right tabular-nums t-muted">{{ entry.challenges_solved }}</td>
                        <td class="px-5 py-4 t-muted">{{ formatDateTime(entry.last_solved_at) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="leaderboard.status === 'scheduled'" class="border-t px-5 py-4 text-sm t-muted" style="border-color: var(--line)">
            Event belum dimulai. Semua participant tetap terlihat dengan skor nol.
        </p>
    </section>
</template>
