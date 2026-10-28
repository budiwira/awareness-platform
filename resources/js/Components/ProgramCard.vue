<script setup>
import { Link } from '@inertiajs/vue3';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

defineProps({ program: { type: Object, required: true } });

const labels = { scheduled: 'Akan datang', active: 'Aktif', completed: 'Ditutup' };
const variants = { scheduled: 'neutral', active: 'active', completed: 'completed' };
const formatDate = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value))
    : 'Belum diatur';
</script>

<template>
    <article class="program-card fade-in">
        <div class="program-card__identity" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 7.5h16M7 4.5v6m10-6v6M5.5 6h13A1.5 1.5 0 0 1 20 7.5v11a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 18.5v-11A1.5 1.5 0 0 1 5.5 6Z" />
                <path stroke-linecap="round" d="M8 14h8m-8 3h5" />
            </svg>
        </div>
        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-[0.14em] t-muted">Program organisasi</p>
                    <h2 class="font-display mt-2 text-xl font-bold t-ink">{{ program.name }}</h2>
                </div>
                <BaseBadge :variant="variants[program.status] || 'neutral'">{{ labels[program.status] || program.status }}</BaseBadge>
            </div>

            <dl class="program-card__dates mt-5">
                <div><dt>Mulai</dt><dd>{{ formatDate(program.start_at) }}</dd></div>
                <div><dt>Jatuh tempo</dt><dd>{{ formatDate(program.due_at) }}</dd></div>
            </dl>

            <ProgressBar class="mt-5" :value="program.progress_percentage" :label="`Progres ${program.name}`" caption="Progres Program" />
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="t-muted"><strong class="tabular-nums t-ink">{{ program.completed_course_count }}</strong> dari {{ program.course_count }} Course selesai</span>
                <span v-if="program.learning_complete" class="font-semibold" style="color:var(--status-completed-fg)">Pembelajaran selesai</span>
            </div>

            <p v-if="program.is_overdue" class="program-card__notice mt-4">Melewati jatuh tempo. Course yang tersedia tetap dapat dilanjutkan.</p>
            <p v-else-if="program.blocked_course_count" class="program-card__notice mt-4">{{ program.blocked_course_count }} Course belum tersedia saat ini.</p>

            <Link :href="program.detail_url" class="btn btn-secondary mt-5 w-full justify-center" :aria-label="`Lihat Program ${program.name}`">Lihat Program</Link>
        </div>
    </article>
</template>

<style scoped>
.program-card { display:flex; gap:1rem; min-width:0; border:1px solid var(--line); border-radius:1.5rem; padding:1.25rem; background:var(--surface); box-shadow:var(--shadow-sm); transition:border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.program-card:hover { border-color:var(--brand); box-shadow:var(--shadow-md); transform:translateY(-2px); }
.program-card:focus-within { border-color:var(--brand); box-shadow:var(--glow); }
.program-card:active { transform:translateY(0); }
.program-card__identity { display:grid; width:3rem; height:3rem; flex:0 0 auto; place-items:center; border-radius:1rem; background:var(--brand-soft); color:var(--brand-contrast); }
.program-card__identity svg { width:1.5rem; height:1.5rem; }
.program-card__dates { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.75rem; }
.program-card__dates div { border-radius:.875rem; padding:.75rem; background:var(--surface-2); }
.program-card__dates dt { font-size:.6875rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--ink); }
.program-card__dates dd { margin-top:.25rem; font-size:.8125rem; font-weight:700; color:var(--ink); }
.program-card__notice { border:1px solid var(--warn); border-radius:.875rem; padding:.75rem; background:var(--warn-bg); color:var(--ink); font-size:.8125rem; }
@media (max-width:480px) { .program-card { flex-direction:column; } }
@media (prefers-reduced-motion:reduce) { .program-card { transition:none; } .program-card:hover { transform:none; } }
</style>

