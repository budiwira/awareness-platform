<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    dashboard: { type: Object, default: null },
    error: { type: String, default: null },
});

const page = usePage();
const userName = computed(() => page.props.auth?.user?.name?.split(' ')[0] ?? 'Learner');
const legacyLearning = computed(() => page.props.legacy_learning ?? { has_active: false, has_history: false });
const entitledFeatures = computed(() => page.props.entitlements?.features ?? []);
const isLoading = ref(false);
const stopStart = router.on('start', () => { isLoading.value = true; });
const stopFinish = router.on('finish', () => { isLoading.value = false; });

onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const formatDate = value => new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
}).format(new Date(value));

const primaryDomainLabel = computed(() => ({
    course: 'Course',
    ctf_event: 'Security Labs (CTF)',
    tabletop: 'Tabletop',
    legacy: 'Training Legacy',
    none: 'Aktivitas berikutnya',
}[props.dashboard?.primary_action?.kind] ?? 'Aktivitas berikutnya'));

const primaryActionAriaLabel = computed(() => {
    const action = props.dashboard?.primary_action;
    return action?.action_label && action?.title ? `${action.action_label} untuk ${action.title}` : undefined;
});

const securityDomains = computed(() => {
    if (!props.dashboard) return [];

    return [
        entitledFeatures.value.includes('ctf') ? {
            key: 'ctf',
            label: 'Security Labs (CTF)',
            emptyMessage: 'Belum ada CTF Event yang memerlukan tindakan.',
            emptyActionLabel: 'Buka Security Labs',
            emptyActionUrl: route('user.ctf.index'),
            activity: props.dashboard.security_activities.ctf,
        } : null,
        entitledFeatures.value.includes('ttx') ? {
            key: 'tabletop',
            label: 'Tabletop',
            emptyMessage: 'Belum ada sesi Tabletop yang ditugaskan.',
            emptyActionLabel: 'Lihat Tabletop',
            emptyActionUrl: route('user.ttx.index'),
            activity: props.dashboard.security_activities.tabletop,
        } : null,
    ].filter(Boolean);
});

const gainDisplay = computed(() => {
    const gain = props.dashboard?.learning_outcome?.learning_gain;
    if (gain === null || gain === undefined) return 'Belum tersedia';
    return gain > 0 ? `+${gain}` : `${gain}`;
});

const gainState = computed(() => {
    const gain = props.dashboard?.learning_outcome?.learning_gain;
    if (gain === null || gain === undefined) return 'Belum ada hasil Posttest terbaik untuk dibandingkan.';
    if (gain > 0) return `Meningkat ${gain} poin persentase.`;
    if (gain < 0) return `Menurun ${Math.abs(gain)} poin persentase.`;
    return 'Tidak berubah dari baseline.';
});

