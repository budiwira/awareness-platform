<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    labelledby: { type: String, required: true },
});

const emit = defineEmits(['close']);

const panel = ref(null);
const closeButton = ref(null);
let returnFocusElement;
let previousOverflow = '';

const focusableElements = () => [...(panel.value?.querySelectorAll(
    'a[href], button:not(:disabled), [tabindex]:not([tabindex="-1"])'
) ?? [])].filter(element => element.getClientRects().length);

const handleKeydown = (event) => {
    if (!props.show) return;

    if (event.key === 'Escape') {
        event.preventDefault();
        emit('close');
        return;
    }

    if (event.key !== 'Tab') return;

    const focusable = focusableElements();
    if (!focusable.length) return;

    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
};

watch(() => props.show, async (isOpen) => {
    if (isOpen) {
        returnFocusElement = document.activeElement;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', handleKeydown);
        await nextTick();
        await new Promise(resolve => window.requestAnimationFrame(resolve));
        (panel.value?.querySelector('[data-navigation-close]') ?? closeButton.value ?? panel.value)?.focus();
        return;
    }

    document.removeEventListener('keydown', handleKeydown);
    document.body.style.overflow = previousOverflow;
    await nextTick();
    if (returnFocusElement?.isConnected) returnFocusElement.focus();
}, { flush: 'post' });

onBeforeUnmount(() => {
    document.removeEventListener('keydown', handleKeydown);
    if (props.show) document.body.style.overflow = previousOverflow;
});
</script>

<template>
    <Transition name="drawer-fade">
        <div v-if="show" id="navigation-drawer" class="fixed inset-0 z-50" data-testid="navigation-drawer">
            <div
                class="absolute inset-0"
                style="background: var(--backdrop)"
                aria-hidden="true"
                @click="$emit('close')"
            />
            <aside
                ref="panel"
                class="navigation-drawer-panel absolute inset-y-0 left-0 flex flex-col shadow-2xl"
                style="background: var(--shell-sidebar-bg)"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="labelledby"
                tabindex="-1"
            >
                <slot name="header" :close="() => $emit('close')">
                    <button
                        ref="closeButton"
                        type="button"
                        class="min-h-[44px] min-w-[44px] rounded-xl p-2 t-muted transition-colors duration-150 hover:bg-surface2 hover:t-ink active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                        aria-label="Tutup menu navigasi"
                        @click="$emit('close')"
                    >
                        <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </slot>
                <slot />
            </aside>
        </div>
    </Transition>
</template>

<style scoped>
.navigation-drawer-panel {
    width: min(88vw, 20rem);
}

.drawer-fade-enter-active,
.drawer-fade-leave-active {
    transition: opacity 180ms ease;
}

.drawer-fade-enter-active .navigation-drawer-panel,
.drawer-fade-leave-active .navigation-drawer-panel {
    transition: transform 180ms ease;
}

.drawer-fade-enter-from,
.drawer-fade-leave-to {
    opacity: 0;
}

.drawer-fade-enter-from .navigation-drawer-panel,
.drawer-fade-leave-to .navigation-drawer-panel {
    transform: translateX(-100%);
}

@media (prefers-reduced-motion: reduce) {
    .drawer-fade-enter-active,
    .drawer-fade-leave-active,
    .drawer-fade-enter-active .navigation-drawer-panel,
    .drawer-fade-leave-active .navigation-drawer-panel {
        transition: none;
    }
}
</style>

