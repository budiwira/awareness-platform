<script setup>
import { computed, nextTick, ref, onBeforeUnmount, onMounted, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import ToastRegion from '@/Components/ToastRegion.vue';
import { useToast } from '@/Composables/useToast';

defineProps({ title: { type: String, default: 'Dashboard' } });

const page = usePage();
const toast = useToast();
const user = computed(() => page.props.auth?.user);
const unread = computed(() => page.props.unread ?? 0);
watch(() => page.props.flash?.success, message => { if (message) toast.success(message); }, { immediate: true });
watch(() => page.props.flash?.error, message => { if (message) toast.error(message); }, { immediate: true });
const lifecycle = computed(() => page.props.trial_lifecycle);
const lifecycleBanner = computed(() => {
    if (user.value?.role !== 'tenant_admin' || lifecycle.value?.subscription_type !== 'trial') return null;
    if (lifecycle.value.pending_request) {
        return {
            variant: 'info',
            text: `Permintaan paket ${lifecycle.value.pending_request.package_name} sedang ditinjau.`,
            action: 'Lihat status permintaan',
        };
    }
    if (lifecycle.value.lifecycle_state === 'expired') {
        return {
            variant: 'danger',
            text: 'Free Trial telah berakhir. Data organisasi tetap tersimpan.',
            action: 'Lihat paket & ajukan upgrade',
        };
    }
    const days = lifecycle.value.days_remaining;
    if (days === null || days > 7) return null;
    if (days <= 1) return { variant: 'danger', text: days === 0 ? 'Free Trial berakhir hari ini.' : 'Free Trial berakhir besok.', action: 'Ajukan paket' };
    if (days <= 3) return { variant: 'warning', text: `Free Trial berakhir dalam ${days} hari. Ajukan upgrade untuk menghindari jeda akses.`, action: 'Ajukan paket' };
    return { variant: 'info', text: `Free Trial berakhir dalam ${days} hari. Tinjau paket agar akses tetap berjalan.`, action: 'Lihat paket' };
});
const showMobileNav = ref(false);
const mobileNavTrigger = ref(null);
const mobileNavClose = ref(null);
const mobileNavPanel = ref(null);
let returnFocusElement = null;
let desktopMediaQuery;

const syncNavigationWithBreakpoint = (event) => {
    if (event.matches) {
        closeMobileNav(false);
    }
};

const openMobileNav = async (event) => {
    returnFocusElement = event.currentTarget;
    showMobileNav.value = true;
    await nextTick();
    mobileNavClose.value?.focus();
};

const closeMobileNav = (restoreFocus = true) => {
    if (!showMobileNav.value) return;

    showMobileNav.value = false;
    if (restoreFocus) {
        nextTick(() => returnFocusElement?.focus());
    }
};

const handleMobileNavKeydown = (event) => {
    if (!showMobileNav.value) return;

    if (event.key === 'Escape') {
        event.preventDefault();
        closeMobileNav();
        return;
    }

    if (event.key !== 'Tab') return;

    const focusable = [...(mobileNavPanel.value?.querySelectorAll(
        'a[href], button:not(:disabled), [tabindex]:not([tabindex="-1"])'
    ) ?? [])].filter(element => element.getClientRects().length);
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

const theme = ref('dark');

const toggleTheme = () => {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
};

onMounted(() => {
    const saved = localStorage.getItem('theme') || 'dark';
    theme.value = saved;
    document.documentElement.dataset.theme = saved;

    desktopMediaQuery = window.matchMedia('(min-width: 1024px)');
    syncNavigationWithBreakpoint(desktopMediaQuery);
    desktopMediaQuery.addEventListener('change', syncNavigationWithBreakpoint);
    document.addEventListener('keydown', handleMobileNavKeydown);
});

watch(showMobileNav, (isOpen) => {
    document.body.style.overflow = isOpen ? 'hidden' : '';
});

onBeforeUnmount(() => {
    desktopMediaQuery?.removeEventListener('change', syncNavigationWithBreakpoint);
    document.removeEventListener('keydown', handleMobileNavKeydown);
    document.body.style.overflow = '';
});

const initials = computed(() =>
    (user.value?.name ?? '?')
        .split(' ')
        .map((s) => s[0])
        .slice(0, 2)
        .join('')
        .toUpperCase()
);

const menus = computed(() => {
    const role = user.value?.role;
    const entitlements = page.props.entitlements;

    if (role === 'super_admin') {
        return [
            { section: 'Platform', items: [
                { label: 'Dashboard', route: 'platform.dashboard' },
                { label: 'Tenants', route: 'platform.tenants.index' },
                { label: 'Users', route: 'platform.users.index' },
            ]},
            { section: 'Operations', items: [
                { label: 'Reports', route: 'platform.reports' },
                { label: 'Packages', route: 'platform.packages.index' },
                { label: 'Billing Requests', route: 'platform.billing.requests' },
            ]},
            { section: 'Content', items: [
                { label: 'Kelola Course', route: 'platform.courses.index' },
                { label: 'Case Studies', route: 'platform.cases.index' },
                { label: 'CTF', route: 'platform.ctf.index' },
                { label: 'Tabletop Scenarios', route: 'platform.ttx.scenarios.index' },
            ]},
        ];
    }

    if (role === 'tenant_admin') {
        return [
            { section: 'Organisasi', items: [
                { label: 'Dashboard', route: 'tenant.dashboard' },
                { label: 'Pengguna', route: 'tenant.users.index' },
                { label: 'Penugasan Course', route: 'tenant.course-assignments.index' },
                { label: 'Course Perlu Perhatian', route: 'tenant.course-assignments.needs-attention' },
            ]},
            { section: 'Simulasi', items: [
                { label: 'Phishing', route: 'tenant.phishing.index', locked: !entitlements?.features?.includes('phishing') },
                { label: 'Tabletop — Sessions', route: 'tenant.ttx.sessions.index', locked: !entitlements?.features?.includes('ttx') },
            ]},
            { section: 'Analitik', items: [
                { label: 'Laporan', route: 'tenant.reports' },
            ]},
            { section: 'Langganan', items: [
                { label: 'Langganan', route: 'tenant.billing.index' },
            ]},
            { section: 'Kompatibilitas', items: [
                { label: 'Training Legacy', route: 'tenant.assignments.index' },
            ]},
        ];
    }

    return [
        { section: 'Belajar', items: [
            { label: 'Dashboard', route: 'user.dashboard' },
            { label: 'Course Saya', route: 'user.courses.index' },
            { label: 'Case Studies', route: 'user.cases.index', locked: !entitlements?.features?.includes('case_studies') },
            { label: 'CTF', route: 'user.ctf.index', locked: !entitlements?.features?.includes('ctf') },
            { label: 'Tabletop — My Exercises', route: 'user.ttx.index', locked: !entitlements?.features?.includes('ttx') },
        ]},
        { section: 'Progress', items: [
            { label: 'Skor Saya', route: 'user.score' },
            { label: 'Badge', route: 'user.badges.index' },
            { label: 'Leaderboard', route: 'user.leaderboard.index' },
        ]},
        { section: 'Kompatibilitas', items: [
            { label: 'Training Legacy', route: 'user.training.index' },
        ]},
    ];
});

const isActive = (item) => {
    if (!item.route) return false;
    const path = route(item.route).replace(/^https?:\/\/[^/]+/, '');
    const matches = page.url === path || page.url.startsWith(path + '/');
    if (!matches) return false;
    
    // Longest-prefix wins: hitung semua item yang cocok, aktifkan yang path-nya terpanjang
    const allMatches = menus.value.flatMap(g => g.items).filter(it => {
        if (!it.route) return false;
        const p = route(it.route).replace(/^https?:\/\/[^/]+/, '');
        return page.url === p || page.url.startsWith(p + '/');
    });
    
    if (allMatches.length === 0) return false;
    const longest = allMatches.reduce((max, it) => {
        const p = route(it.route).replace(/^https?:\/\/[^/]+/, '');
        return p.length > route(max.route).replace(/^https?:\/\/[^/]+/, '').length ? it : max;
    });
    
    return item.route === longest.route;
};

const logout = () => router.post(route('logout'));
</script>

<template>
    <div class="min-h-screen w-full min-w-0 flex bg-app">
        <!-- Sidebar desktop -->
        <aside class="hidden lg:flex lg:flex-col w-64 shrink-0" style="background: var(--sidebar)">
            <div class="flex items-center gap-3 px-6 h-16 border-b b-line">
                <div class="w-9 h-9 rounded-xl flex items-center justify-center font-display font-bold" style="background: var(--brand-soft); color: var(--brand-chip-text)">SA</div>
                <div>
                    <div class="font-display font-semibold leading-tight t-ink">Awareness</div>
                    <div class="text-[11px] t-muted">Security Platform</div>
                </div>
            </div>

            <nav class="flex-1 overflow-y-auto px-4 py-6 space-y-6">
                <div v-for="group in menus" :key="group.section">
                    <div class="px-3 mb-2 text-[11px] font-semibold uppercase tracking-wider t-muted">
                        {{ group.section }}
                    </div>
                    <div class="space-y-1">
                        <Link
                            v-for="item in group.items"
                            :key="item.route"
                            :href="route(item.route)"
                            class="relative flex min-h-[44px] items-center gap-2 rounded-full px-3 py-2 text-sm transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                            :class="isActive(item) ? 'font-medium' : ''"
                            :aria-current="isActive(item) ? 'page' : undefined"
                            :style="isActive(item) ? 'background: var(--brand-soft); color: var(--ink); box-shadow: var(--glow)' : 'color: var(--muted)'"
                            @mouseenter="!isActive(item) && ($event.currentTarget.style.background = 'var(--surface)', $event.currentTarget.style.color = 'var(--ink)')"
                            @mouseleave="!isActive(item) && ($event.currentTarget.style.background = '', $event.currentTarget.style.color = '')"
                        >
                            <span class="flex-1">{{ item.label }}</span>
                            <svg v-if="item.locked" class="w-4 h-4" style="color: var(--warn)" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                        </Link>
                    </div>
                </div>
            </nav>

            <div class="px-6 py-4 border-t b-line text-[11px] t-muted">
                {{ user?.tenant_name ?? 'Platform Operations' }}
            </div>
        </aside>

        <!-- Mobile slide-over -->
        <div v-if="showMobileNav" class="fixed inset-0 z-40 lg:hidden">
            <div class="absolute inset-0" style="background: var(--backdrop)" aria-hidden="true" @click="closeMobileNav()"></div>
            <aside id="mobile-navigation" ref="mobileNavPanel" class="absolute inset-y-0 left-0 flex w-72 flex-col" style="background: var(--sidebar)" role="dialog" aria-modal="true" aria-labelledby="mobile-navigation-title">
                <div class="flex items-center justify-between px-6 h-16 border-b b-line">
                    <div id="mobile-navigation-title" class="font-display font-semibold t-ink">Awareness</div>
                    <button ref="mobileNavClose" type="button" class="min-h-[44px] min-w-[44px] rounded-lg p-2 t-muted transition-colors hover:bg-surface2 hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" aria-label="Tutup menu navigasi" @click="closeMobileNav()">
                        <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
                <nav class="flex-1 overflow-y-auto px-4 py-6 space-y-6">
                    <div v-for="group in menus" :key="group.section">
                        <div class="px-3 mb-2 text-[11px] font-semibold uppercase tracking-wider t-muted">
                            {{ group.section }}
                        </div>
                        <div class="space-y-1">
                            <Link
                                v-for="item in group.items"
                                :key="item.route"
                                :href="route(item.route)"
                                class="flex min-h-[44px] items-center gap-2 rounded-full px-3 py-2 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                                :class="isActive(item) ? 'font-medium' : ''"
                                :aria-current="isActive(item) ? 'page' : undefined"
                                :style="isActive(item) ? 'background: var(--brand-soft); color: var(--ink)' : 'color: var(--muted)'"
                                @click="closeMobileNav(false)"
                            >
                                <span class="flex-1">{{ item.label }}</span>
                                <svg v-if="item.locked" class="w-4 h-4" style="color: var(--warn)" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                                </svg>
                            </Link>
                        </div>
                    </div>
                </nav>
            </aside>
        </div>

        <!-- Konten -->
        <div class="flex-1 flex flex-col min-w-0">
            <header class="h-16 min-w-0 flex items-center justify-between gap-3 px-4 sm:px-6 sticky top-0 z-30 backdrop-blur relative" style="background: var(--header)">
                <div class="flex min-w-0 items-center gap-3">
                    <button ref="mobileNavTrigger" type="button" class="lg:hidden min-h-[44px] min-w-[44px] rounded-lg p-2 t-muted transition-colors hover:bg-surface2 hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" aria-label="Buka menu navigasi" aria-controls="mobile-navigation" :aria-expanded="showMobileNav" @click="openMobileNav">
                        <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                    </button>
                    <div class="truncate font-display text-lg font-bold t-ink">{{ title }}</div>
                </div>

                <div class="flex shrink-0 items-center gap-3 sm:gap-4">
                    <button
                        @click="toggleTheme"
                        class="min-h-[44px] min-w-[44px] rounded-lg transition-colors t-muted hover:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                        aria-label="Ganti tema"
                        title="Ganti tema"
                        @mouseenter="$event.currentTarget.style.color = 'var(--ink)'"
                        @mouseleave="$event.currentTarget.style.color = ''"
                    >
                        <svg v-if="theme === 'dark'" xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z" />
                        </svg>
                        <svg v-else xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                        </svg>
                    </button>

                    <Link :href="route('notifications.index')" class="relative flex min-h-[44px] min-w-[44px] items-center justify-center rounded-lg t-muted transition-colors hover:bg-surface2 hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" aria-label="Buka notifikasi" @mouseenter="$event.currentTarget.style.color = 'var(--ink)'" @mouseleave="$event.currentTarget.style.color = ''">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                        </svg>
                        <span
                            v-if="unread > 0"
                            class="absolute -top-1.5 -right-1.5 text-[10px] font-bold rounded-full px-1.5 py-0.5"
                            style="background: var(--warn); color: var(--bg)"
                        >{{ unread }}</span>
                    </Link>

                    <span v-if="user?.tenant_name" class="badge chip-brand hidden sm:inline-flex">
                        {{ user.tenant_name }}
                    </span>

                    <div class="flex items-center gap-3">
                        <div 
                            v-if="user?.avatar_path"
                            class="w-8 h-8 rounded-full ring-2 overflow-hidden bg-cover bg-center"
                            :style="{ backgroundImage: `url(/storage/${user.avatar_path})`, ringColor: 'var(--brand)' }"
                        ></div>
                        <div 
                            v-else
                            class="w-8 h-8 rounded-full text-xs font-bold flex items-center justify-center ring-2" 
                            style="background: var(--brand); color: var(--white); ring-color: var(--brand)"
                        >
                            {{ initials }}
                        </div>
                        <div class="hidden sm:block leading-tight">
                            <div class="text-sm font-medium t-ink">{{ user?.name }}</div>
                            <div class="text-[11px] t-muted">{{ user?.role_label }}</div>
                        </div>
                    </div>

                    <button class="transition-colors t-muted" title="Keluar" @click="logout" @mouseenter="$event.currentTarget.style.color = 'var(--danger)'" @mouseleave="$event.currentTarget.style.color = ''">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                        </svg>
                    </button>
                </div>

                <div class="beam absolute bottom-0 left-0 right-0"></div>
            </header>

            <div
                v-if="lifecycleBanner"
                class="mx-4 mt-4 flex flex-col gap-3 rounded-xl border px-4 py-3 sm:mx-6 sm:flex-row sm:items-center sm:justify-between lg:mx-8"
                :class="lifecycleBanner.variant === 'danger' ? 'badge-danger' : lifecycleBanner.variant === 'warning' ? 'badge-warn' : 'chip-brand'"
                :role="lifecycleBanner.variant === 'danger' ? 'alert' : 'status'"
                aria-live="polite"
            >
                <span class="text-sm font-medium">{{ lifecycleBanner.text }}</span>
                <Link
                    :href="route('tenant.billing.index')"
                    class="inline-flex min-h-[44px] shrink-0 items-center justify-center rounded-full border border-current px-4 py-2 text-sm font-semibold transition hover:bg-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                >{{ lifecycleBanner.action }}</Link>
            </div>

            <main class="min-w-0 flex-1 p-4 sm:p-6 lg:p-8">
                <slot />
            </main>
        </div>

        <ToastRegion />
    </div>
</template>
