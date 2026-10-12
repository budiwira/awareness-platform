<template>
  <span class="base-badge" :class="[`base-badge--${variant}`, `base-badge--${size}`]">
    <slot />
  </span>
</template>

<script setup>
defineProps({
  variant: { type: String, default: 'neutral' },
  size: { type: String, default: 'md' },
});
</script>

<style scoped>
.base-badge { display: inline-flex; align-items: center; border: 1px solid transparent; border-radius: var(--r-full); font-weight: 600; line-height: 1.25; white-space: nowrap; }
.base-badge--sm { padding: .125rem .5rem; font-size: .6875rem; }
.base-badge--md { padding: .2rem .625rem; font-size: .75rem; }
.base-badge--neutral { background: var(--surface-2); border-color: var(--line); color: var(--ink); }
.base-badge--brand, .base-badge--info { background: var(--brand-soft); border-color: var(--brand); color: var(--ink); }
.base-badge--success { background: var(--status-completed-bg); border-color: var(--status-completed-fg); color: var(--status-completed-fg); }
.base-badge--warning { background: var(--warn-bg); border-color: var(--warn); color: var(--warn); }
.base-badge--danger { background: var(--danger-bg); border-color: var(--danger); color: var(--danger); }
.base-badge--draft { background: var(--status-draft-bg); border-color: var(--status-draft-fg); color: var(--status-draft-fg); }
.base-badge--ready { background: var(--status-ready-bg); border-color: var(--status-ready-fg); color: var(--status-ready-fg); }
.base-badge--active { background: var(--status-active-bg); border-color: var(--status-active-fg); color: var(--status-active-fg); }
.base-badge--paused { background: var(--status-paused-bg); border-color: var(--status-paused-fg); color: var(--status-paused-fg); }
.base-badge--debrief { background: var(--status-debrief-bg); border-color: var(--status-debrief-fg); color: var(--status-debrief-fg); }
.base-badge--completed { background: var(--status-completed-bg); border-color: var(--status-completed-fg); color: var(--status-completed-fg); }
.base-badge--published { background: var(--status-published-bg); border-color: var(--status-published-fg); color: var(--status-published-fg); }
.base-badge--archived { background: var(--status-archived-bg); border-color: var(--status-archived-fg); color: var(--status-archived-fg); }
</style>