const retry = () => router.reload({ only: ['dashboard', 'error'] });
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout title="Dashboard Saya">
        <div data-testid="learner-dashboard" class="mx-auto w-full max-w-6xl space-y-6 sm:space-y-8">
            <header class="dashboard-intro fade-in">
                <p class="text-sm font-semibold" style="color: var(--brand-contrast)">{{ dashboard?.tenant_name ?? 'SecurAware' }}</p>
                <h1 class="mt-1 break-words font-display text-3xl font-bold leading-tight t-ink sm:text-4xl">Selamat datang, {{ userName }}.</h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 t-muted sm:text-base">Fokus pada satu langkah berikutnya, lalu pantau hasil pembelajaran Anda.</p>
            </header>

            <div v-if="isLoading" data-testid="dashboard-loading" class="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(17rem,1fr)]" role="status" aria-live="polite" aria-label="Memuat Dashboard">
                <div class="card space-y-5 p-5 sm:p-7">
                    <div class="skeleton h-4 w-32 rounded-full" />
                    <div class="skeleton h-9 w-4/5 rounded-xl" />
                    <div class="skeleton h-5 w-3/5 rounded-lg" />
                    <div class="skeleton h-3 w-full rounded-full" />
                    <div class="skeleton h-11 w-full rounded-full sm:w-48" />
                </div>
                <div class="card space-y-4 p-5">
                    <div class="skeleton h-5 w-40 rounded-lg" />
                    <div v-for="item in 3" :key="item" class="skeleton h-16 rounded-xl" />
                </div>
                <span class="sr-only">Dashboard sedang dimuat.</span>
            </div>

            <section v-else-if="error || !dashboard" class="card flex flex-col items-start gap-4 p-6" role="alert" aria-labelledby="dashboard-error-title">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl badge-warn" aria-hidden="true">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                </div>
                <div>
                    <h2 id="dashboard-error-title" class="font-display text-xl font-semibold t-ink">Dashboard belum dapat dimuat</h2>
                    <p class="mt-1 text-sm leading-6 t-muted">{{ error ?? 'Terjadi kendala sementara. Silakan coba lagi.' }}</p>
                </div>
                <button type="button" class="btn btn-primary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" @click="retry">Coba lagi</button>
            </section>

            <template v-else>
                <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(17rem,1fr)]">
                    <div class="space-y-6">
                        <section aria-labelledby="primary-action-title">
                            <article data-testid="primary-action" class="primary-action-card card overflow-hidden">
                                <div class="primary-action-accent h-2" aria-hidden="true" />
                                <div class="p-5 sm:p-7">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">{{ primaryDomainLabel }}</p>
                                        <span :class="['paused', 'cooldown', 'needs_attention'].includes(dashboard.primary_action.state) ? 'status-paused' : 'status-ready'" class="badge">{{ dashboard.primary_action.status_label }}</span>
                                    </div>
                                    <h2 id="primary-action-title" class="mt-3 break-words font-display text-2xl font-bold leading-tight t-ink sm:text-3xl">{{ dashboard.primary_action.title }}</h2>

                                    <div v-if="dashboard.primary_action.contexts.length" class="mt-3 flex flex-wrap gap-2">
                                        <span v-for="context in dashboard.primary_action.contexts" :key="`${context.type}-${context.label}`" class="chip-brand rounded-full border px-3 py-1 text-xs font-medium">{{ context.type }} · {{ context.label }}</span>
                                    </div>

                                    <p v-if="dashboard.primary_action.next_step_label" class="mt-4 text-sm leading-6 t-muted">Langkah saat ini: <span class="font-semibold t-ink">{{ dashboard.primary_action.next_step_label }}</span></p>
                                    <p v-else-if="dashboard.primary_action.message" class="mt-4 max-w-2xl text-sm leading-6 t-muted">{{ dashboard.primary_action.message }}</p>
                                    <p v-if="dashboard.primary_action.authoritative_due_at" class="mt-3 text-sm t-muted">Tenggat: <span class="font-semibold tabular-nums t-ink">{{ formatDate(dashboard.primary_action.authoritative_due_at) }}</span></p>

                                    <div v-if="dashboard.primary_action.progress?.required_total > 0" class="mt-5">
                                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                                            <span class="t-muted">{{ dashboard.primary_action.progress.required_completed }} dari {{ dashboard.primary_action.progress.required_total }} materi wajib selesai</span>
                                            <span class="font-semibold tabular-nums t-ink">{{ dashboard.primary_action.progress.percentage }}%</span>
                                        </div>
                                        <div
                                            class="h-2 overflow-hidden rounded-full bg-surface2"
                                            role="progressbar"
                                            :aria-label="`Progres ${dashboard.primary_action.title}`"
                                            :aria-valuenow="dashboard.primary_action.progress.percentage"
                                            aria-valuemin="0"
                                            aria-valuemax="100"
                                            :aria-valuetext="`${dashboard.primary_action.progress.required_completed} dari ${dashboard.primary_action.progress.required_total} materi wajib selesai, ${dashboard.primary_action.progress.percentage} persen`"
                                        >
                                            <div class="progress-fill h-full rounded-full transition-[width] duration-150" :style="{ width: `${dashboard.primary_action.progress.percentage}%` }" />
                                        </div>
                                    </div>

                                    <p v-else-if="dashboard.primary_action.state === 'paused'" class="mt-5 inline-flex items-center gap-2 rounded-xl bg-surface2 px-3 py-2 text-sm font-semibold t-ink">
                                        <svg class="h-4 w-4" style="color: var(--brand-contrast)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" /></svg>
                                        {{ dashboard.primary_action.progress?.required_completed ?? 0 }} materi selesai dan tersimpan
                                    </p>

                                    <div v-if="dashboard.primary_action.action_url && dashboard.primary_action.state !== 'needs_attention'" class="mt-6">
                                        <Link :href="dashboard.primary_action.action_url" class="btn btn-primary min-h-[44px] w-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 sm:w-auto" :aria-label="primaryActionAriaLabel">
                                            {{ dashboard.primary_action.action_label }}
                                            <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                        </Link>
                                    </div>
                                </div>
                            </article>
                        </section>

                        <section v-if="dashboard.needs_attention.visible" data-testid="needs-attention" class="attention-card card p-5 sm:p-6" aria-labelledby="needs-attention-title">
                            <div class="flex items-start gap-3">
                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl badge-warn" aria-hidden="true">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--warn)">Perlu perhatian</p>
                                    <h2 id="needs-attention-title" class="mt-1 font-display text-xl font-bold t-ink">Tinjau status pembelajaran</h2>
                                    <p class="mt-2 text-sm leading-6 t-muted">{{ dashboard.needs_attention.message }}</p>
                                    <Link v-if="dashboard.needs_attention.recovery_action" :href="dashboard.needs_attention.recovery_action.url" class="btn btn-primary mt-4 min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" :aria-label="`${dashboard.needs_attention.recovery_action.label} untuk ${dashboard.primary_action.title}`">{{ dashboard.needs_attention.recovery_action.label }}</Link>
                                    <p v-else class="mt-3 text-sm font-medium t-ink" role="status">Belum ada tindakan mandiri yang tersedia. Progres Anda tetap tersimpan.</p>
                                </div>
                            </div>
                        </section>
                    </div>

                    <section data-testid="learning-outcome" class="card overflow-hidden" aria-labelledby="learning-outcome-title">
                        <div class="border-b b-line p-5">
                            <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Hasil pembelajaran</p>
                            <h2 id="learning-outcome-title" class="mt-1 font-display text-xl font-bold t-ink">Perkembangan Course</h2>
                            <p class="mt-2 text-xs leading-5 t-muted">Perubahan antara nilai baseline dan hasil Posttest terbaik.</p>
                        </div>
                        <dl class="divide-y divide-[var(--line)]">
                            <div class="p-5"><dt class="text-sm t-muted">Baseline Pretest</dt><dd class="mt-1 font-display text-2xl font-bold tabular-nums t-ink">{{ dashboard.learning_outcome.baseline_pretest_score ?? 'Belum tersedia' }}</dd></div>
                            <div class="p-5"><dt class="text-sm t-muted">Best Posttest</dt><dd class="mt-1 font-display text-2xl font-bold tabular-nums t-ink">{{ dashboard.learning_outcome.best_posttest_score ?? 'Belum tersedia' }}</dd></div>
                            <div class="p-5"><dt class="text-sm t-muted">Learning Gain</dt><dd><span class="mt-1 block font-display text-2xl font-bold tabular-nums t-ink">{{ gainDisplay }}</span><span class="mt-1 block text-xs leading-5 t-muted">{{ gainState }}</span></dd></div>
                        </dl>
                    </section>
                </div>

                <section v-if="securityDomains.length" data-testid="security-activities" aria-labelledby="security-activities-title">
                    <div class="mb-3">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Aktivitas keamanan</p>
                        <h2 id="security-activities-title" class="mt-1 font-display text-xl font-bold t-ink">Latihan keamanan Anda</h2>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <article v-for="domain in securityDomains" :key="domain.key" class="card flex flex-col p-5">
                            <p class="text-xs font-semibold uppercase tracking-wider t-muted">{{ domain.label }}</p>
                            <template v-if="domain.activity">
                                <h3 class="mt-2 break-words font-display text-lg font-semibold t-ink">{{ domain.activity.title }}</h3>
                                <p class="mt-1 text-sm font-medium t-ink">{{ domain.activity.status_label }}</p>
                                <p v-if="domain.activity.progress?.total > 0" class="mt-2 text-sm t-muted">{{ domain.activity.progress.completed }} dari {{ domain.activity.progress.total }} challenge selesai</p>
                                <Link v-if="domain.activity.action_url" :href="domain.activity.action_url" class="mt-4 inline-flex min-h-[44px] items-center self-start rounded-full px-4 py-2 text-sm font-semibold transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" style="color: var(--brand-contrast)" :aria-label="`${domain.activity.action_label} untuk ${domain.activity.title}`">{{ domain.activity.action_label }}</Link>
                            </template>
                            <template v-else>
                                <h3 class="mt-2 font-display text-lg font-semibold t-ink">Belum ada aktivitas</h3>
                                <p class="mt-1 text-sm leading-6 t-muted">{{ domain.emptyMessage }}</p>
                                <Link :href="domain.emptyActionUrl" class="mt-4 inline-flex min-h-[44px] items-center self-start rounded-full px-4 py-2 text-sm font-semibold transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" style="color: var(--brand-contrast)">{{ domain.emptyActionLabel }}</Link>
                            </template>
                        </article>
                    </div>
                </section>

                <section aria-labelledby="evidence-links-title">
                    <div class="mb-3">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Progres dan bukti</p>
                        <h2 id="evidence-links-title" class="mt-1 font-display text-xl font-bold t-ink">Tinjau hasil Anda</h2>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <Link :href="route('user.learning-history.index')" class="evidence-link card flex min-h-[72px] items-center justify-between gap-3 p-4 font-semibold t-ink transition-colors duration-150 hover:bg-surface2 active:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">Hasil &amp; Progres<svg class="h-4 w-4 shrink-0 t-muted" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg></Link>
                        <Link :href="route('user.certificates.index')" class="evidence-link card flex min-h-[72px] items-center justify-between gap-3 p-4 font-semibold t-ink transition-colors duration-150 hover:bg-surface2 active:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">Sertifikat<svg class="h-4 w-4 shrink-0 t-muted" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg></Link>
                        <Link :href="route('user.badges.index')" class="evidence-link card flex min-h-[72px] items-center justify-between gap-3 p-4 text-sm font-medium t-muted transition-colors duration-150 hover:bg-surface2 hover:t-ink active:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">Badge<svg class="h-4 w-4 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg></Link>
                    </div>
                </section>

                <section v-if="legacyLearning.has_active || legacyLearning.has_history" class="legacy-link border-t b-line pt-5" aria-labelledby="legacy-link-title">
                    <p class="text-xs font-bold uppercase tracking-[0.16em] t-muted">Riwayat kompatibilitas</p>
                    <h2 id="legacy-link-title" class="mt-1 font-display text-lg font-semibold t-ink">Training Legacy</h2>
                    <p class="mt-1 max-w-2xl text-sm leading-6 t-muted">{{ legacyLearning.has_active ? 'Lanjutkan aktivitas yang ditugaskan sebelum transisi Course atau tinjau riwayatnya.' : 'Tinjau bukti pembelajaran sebelum transisi Course.' }}</p>
                    <Link :href="route('user.training.index')" class="mt-3 inline-flex min-h-[44px] items-center rounded-full px-4 py-2 text-sm font-semibold transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" style="color: var(--brand-contrast)">{{ legacyLearning.has_active ? 'Buka Riwayat Training Legacy' : 'Lihat Riwayat Training Legacy' }}</Link>
                </section>
            </template>
        </div>
    </AppLayout>
</template>

<style scoped>
.primary-action-card {
    border-color: color-mix(in srgb, var(--brand) 36%, var(--line));
    box-shadow: var(--shadow-md);
}

.primary-action-accent,
.progress-fill {
    background: var(--action-primary);
}

.attention-card {
    border-color: var(--warn);
}

.evidence-link svg {
    transition: transform 160ms ease;
}

.evidence-link:hover svg {
    transform: translateX(2px);
}

@media (prefers-reduced-motion: reduce) {
    .dashboard-intro,
    .primary-action-card {
        animation: none;
    }

    .progress-fill,
    .evidence-link svg {
        transition: none;
    }

    .evidence-link:hover svg {
        transform: none;
    }
}
</style>
