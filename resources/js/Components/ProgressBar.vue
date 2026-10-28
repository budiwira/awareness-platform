<script setup>
defineProps({
    value: { type: Number, required: true },
    label: { type: String, required: true },
    caption: { type: String, default: 'Progres wajib' },
    quiet: { type: Boolean, default: false },
});
</script>

<template>
    <div>
        <div class="flex items-center justify-between gap-3 text-sm">
            <span class="t-muted">{{ caption }}</span>
            <strong class="tabular-nums t-ink">{{ value }}%</strong>
        </div>
        <div
            class="progress-track mt-2 h-2 overflow-hidden rounded-full"
            role="progressbar"
            :aria-label="label"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-valuenow="value"
        >
            <div class="progress-value h-full rounded-full" :class="{ 'progress-value--quiet': quiet }" :style="{ width: `${value}%` }" />
        </div>
    </div>
</template>

<style scoped>
.progress-track { background: var(--surface-2); }
.progress-value { background: var(--brand); transition: width 180ms ease; }
.progress-value--quiet { background: var(--status-paused-fg); }
@media (prefers-reduced-motion: reduce) { .progress-value { transition: none; } }
</style>

