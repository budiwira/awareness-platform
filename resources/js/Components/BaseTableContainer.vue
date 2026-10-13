<script setup>
import { nextTick, onBeforeUnmount, onMounted, onUpdated, ref } from 'vue';

const props = defineProps({
  ariaLabel: {
    type: String,
    default: undefined,
  },
  labelledBy: {
    type: String,
    default: undefined,
  },
  focusableOverflow: {
    type: Boolean,
    default: true,
  },
});

const scrollRegion = ref(null);
const isOverflowing = ref(false);
let resizeObserver;
let observedContent;

const updateOverflow = () => {
  const element = scrollRegion.value;
  isOverflowing.value = Boolean(element && element.scrollWidth > element.clientWidth + 1);
};

const observeContent = () => {
  const content = scrollRegion.value?.firstElementChild;

  if (observedContent === content) return;
  if (observedContent) resizeObserver?.unobserve(observedContent);
  if (content) resizeObserver?.observe(content);
  observedContent = content;
};

onMounted(async () => {
  await nextTick();
  resizeObserver = new ResizeObserver(updateOverflow);
  resizeObserver.observe(scrollRegion.value);
  observeContent();
  updateOverflow();
});

onUpdated(() => {
  observeContent();
  updateOverflow();
});

onBeforeUnmount(() => resizeObserver?.disconnect());
</script>

<template>
  <div class="base-table-container">
    <div
      ref="scrollRegion"
      class="base-table-scroll"
      :role="isOverflowing && (props.ariaLabel || props.labelledBy) ? 'region' : undefined"
      :aria-label="isOverflowing ? props.ariaLabel : undefined"
      :aria-labelledby="isOverflowing ? props.labelledBy : undefined"
      :tabindex="props.focusableOverflow && isOverflowing ? 0 : undefined"
    >
      <slot />
    </div>
  </div>
</template>

<style scoped>
.base-table-container { max-width: 100%; overflow: hidden; border: 1px solid var(--line); border-radius: var(--r-card); background: var(--surface); }
.base-table-scroll { max-width: 100%; overflow-x: auto; }
.base-table-scroll:focus-visible { outline: 2px solid var(--brand); outline-offset: -2px; border-radius: calc(var(--r-card) - 1px); }
.base-table-scroll :deep(table) { min-width: 720px; }
.base-table-scroll :deep(thead) { color: var(--muted); }
.base-table-scroll :deep(th) { font-weight: 500; }
.base-table-scroll :deep(tr) { border-color: var(--line); }
.base-table-scroll :deep(tbody tr) { transition: background-color var(--dur-fast) var(--ease); }
.base-table-scroll :deep(tbody tr:hover) { background: var(--surface-2); }
</style>
