<script setup>
import { Link } from '@inertiajs/vue3';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

defineProps({ path: { type: Object, required: true } });
</script>

<template>
    <article class="path-card fade-in">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs font-bold uppercase tracking-[0.14em] t-muted">Learning Path</p>
                <h3 class="font-display mt-2 text-xl font-bold t-ink">{{ path.name }}</h3>
            </div>
            <BaseBadge :variant="path.status === 'completed' ? 'completed' : 'active'">{{ path.status === 'completed' ? 'Selesai' : 'Aktif' }}</BaseBadge>
        </div>

        <div class="path-steps mt-5" aria-hidden="true">
            <span v-for="step in path.steps" :key="step.position" :class="['path-step', `path-step--${step.state}`, { 'path-step--optional': !step.is_required }]" />
        </div>

        <ProgressBar class="mt-5" :value="path.progress.percentage" :label="`Progres wajib ${path.name}`" />
        <div class="mt-3 flex flex-wrap justify-between gap-2 text-sm t-muted">
            <span><strong class="tabular-nums t-ink">{{ path.progress.required_completed }}/{{ path.progress.required_total }}</strong> Course wajib</span>
            <span>{{ path.optional_count }} opsional</span>
        </div>

        <Link :href="path.detail_url" class="btn btn-secondary mt-5 w-full justify-center" :aria-label="`Lihat Path ${path.name}`">Lihat Path</Link>
    </article>
</template>

<style scoped>
.path-card { min-width:0; border:1px solid var(--line); border-radius:1.5rem; padding:1.25rem; background:var(--surface); box-shadow:var(--shadow-sm); transition:border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.path-card:hover { border-color:var(--brand); box-shadow:var(--shadow-md); transform:translateY(-2px); }
.path-card:focus-within { border-color:var(--brand); box-shadow:var(--glow); }
.path-card:active { transform:translateY(0); }
.path-steps { display:flex; align-items:center; gap:.4rem; min-height:1.25rem; }
.path-step { width:.75rem; height:.75rem; border:2px solid var(--brand); border-radius:999px; background:var(--surface); }
.path-step--completed { background:var(--brand); }
.path-step--needs_attention,.path-step--cancelled { border-color:var(--warn); background:var(--warn-bg); }
.path-step--optional { border-style:dashed; }
@media (prefers-reduced-motion:reduce) { .path-card { transition:none; } .path-card:hover { transform:none; } }
</style>

