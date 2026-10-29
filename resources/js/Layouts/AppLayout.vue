<script setup>
import { computed, ref, onBeforeUnmount, onMounted, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import LearnerUserMenu from '@/Components/LearnerUserMenu.vue';
import NavigationDrawer from '@/Components/NavigationDrawer.vue';
import ToastRegion from '@/Components/ToastRegion.vue';
import { useToast } from '@/Composables/useToast';

defineProps({ title: { type: String, default: 'Dashboard' } });

const page = usePage();
const toast = useToast();
const user = computed(() => page.props.auth?.user);
const isLearner = computed(() => user.value?.role === 'user');
const surface = computed(() => user.value?.role === 'super_admin' ? 'platform' : 'default');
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
const showNavigation = ref(false);
let desktopMediaQuery;
let themeMediaQuery;

const syncNavigationWithBreakpoint = (event) => {
    if (event.matches && !isLearner.value) closeNavigation();
};

const openNavigation = () => { showNavigation.value = true; };
const closeNavigation = () => { showNavigation.value = false; };
const theme = ref('light');

const toggleTheme = () => {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
};

onMounted(() => {
    themeMediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const saved = localStorage.getItem('theme');
    theme.value = saved ?? (themeMediaQuery.matches ? 'dark' : 'light');
    document.documentElement.dataset.theme = theme.value;

    themeMediaQuery.addEventListener('change', syncThemeWithSystem);

    desktopMediaQuery = window.matchMedia('(min-width: 1024px)');
    syncNavigationWithBreakpoint(desktopMediaQuery);
    desktopMediaQuery.addEventListener('change', syncNavigationWithBreakpoint);
});

const syncThemeWithSystem = (event) => {
    if (localStorage.getItem('theme')) return;
    theme.value = event.matches ? 'dark' : 'light';
    document.documentElement.dataset.theme = theme.value;
};

onBeforeUnmount(() => {
    desktopMediaQuery?.removeEventListener('change', syncNavigationWithBreakpoint);
    themeMediaQuery?.removeEventListener('change', syncThemeWithSystem);
});

const initials = computed(() =>
    (user.value?.name ?? '?')
        .split(' ')
        .map((s) => s[0])
        .slice(0, 2)
        .join('')
        .toUpperCase()
);

const navIcons = {
    dashboard: ['M3 12l9-9 9 9', 'M5 10v10h14V10', 'M9 20v-6h6v6'],
    tenants: ['M4 21V7l8-4 8 4v14', 'M8 10h.01M8 14h.01M8 18h.01M12 10h.01M12 14h.01M12 18h.01M16 10h.01M16 14h.01M16 18h.01'],
    users: ['M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2', 'M9 11a4 4 0 100-8 4 4 0 000 8z', 'M22 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75'],
    reports: ['M4 19V9M10 19V5M16 19v-7M22 19H2'],
    packages: ['M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z', 'M3.27 6.96L12 12l8.73-5.04M12 22V12'],
    billing: ['M3 6h18M5 10h14v9H5z', 'M8 15h3'],
    content: ['M4 5a2 2 0 012-2h12a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2z', 'M8 7h8M8 11h8M8 15h5'],
    courses: ['M4 19.5A2.5 2.5 0 016.5 17H20', 'M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z'],
    paths: ['M5 4h4v4H5zM15 16h4v4h-4z', 'M9 6h3a4 4 0 014 4v6M8 18h7'],
    cases: ['M9 5V3h6v2M4 7h16v13H4z', 'M4 11h16'],
    ctf: ['M5 3v18M5 4h12l-2 4 2 4H5'],
    tabletop: ['M3 7h18M5 7l1 13h12l1-13M9 11v5M15 11v5', 'M8 7l1-3h6l1 3'],
    score: ['M4 19V9M10 19V5M16 19v-7M22 19H2'],
    badge: ['M12 15a6 6 0 100-12 6 6 0 000 12z', 'M8.5 14.5L7 22l5-3 5 3-1.5-7.5'],
    certificate: ['M12 15a6 6 0 100-12 6 6 0 000 12z', 'M8.5 14.5L7 22l5-3 5 3-1.5-7.5'],
    history: ['M3 12a9 9 0 109-9 9.8 9.8 0 00-6.4 2.5L3 8', 'M3 3v5h5M12 7v5l3 2'],
    leaderboard: ['M8 21h8M12 17v4M7 4h10v5a5 5 0 01-10 0V4z', 'M7 6H4v1a4 4 0 004 4M17 6h3v1a4 4 0 01-4 4'],
    legacy: ['M3 12a9 9 0 109-9 9.8 9.8 0 00-6.4 2.5L3 8', 'M3 3v5h5M12 7v5l3 2'],
};

const menus = computed(() => {
    const role = user.value?.role;
    const entitlements = page.props.entitlements;

    if (role === 'super_admin') {
        return [
            { section: 'Platform', items: [
                { label: 'Dashboard', route: 'platform.dashboard', icon: 'dashboard' },
                { label: 'Tenants', route: 'platform.tenants.index', icon: 'tenants' },
                { label: 'Platform Users', route: 'platform.users.index', icon: 'users' },
                { label: 'Reports', route: 'platform.reports', icon: 'reports' },
                { label: 'Packages', route: 'platform.packages.index', icon: 'packages' },
                { label: 'Billing Requests', route: 'platform.billing.requests', icon: 'billing' },
            ]},
            { section: 'Content', collapsible: true, icon: 'content', items: [
                { label: 'Courses', route: 'platform.courses.index', icon: 'courses' },
                { label: 'Learning Paths', route: 'platform.learning-paths.index', icon: 'paths' },
                { label: 'CTF', route: 'platform.ctf.index', icon: 'ctf' },
                { label: 'Tabletop Scenarios', route: 'platform.ttx.scenarios.index', icon: 'tabletop' },
            ]},
        ];
    }

    if (role === 'tenant_admin') {
        return [
            { section: 'Organisasi', items: [
                { label: 'Dashboard', route: 'tenant.dashboard' },
                { label: 'Pengguna', route: 'tenant.users.index' },
                { label: 'Organisasi', route: 'tenant.organization.index' },
                { label: 'Penugasan Course', route: 'tenant.course-assignments.index' },
                { label: 'Course Perlu Perhatian', route: 'tenant.course-assignments.needs-attention' },
            ]},
            { section: 'Simulasi', items: [
                { label: 'Phishing', route: 'tenant.phishing.index', locked: !entitlements?.features?.includes('phishing') },
                { label: 'CTF Events', route: 'tenant.ctf.events.index', activePrefix: '/tenant/ctf/events', locked: !entitlements?.features?.includes('ctf') },
                { label: 'Tabletop', route: 'tenant.ttx.sessions.index', activePrefix: '/tenant/ttx', locked: !entitlements?.features?.includes('ttx') },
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
        { section: 'Utama', visuallyHiddenSection: true, items: [
            { label: 'Dashboard', route: 'user.dashboard', icon: 'dashboard' },
        ]},
        { section: 'Pembelajaran', items: [
            { label: 'Pembelajaran Saya', route: 'user.courses.index', icon: 'courses' },
            { label: 'Program Saya', route: 'user.programs.index', icon: 'paths' },
        ]},
        { section: 'Latihan', items: [
            { label: 'Studi Kasus', route: 'user.cases.index', icon: 'cases', locked: !entitlements?.features?.includes('case_studies') },
            { label: 'CTF', route: 'user.ctf.index', icon: 'ctf', locked: !entitlements?.features?.includes('ctf') },
            { label: 'CTF Events Saya', route: 'user.ctf.events.index', activePrefix: '/me/ctf/events', icon: 'ctf', locked: !entitlements?.features?.includes('ctf') },
            { label: 'Tabletop', route: 'user.ttx.index', icon: 'tabletop', locked: !entitlements?.features?.includes('ttx') },
        ]},
        { section: 'Progres', items: [
            { label: 'Sertifikat', route: 'user.certificates.index', icon: 'certificate' },
            { label: 'Riwayat Pembelajaran', route: 'user.learning-history.index', icon: 'history' },
            { label: 'Skor Saya', route: 'user.score', icon: 'score' },
            { label: 'Badge', route: 'user.badges.index', icon: 'badge' },
            { label: 'Leaderboard', route: 'user.leaderboard.index', icon: 'leaderboard' },
        ]},
        ...(page.props.legacy_learning?.has_records ? [
            { section: 'Kompatibilitas', subdued: true, items: [
                { label: 'Training Legacy', route: 'user.training.index', icon: 'legacy' },
            ]},
        ] : []),
    ];
});

const currentPath = computed(() => page.url.split(/[?#]/, 1)[0]);
const itemPath = (item) => route(item.route).replace(/^https?:\/\/[^/]+/, '');

const isActive = (item) => {
    if (!item.route) return false;
    const path = itemPath(item);
    const matches = item.activePrefix
        ? currentPath.value === item.activePrefix || currentPath.value.startsWith(item.activePrefix + '/')
        : currentPath.value === path || currentPath.value.startsWith(path + '/');
    if (!matches) return false;

    // Longest-prefix wins: hitung semua item yang cocok, aktifkan yang path-nya terpanjang
    const allMatches = menus.value.flatMap(g => g.items).filter(it => {
        if (!it.route) return false;
        const p = it.activePrefix ?? itemPath(it);
        return currentPath.value === p || currentPath.value.startsWith(p + '/');
    });

    if (allMatches.length === 0) return false;
    const longest = allMatches.reduce((max, it) => {
        const candidatePath = it.activePrefix ?? itemPath(it);
        const maximumPath = max.activePrefix ?? itemPath(max);
        return candidatePath.length > maximumPath.length ? it : max;
    });

    return item.route === longest.route;
};

const expandedGroups = ref({ Content: false });
const groupHasActiveItem = (group) => group.items.some(isActive);
const isGroupExpanded = (group) => !group.collapsible || expandedGroups.value[group.section] === true;
const toggleGroup = (group) => {
    expandedGroups.value[group.section] = !isGroupExpanded(group);
};

watch(
    [() => page.url, () => user.value?.role],
    () => menus.value.forEach(group => {
        if (group.collapsible && groupHasActiveItem(group)) expandedGroups.value[group.section] = true;
    }),
    { immediate: true }
);

watch(() => page.url, closeNavigation);

const logout = () => router.post(route('logout'));
</script>

<template>
    <div class="app-shell min-h-screen w-full min-w-0 flex" :data-surface="surface">
        <!-- Sidebar desktop -->
        <aside v-if="!isLearner" class="hidden lg:flex lg:flex-col w-64 shrink-0" style="background: var(--shell-sidebar-bg)">
            <div class="flex items-center gap-3 px-6 h-16 border-b b-line">
                <div class="w-9 h-9 rounded-xl flex items-center justify-center font-display font-bold" style="background: var(--nav-active-bg); color: var(--nav-active-text)">SA</div>
                <div>
                    <div class="font-display font-semibold leading-tight t-ink">SecurAware</div>
                    <div class="text-[11px] t-muted">Security Platform</div>
                </div>
            </div>

            <nav class="flex-1 overflow-y-auto px-4 py-6 space-y-6">
                <div v-for="group in menus" :key="group.section">
                    <button
                        v-if="group.collapsible"
                        type="button"
                        class="app-nav-group-toggle mb-2 flex min-h-[44px] w-full items-center gap-3 rounded-xl px-3 py-2 text-sm font-semibold transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-text)] focus-visible:ring-offset-2"
                        :class="groupHasActiveItem(group) ? 'has-active-child' : ''"
                        :aria-expanded="isGroupExpanded(group)"
                        :aria-controls="`desktop-${group.section.toLowerCase()}-navigation`"
                        @click="toggleGroup(group)"
                    >
                        <svg class="h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path v-for="path in navIcons[group.icon]" :key="path" stroke-linecap="round" stroke-linejoin="round" :d="path" />
                        </svg>
                        <span class="flex-1 text-left">{{ group.section }}</span>
                        <svg class="h-4 w-4 shrink-0 transition-transform duration-150" :class="isGroupExpanded(group) ? 'rotate-180' : ''" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
                        </svg>
                    </button>
                    <div v-else :class="['px-3 mb-2 text-[11px] font-semibold uppercase tracking-wider t-muted', group.visuallyHiddenSection ? 'sr-only' : '']">
                        {{ group.section }}
                    </div>
                    <div v-show="isGroupExpanded(group)" :id="`desktop-${group.section.toLowerCase()}-navigation`" class="space-y-1">
                        <Link
                            v-for="item in group.items"
                            :key="item.route"
                            :href="route(item.route)"
                            class="app-nav-item relative flex min-h-[44px] items-center gap-3 rounded-xl px-3 py-2 text-sm transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-text)] focus-visible:ring-offset-2"
                            :class="[isActive(item) ? 'is-active font-medium' : '', group.collapsible ? 'pl-5' : '', group.subdued ? 'text-xs' : '']"
                            :aria-current="isActive(item) ? 'page' : undefined"
                        >
                            <svg v-if="item.icon" class="h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                <path v-for="path in navIcons[item.icon]" :key="path" stroke-linecap="round" stroke-linejoin="round" :d="path" />
                            </svg>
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

        <NavigationDrawer :show="showNavigation" labelledby="navigation-drawer-title" @close="closeNavigation">
            <template #header="{ close }">
                <div class="flex h-16 items-center justify-between border-b b-line px-5">
                    <div class="flex min-w-0 items-center gap-3">
                        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl font-display font-bold" style="background: var(--nav-active-bg); color: var(--nav-active-text)">SA</div>
                        <div class="min-w-0">
                            <div id="navigation-drawer-title" class="truncate font-display font-semibold leading-tight t-ink">SecurAware</div>
                            <div class="text-[11px] t-muted">{{ isLearner ? 'Ruang Belajar' : 'Security Platform' }}</div>
                        </div>
                    </div>
                    <button type="button" data-navigation-close class="min-h-[44px] min-w-[44px] rounded-xl p-2 t-muted transition-colors duration-150 hover:bg-surface2 hover:t-ink active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" aria-label="Tutup menu navigasi" @click="close">
                        <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
            </template>

            <nav class="flex-1 space-y-6 overflow-y-auto px-4 py-6" aria-label="Navigasi utama">
                <div v-for="group in menus" :key="group.section" :class="group.subdued ? 'border-t b-line pt-5' : ''">
                    <button
                        v-if="group.collapsible"
                        type="button"
                        class="app-nav-group-toggle mb-2 flex min-h-[44px] w-full items-center gap-3 rounded-xl px-3 py-2 text-sm font-semibold transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-text)] focus-visible:ring-offset-2"
                        :class="groupHasActiveItem(group) ? 'has-active-child' : ''"
                        :aria-expanded="isGroupExpanded(group)"
                        :aria-controls="`drawer-${group.section.toLowerCase()}-navigation`"
                        @click="toggleGroup(group)"
                    >
                        <svg class="h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path v-for="path in navIcons[group.icon]" :key="path" stroke-linecap="round" stroke-linejoin="round" :d="path" /></svg>
                        <span class="flex-1 text-left">{{ group.section }}</span>
                        <svg class="h-4 w-4 shrink-0 transition-transform duration-150" :class="isGroupExpanded(group) ? 'rotate-180' : ''" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" /></svg>
                    </button>
                    <div v-else :class="['mb-2 px-3 text-[11px] font-semibold uppercase tracking-wider t-muted', group.visuallyHiddenSection ? 'sr-only' : '']">{{ group.section }}</div>
                    <div v-show="isGroupExpanded(group)" :id="`drawer-${group.section.toLowerCase()}-navigation`" class="space-y-1">
                        <Link
                            v-for="item in group.items"
                            :key="item.route"
                            :href="route(item.route)"
                            class="app-nav-item flex min-h-[44px] items-center gap-3 rounded-xl px-3 py-2 text-sm transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-text)] focus-visible:ring-offset-2"
                            :class="[isActive(item) ? 'is-active font-semibold' : '', group.collapsible ? 'pl-5' : '', group.subdued ? 'text-xs' : '']"
                            :aria-current="isActive(item) ? 'page' : undefined"
                            @click="closeNavigation"
                        >
                            <svg v-if="item.icon" class="h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path v-for="path in navIcons[item.icon]" :key="path" stroke-linecap="round" stroke-linejoin="round" :d="path" /></svg>
                            <span class="flex-1">{{ item.label }}</span>
                            <span v-if="isActive(item)" class="h-2 w-2 rounded-full bg-current" aria-hidden="true" />
                            <svg v-if="item.locked" class="h-4 w-4" style="color: var(--warn)" aria-label="Fitur tidak tersedia pada paket ini" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
                        </Link>
                    </div>
                </div>
            </nav>
            <div v-if="isLearner && user?.tenant_name" class="border-t b-line px-6 py-4 text-xs t-muted">{{ user.tenant_name }}</div>
        </NavigationDrawer>

        <!-- Konten -->
        <div class="flex-1 flex flex-col min-w-0">
            <header class="h-16 min-w-0 flex items-center justify-between gap-3 px-4 sm:px-6 sticky top-0 z-30 backdrop-blur relative" style="background: var(--shell-topbar-bg)">
                <div class="flex min-w-0 items-center gap-3">
                    <button type="button" :class="['min-h-[44px] min-w-[44px] rounded-xl p-2 t-muted transition-colors duration-150 hover:bg-surface2 hover:t-ink active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2', isLearner ? '' : 'lg:hidden']" aria-label="Buka menu navigasi" aria-controls="navigation-drawer" :aria-expanded="showNavigation" @click="openNavigation">
                        <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                    </button>
                    <template v-if="isLearner">
                        <div class="flex items-center gap-2">
                            <div class="flex h-8 w-8 items-center justify-center rounded-xl text-xs font-display font-bold" style="background: var(--nav-active-bg); color: var(--nav-active-text)">SA</div>
                            <div class="font-display text-base font-bold t-ink sm:text-lg">SecurAware</div>
                        </div>
                        <div class="hidden h-6 w-px bg-[var(--line)] sm:block" aria-hidden="true" />
                        <div class="hidden truncate text-sm font-medium t-muted sm:block">{{ title }}</div>
                    </template>
                    <div v-else class="truncate font-display text-lg font-bold t-ink">{{ title }}</div>
                </div>

                <div class="flex shrink-0 items-center gap-1 sm:gap-2">
                    <button
                        v-if="!isLearner"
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

                    <span v-if="!isLearner && user?.tenant_name" class="tenant-badge badge chip-brand">
                        {{ user.tenant_name }}
                    </span>

                    <div v-if="!isLearner" class="flex items-center gap-3">
                        <div 
                            v-if="user?.avatar_path"
                            class="w-8 h-8 rounded-full ring-2 overflow-hidden bg-cover bg-center"
                            :style="{ backgroundImage: `url(/storage/${user.avatar_path})`, ringColor: 'var(--brand)' }"
                        ></div>
                        <div 
                            v-else
                            class="w-8 h-8 rounded-full text-xs font-bold flex items-center justify-center ring-2" 
                            style="background: var(--identity-accent-bg); color: var(--identity-accent-fg); ring-color: var(--brand)"
                        >
                            {{ initials }}
                        </div>
                        <div class="hidden md:block leading-tight">
                            <div class="text-sm font-medium t-ink">{{ user?.name }}</div>
                            <div class="text-[11px] t-muted">{{ user?.role_label }}</div>
                        </div>
                    </div>

                    <button v-if="!isLearner" class="min-h-[44px] min-w-[44px] rounded-lg transition-colors t-muted hover:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 active:translate-y-px" type="button" aria-label="Keluar" title="Keluar" @click="logout" @mouseenter="$event.currentTarget.style.color = 'var(--danger)'" @mouseleave="$event.currentTarget.style.color = ''">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                        </svg>
                    </button>

                    <LearnerUserMenu v-if="isLearner" :user="user" :initials="initials" :theme="theme" @toggle-theme="toggleTheme" @logout="logout" />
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

            <main :class="['min-w-0 flex-1 p-4 sm:p-6 lg:p-8', isLearner ? 'mx-auto w-full max-w-7xl fade-in' : '']">
                <slot />
            </main>
        </div>

        <ToastRegion />
    </div>
</template>

<style scoped>
@media (max-width: 767px) {
    .tenant-badge {
        display: none;
    }
}
</style>

