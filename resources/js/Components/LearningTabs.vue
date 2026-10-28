<script setup>
defineProps({
    modelValue: { type: String, required: true },
    activeCount: { type: Number, required: true },
    completedCount: { type: Number, required: true },
});

const emit = defineEmits(['update:modelValue']);
const tabs = [
    { id: 'active', label: 'Aktif', countKey: 'active' },
    { id: 'completed', label: 'Selesai', countKey: 'completed' },
];

function selectTab(id) {
    emit('update:modelValue', id);
}

function move(event, index) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const nextIndex = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    selectTab(tabs[nextIndex].id);
    event.currentTarget.parentElement?.querySelectorAll('[role="tab"]')[nextIndex]?.focus();
}
</script>

<template>
    <div class="learning-tabs" role="tablist" aria-label="Status pembelajaran">
        <button
            v-for="(tab, index) in tabs"
            :id="`learning-tab-${tab.id}`"
            :key="tab.id"
            type="button"
            role="tab"
            :aria-selected="modelValue === tab.id"
            :aria-controls="`learning-panel-${tab.id}`"
            :tabindex="modelValue === tab.id ? 0 : -1"
            class="learning-tab"
            :class="{ 'learning-tab--selected': modelValue === tab.id }"
            @click="selectTab(tab.id)"
            @keydown="move($event, index)"
        >
            <span>{{ tab.label }}</span>
            <span class="learning-tab__count tabular-nums">{{ tab.id === 'active' ? activeCount : completedCount }}</span>
        </button>
    </div>
</template>

<style scoped>
.learning-tabs { display: inline-flex; gap: .25rem; padding: .25rem; border: 1px solid var(--line); border-radius: 999px; background: var(--surface-2); }
.learning-tab { display: inline-flex; min-height: 44px; align-items: center; gap: .5rem; border-radius: 999px; padding: .55rem .9rem; color: var(--ink); font-size: .875rem; font-weight: 700; transition: color 160ms ease, background 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.learning-tab:hover { color: var(--ink); background: var(--surface); }
.learning-tab:active { transform: translateY(1px); }
.learning-tab:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.learning-tab--selected { color: var(--ink); background: var(--surface); box-shadow: var(--shadow-sm); }
.learning-tab__count { min-width: 1.5rem; border-radius: 999px; padding: .1rem .4rem; background: var(--brand-soft); color: var(--brand-contrast); font-size: .75rem; text-align: center; }
@media (prefers-reduced-motion: reduce) { .learning-tab { transition: none; } }
</style>

