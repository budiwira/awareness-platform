<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

defineProps({
    user: { type: Object, default: null },
    initials: { type: String, default: '?' },
    theme: { type: String, required: true },
});

const emit = defineEmits(['toggle-theme', 'logout']);
const page = usePage();
const open = ref(false);
const trigger = ref(null);
const menu = ref(null);

const close = (restoreFocus = false) => {
    if (!open.value) return;
    open.value = false;
    if (restoreFocus) nextTick(() => trigger.value?.focus());
};

const toggle = async () => {
    open.value = !open.value;
    if (open.value) {
        await nextTick();
        menu.value?.querySelector('[role="menuitem"]')?.focus();
    }
};

const handleDocumentClick = (event) => {
    if (!open.value || trigger.value?.contains(event.target) || menu.value?.contains(event.target)) return;
    close();
};

const handleKeydown = (event) => {
    if (!open.value) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        close(true);
        return;
    }
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;

    event.preventDefault();
    const items = [...(menu.value?.querySelectorAll('[role="menuitem"]') ?? [])];
    if (!items.length) return;
    const current = items.indexOf(document.activeElement);
    if (event.key === 'Home') items[0].focus();
    else if (event.key === 'End') items.at(-1).focus();
    else if (event.key === 'ArrowDown') items[(current + 1 + items.length) % items.length].focus();
    else items[(current - 1 + items.length) % items.length].focus();
};

watch(() => page.url, () => close());

document.addEventListener('click', handleDocumentClick);
document.addEventListener('keydown', handleKeydown);
onBeforeUnmount(() => {
    document.removeEventListener('click', handleDocumentClick);
    document.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <div class="relative">
        <button
            ref="trigger"
            type="button"
            class="flex min-h-[44px] items-center gap-2 rounded-xl px-1.5 py-1 transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 sm:px-2"
            aria-haspopup="menu"
            :aria-expanded="open"
            aria-controls="learner-user-menu"
            aria-label="Buka menu akun"
            @click="toggle"
        >
            <span
                v-if="user?.avatar_path"
                class="h-8 w-8 rounded-full bg-cover bg-center ring-2 ring-[var(--brand)]"
                :style="{ backgroundImage: `url(/storage/${user.avatar_path})` }"
                aria-hidden="true"
            />
            <span v-else class="flex h-8 w-8 items-center justify-center rounded-full bg-[var(--identity-accent-bg)] text-xs font-bold text-[var(--identity-accent-fg)] ring-2 ring-[var(--brand)]" aria-hidden="true">
                {{ initials }}
            </span>
            <span class="hidden max-w-36 text-left leading-tight md:block">
                <span class="block truncate text-sm font-semibold t-ink">{{ user?.name }}</span>
                <span class="block truncate text-[11px] t-muted">{{ user?.tenant_name ?? user?.role_label }}</span>
            </span>
            <svg class="hidden h-4 w-4 t-muted transition-transform duration-150 sm:block" :class="open ? 'rotate-180' : ''" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
            </svg>
        </button>

        <Transition name="menu-fade">
            <div
                v-if="open"
                id="learner-user-menu"
                ref="menu"
                role="menu"
                aria-label="Menu akun"
                class="absolute right-0 z-50 mt-2 w-64 overflow-hidden rounded-2xl border b-line bg-surface p-2 shadow-xl"
            >
                <div class="border-b b-line px-3 py-2.5">
                    <p class="truncate text-sm font-semibold t-ink">{{ user?.name }}</p>
                    <p class="truncate text-xs t-muted">{{ user?.email }}</p>
                </div>
                <div class="py-1.5">
                    <Link role="menuitem" :href="route('profile.edit')" class="account-menu-item" @click="close()">
                        <svg aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M20 21a8 8 0 10-16 0M12 13a5 5 0 100-10 5 5 0 000 10z" /></svg>
                        <span>Profil</span>
                    </Link>
                    <button role="menuitem" type="button" class="account-menu-item w-full" @click="$emit('toggle-theme')">
                        <svg v-if="theme === 'dark'" aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.4 6.4l-.8-.8M6.4 6.4l-.8-.8m12.8 0l-.8.8M6.4 17.6l-.8.8M16 12a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
                        <svg v-else aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M20.4 15.4A9 9 0 118.6 3.6 9 9 0 0020.4 15.4z" /></svg>
                        <span>{{ theme === 'dark' ? 'Gunakan tema terang' : 'Gunakan tema gelap' }}</span>
                    </button>
                    <button role="menuitem" type="button" class="account-menu-item account-menu-item--danger w-full" @click="$emit('logout')">
                        <svg aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4-4-4m4 4H8m5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" /></svg>
                        <span>Keluar</span>
                    </button>
                </div>
            </div>
        </Transition>
    </div>
</template>

<style scoped>
.account-menu-item {
    display: flex;
    min-height: 44px;
    align-items: center;
    gap: .75rem;
    border-radius: .75rem;
    padding: .625rem .75rem;
    text-align: left;
    font-size: .875rem;
    color: var(--ink);
    transition: background-color 150ms ease, color 150ms ease, transform 150ms ease;
}
.account-menu-item:hover { background: var(--surface-2); }
.account-menu-item:active { transform: translateY(1px); }
.account-menu-item:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.account-menu-item--danger { color: var(--danger); }
.menu-fade-enter-active, .menu-fade-leave-active { transition: transform 150ms ease; }
.menu-fade-enter-from, .menu-fade-leave-to { transform: translateY(-4px); }
@media (prefers-reduced-motion: reduce) {
    .menu-fade-enter-active, .menu-fade-leave-active { transition: none; }
}
</style>
