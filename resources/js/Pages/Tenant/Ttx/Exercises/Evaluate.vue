<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ exercise: Object, members: Array, scores: Object });
</script>

<template>
    <Head :title="'Evaluasi: ' + exercise.title" />

    <AppLayout :title="'Evaluasi & AAR'">
        <div class="mb-6">
            <Link :href="route('tenant.ttx.exercises.show', exercise.id)" class="inline-flex items-center gap-1 text-sm hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" style="color: var(--brand-contrast);">
                <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                </svg>
                Kembali ke simulasi
            </Link>
        </div>

        <div class="max-w-3xl space-y-6 fade-in">
            <div class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between" role="status">
                <div>
                    <h2 class="font-display text-lg font-semibold t-ink">Evaluasi historis hanya-baca</h2>
                    <p class="mt-1 text-sm t-muted">Skor dan AAR lama dipertahankan. Evaluasi aktif dikelola di Tabletop Sessions.</p>
                </div>
                <Link :href="route('tenant.ttx.sessions.index')" class="btn btn-primary shrink-0">Buka Tabletop Sessions</Link>
            </div>

            <!-- SKOR PER PESERTA -->
            <div class="card p-6">
                <h3 class="font-semibold t-ink mb-4">Skor Peserta (0–100)</h3>
                <div class="space-y-3">
                    <div v-for="m in members" :key="m.id" class="flex items-center justify-between gap-4">
                        <div>
                            <div class="text-sm font-medium t-ink">{{ m.name }}</div>
                            <div class="text-xs t-muted">{{ m.email }}</div>
                        </div>
                        <span class="w-24 text-right font-semibold tabular-nums t-ink">{{ scores[m.id] ?? '—' }}</span>
                    </div>
                    <p v-if="members.length === 0" class="text-sm t-muted">Belum ada anggota tim.</p>
                </div>
            </div>

            <!-- AAR -->
            <div class="card p-6">
                <h3 class="font-semibold t-ink mb-4">After-Action Review (AAR)</h3>
                <h4 class="text-sm font-medium t-muted">Catatan Debriefing</h4>
                <p class="mt-1 whitespace-pre-wrap text-sm t-ink">{{ exercise.aar_notes || 'Belum ada catatan historis.' }}</p>

                <h4 class="mt-4 text-sm font-medium t-muted">Corrective Action Package</h4>
                <ul v-if="exercise.corrective_actions?.length" class="mt-2 space-y-2">
                    <li v-for="(action, index) in exercise.corrective_actions" :key="index" class="text-sm t-ink">{{ action }}</li>
                </ul>
                <p v-else class="mt-1 text-sm t-muted">Belum ada tindakan historis.</p>
            </div>
        </div>
    </AppLayout>
</template>
