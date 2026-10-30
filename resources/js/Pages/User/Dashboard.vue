<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    dashboard: { type: Object, default: null },
    error: { type: String, default: null },
});

const userName = computed(() => usePage().props.auth?.user?.name?.split(' ')[0] ?? 'Learner');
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

const retry = () => router.reload({ only: ['dashboard', 'error'] });
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout title="Dashboard Saya">
        <div data-testid="learner-dashboard" class="mx-auto max-w-6xl space-y-8">
            <header class="dashboard-intro flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-sm font-semibold" style="color: var(--brand-contrast)">{{ dashboard?.tenant_name ?? 'SecurAware' }}</p>
                    <h1 class="mt-1 font-display text-3xl font-bold leading-tight t-ink sm:text-4xl">Selamat datang, {{ userName }}.</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 t-muted sm:text-base">Mulai dari tindakan belajar berikutnya, lalu tinjau progres Anda.</p>
                </div>
                <Link
                    :href="route('user.courses.index')"
                    class="inline-flex min-h-[44px] items-center gap-2 self-start rounded-full px-4 py-2 text-sm font-semibold t-muted transition-colors duration-150 hover:bg-surface2 hover:t-ink active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 sm:self-auto"
                >
                    Pembelajaran Saya
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                </Link>
            </header>

            <div v-if="isLoading" data-testid="dashboard-loading" class="space-y-6" role="status" aria-live="polite" aria-label="Memuat Dashboard">
                <div class="card grid gap-5 p-5 sm:grid-cols-[11rem_minmax(0,1fr)] sm:p-6">
                    <div class="skeleton min-h-40 rounded-2xl" />
                    <div class="space-y-4 py-2">
                        <div class="skeleton h-4 w-32" />
                        <div class="skeleton h-8 w-4/5" />
                        <div class="skeleton h-4 w-3/5" />
                        <div class="skeleton h-2 w-full" />
                        <div class="skeleton h-11 w-40" />
                    </div>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div v-for="item in 3" :key="item" class="card space-y-3 p-5"><div class="skeleton h-5 w-24" /><div class="skeleton h-8 w-12" /><div class="skeleton h-4 w-32" /></div>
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
                <section v-if="dashboard.action_required.length" aria-labelledby="action-required-title" data-testid="recovery-actions">
                    <div class="mb-3 flex items-center justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--warn)">Perlu diperhatikan</p>
                            <h2 id="action-required-title" class="mt-1 font-display text-xl font-bold t-ink">Tindakan diperlukan</h2>
                        </div>
                        <span class="badge badge-warn">{{ dashboard.action_required.length }} tindakan</span>
                    </div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <article v-for="action in dashboard.action_required" :key="`${action.kind}-${action.title}`" class="recovery-card card flex flex-col gap-4 p-5" :data-kind="action.kind">
                            <div class="flex items-start gap-3">
                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl badge-warn" aria-hidden="true">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-xs font-semibold uppercase tracking-wider" style="color: var(--warn)">{{ action.label }}</p>
                                    <h3 class="mt-1 font-display text-lg font-semibold t-ink">{{ action.title }}</h3>
                                    <p v-if="action.context" class="mt-0.5 text-xs t-muted">{{ action.context }}</p>
                                    <p class="mt-2 text-sm leading-6 t-muted">{{ action.message }}</p>
                                </div>
                            </div>
                            <Link v-if="action.action_url" :href="action.action_url" class="btn btn-primary min-h-[44px] self-start focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">
                                {{ action.action_label }}
                                <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                            </Link>
                            <p v-else class="rounded-xl border px-3 py-2 text-sm t-muted" style="border-color:var(--line);background:var(--surface-2)" role="status">Akses tindakan belum tersedia. Progres Anda tetap tersimpan.</p>
                        </article>
                    </div>
                </section>

                <section aria-labelledby="continue-learning-title">
                    <article v-if="dashboard.primary_action.state !== 'empty'" class="continue-card card overflow-hidden" data-testid="primary-action">
                        <div class="grid min-w-0 md:grid-cols-[13rem_minmax(0,1fr)]">
                            <div class="course-visual relative flex min-h-44 items-end overflow-hidden p-5 md:min-h-full" aria-hidden="true">
                                <svg class="absolute -right-10 -top-10 h-44 w-44 opacity-60" viewBox="0 0 176 176" fill="none">
                                    <circle cx="88" cy="88" r="54" stroke="currentColor" stroke-width="18" opacity=".22" />
                                    <path d="M20 102c24-50 59-76 104-76" stroke="currentColor" stroke-width="10" stroke-linecap="round" opacity=".34" />
                                </svg>
                                <div class="relative flex h-12 w-12 items-center justify-center rounded-2xl font-display text-lg font-bold" style="background: var(--hero-overlay-1); color: var(--on-hero)">SA</div>
                            </div>

                            <div class="min-w-0 p-5 sm:p-7">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p id="continue-learning-title" class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Lanjutkan pembelajaran</p>
                                    <span :class="['paused', 'cooldown', 'needs_attention'].includes(dashboard.primary_action.state) ? 'status-paused' : 'status-ready'" class="badge">
                                        {{ dashboard.primary_action.status_label }}
                                    </span>
                                </div>
                                <h2 class="mt-3 font-display text-2xl font-bold leading-tight t-ink sm:text-3xl">{{ dashboard.primary_action.title }}</h2>

                                <div v-if="dashboard.primary_action.contexts.length" class="mt-3 flex flex-wrap gap-2">
                                    <span v-for="context in dashboard.primary_action.contexts" :key="`${context.type}-${context.label}`" class="chip-brand rounded-full border px-3 py-1 text-xs font-medium">
                                        {{ context.type }} · {{ context.label }}
                                    </span>
                                </div>

                                <p v-if="dashboard.primary_action.next_step_label" class="mt-4 flex items-start gap-2 text-sm leading-6 t-muted">
                                    <svg class="mt-0.5 h-5 w-5 shrink-0" style="color: var(--brand-contrast)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg>
                                    Berikutnya: <span class="font-semibold t-ink">{{ dashboard.primary_action.next_step_label }}</span>
                                </p>
                                <p v-else-if="dashboard.primary_action.message" class="mt-4 max-w-2xl text-sm leading-6 t-muted">{{ dashboard.primary_action.message }}</p>

                                <p v-if="dashboard.primary_action.authoritative_due_at" class="mt-3 text-sm t-muted">
                                    Tenggat Program: <span class="font-semibold tabular-nums t-ink">{{ formatDate(dashboard.primary_action.authoritative_due_at) }}</span>
                                </p>

                                <div v-if="dashboard.primary_action.progress?.required_total > 0" class="mt-5">
                                    <div class="mb-2 flex items-center justify-between gap-4 text-sm">
                                        <span class="t-muted">Progres Course</span>
                                        <span class="font-semibold tabular-nums t-ink">{{ dashboard.primary_action.progress.percentage }}%</span>
                                    </div>
                                    <div
                                        class="h-2 overflow-hidden rounded-full bg-surface2"
                                        role="progressbar"
                                        :aria-label="`Progres ${dashboard.primary_action.title}`"
                                        :aria-valuenow="dashboard.primary_action.progress.percentage"
                                        aria-valuemin="0"
                                        aria-valuemax="100"
                                    >
                                        <div class="h-full rounded-full transition-[width] duration-150" :style="{ width: `${dashboard.primary_action.progress.percentage}%`, background: 'var(--brand)' }" />
                                    </div>
                                    <p class="mt-2 text-xs t-muted">{{ dashboard.primary_action.progress.required_completed }} dari {{ dashboard.primary_action.progress.required_total }} materi wajib selesai</p>
                                </div>
                                <p
                                    v-else-if="dashboard.primary_action.state === 'paused'"
                                    class="mt-5 inline-flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold t-ink"
                                    style="background: var(--surface-2)"
                                >
                                    <svg class="h-4 w-4" style="color: var(--brand-contrast)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" /></svg>
                                    {{ dashboard.primary_action.progress?.required_completed ?? 0 }} materi selesai dan tersimpan
                                </p>

                                <div class="mt-6 flex justify-end">
                                    <Link
                                        v-if="dashboard.primary_action.action_url"
                                        :href="dashboard.primary_action.action_url"
                                        class="btn btn-primary min-h-[44px] w-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 sm:w-auto"
                                    >
                                        {{ dashboard.primary_action.action_label }}
                                        <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </article>

                    <article v-else class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-7">
                        <div class="flex items-start gap-4">
                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl badge-ok" aria-hidden="true">
                                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" /></svg>
                            </div>
                            <div>
                                <p id="continue-learning-title" class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Pembelajaran berikutnya</p>
                                <h2 class="mt-2 font-display text-2xl font-bold t-ink">{{ dashboard.empty_state.title }}</h2>
                                <p class="mt-1 max-w-2xl text-sm leading-6 t-muted">{{ dashboard.empty_state.message }}</p>
                            </div>
                        </div>
                        <Link v-if="dashboard.empty_state.action_url" :href="dashboard.empty_state.action_url" class="btn btn-secondary min-h-[44px] shrink-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2">Buka Pembelajaran Saya</Link>
                    </article>
                </section>

                <section aria-labelledby="learning-outcome-title" data-testid="learning-outcome">
                    <div class="mb-3">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Hasil belajar</p>
                        <h2 id="learning-outcome-title" class="mt-1 font-display text-xl font-bold t-ink">Perkembangan Course</h2>
                    </div>
                    <div class="card grid divide-y divide-[var(--line)] overflow-hidden sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                        <div class="p-5">
                            <p class="text-sm t-muted">Baseline Pretest</p>
                            <p class="mt-2 font-display text-2xl font-bold tabular-nums t-ink">{{ dashboard.learning_outcome.baseline_pretest_score ?? 'Belum tersedia' }}</p>
                        </div>
                        <div class="p-5">
                            <p class="text-sm t-muted">Best Posttest</p>
                            <p class="mt-2 font-display text-2xl font-bold tabular-nums t-ink">{{ dashboard.learning_outcome.best_posttest_score ?? 'Belum tersedia' }}</p>
                        </div>
                        <div class="p-5">
                            <p class="text-sm t-muted">Learning Gain</p>
                            <p class="mt-2 font-display text-2xl font-bold tabular-nums t-ink">{{ dashboard.learning_outcome.learning_gain === null ? 'Belum tersedia' : (dashboard.learning_outcome.learning_gain > 0 ? `+${dashboard.learning_outcome.learning_gain}` : dashboard.learning_outcome.learning_gain) }}</p>
                        </div>
                    </div>
                </section>

                <section v-if="dashboard.security_activities.ctf || dashboard.security_activities.tabletop" aria-labelledby="security-activities-title" data-testid="security-activities">
                    <div class="mb-3">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Latihan</p>
                        <h2 id="security-activities-title" class="mt-1 font-display text-xl font-bold t-ink">Aktivitas Keamanan</h2>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <article v-for="activity in dashboard.security_activities" :key="activity?.kind" v-show="activity" class="card p-5">
                            <p class="text-xs font-semibold uppercase tracking-wider t-muted">{{ activity?.kind === 'ctf_event' ? 'CTF Event' : 'Tabletop' }}</p>
                            <h3 class="mt-2 font-display text-lg font-semibold t-ink">{{ activity?.title }}</h3>
                            <p class="mt-1 text-sm t-muted">{{ activity?.status_label }}</p>
                            <Link v-if="activity?.action_url" :href="activity.action_url" class="mt-4 inline-flex min-h-[44px] items-center rounded-full px-4 py-2 text-sm font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]" style="color: var(--brand-contrast)">
                                {{ activity.action_label }}
                            </Link>
                        </article>
                    </div>
                </section>

                <section aria-labelledby="learning-summary-title">
                    <div class="mb-3">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Ringkasan</p>
                        <h2 id="learning-summary-title" class="mt-1 font-display text-xl font-bold t-ink">Pembelajaran Anda</h2>
                    </div>
                    <div class="card grid divide-y divide-[var(--line)] overflow-hidden sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                        <component
                            :is="summary.url ? Link : 'div'"
                            v-for="summary in dashboard.learning_summary"
                            :key="summary.label"
                            :href="summary.url || undefined"
                            class="group min-w-0 p-5 transition-colors duration-150"
                            :class="summary.url ? 'hover:bg-surface2 active:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--brand)]' : ''"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-sm font-medium t-muted">{{ summary.label }}</p>
                                    <p class="mt-2 text-right font-display text-3xl font-bold tabular-nums t-ink">{{ summary.total }}</p>
                                </div>
                                <svg v-if="summary.url" class="mt-1 h-4 w-4 t-muted transition-transform duration-150 group-hover:translate-x-1" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                            </div>
                            <p class="mt-3 text-xs t-muted"><span class="font-semibold t-ink">{{ summary.active }}</span> aktif · <span class="font-semibold t-ink">{{ summary.completed }}</span> selesai</p>
                        </component>
                    </div>
                </section>

                <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.45fr)_minmax(18rem,.75fr)]">
                    <div class="space-y-6">
                        <section v-if="dashboard.due_soon.length" aria-labelledby="due-soon-title">
                            <h2 id="due-soon-title" class="font-display text-xl font-bold t-ink">Segera jatuh tempo</h2>
                            <div class="mt-3 card divide-y divide-[var(--line)] overflow-hidden">
                                <Link v-for="program in dashboard.due_soon" :key="program.title" :href="program.action_url" class="flex min-h-[72px] items-center justify-between gap-4 p-4 transition-colors duration-150 hover:bg-surface2 active:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--brand)] sm:p-5">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="truncate font-semibold t-ink">{{ program.title }}</h3>
                                            <span v-if="program.is_overdue" class="badge badge-warn">Melewati jatuh tempo</span>
                                        </div>
                                        <p class="mt-1 text-sm t-muted">{{ program.completed_courses }} dari {{ program.total_courses }} Course selesai</p>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <p class="text-xs t-muted">{{ program.is_overdue ? 'Jatuh tempo' : 'Tenggat' }}</p>
                                        <p class="mt-1 text-sm font-semibold tabular-nums t-ink">{{ formatDate(program.due_at) }}</p>
                                    </div>
                                </Link>
                            </div>
                        </section>

                        <section v-if="dashboard.recent_achievement" aria-labelledby="achievement-title">
                            <h2 id="achievement-title" class="font-display text-xl font-bold t-ink">Pencapaian terbaru</h2>
                            <article class="mt-3 card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex items-start gap-3">
                                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl badge-ok" aria-hidden="true">
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15 8.5 17l1-4-3-2.7 4.1-.3L12 6l1.4 4 4.1.3-3 2.7 1 4-3.5-2Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M5 4h14v16H5z" opacity=".35" /></svg>
                                    </div>
                                    <div>
                                        <h3 class="font-display text-lg font-semibold t-ink">{{ dashboard.recent_achievement.title }}</h3>
                                        <p class="mt-1 text-sm t-muted">Selesai {{ formatDate(dashboard.recent_achievement.completed_at) }}</p>
                                    </div>
                                </div>
                                <Link v-if="dashboard.recent_achievement.action_url" :href="dashboard.recent_achievement.action_url" class="inline-flex min-h-[44px] items-center gap-2 self-start rounded-full px-4 py-2 text-sm font-semibold transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2 sm:self-auto" style="color: var(--brand-contrast)">
                                    {{ dashboard.recent_achievement.action_label }}
                                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                </Link>
                            </article>
                        </section>
                    </div>

                    <aside class="card p-5" aria-labelledby="awareness-score-title">
                        <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Progres Anda</p>
                        <div class="mt-3 flex items-end justify-between gap-4">
                            <div>
                                <h2 id="awareness-score-title" class="text-sm font-medium t-muted">Awareness Score</h2>
                                <p class="mt-1 font-display text-4xl font-bold tabular-nums t-ink">{{ dashboard.awareness_score.overall }}</p>
                            </div>
                            <div class="flex h-12 w-12 items-center justify-center rounded-2xl chip-brand" aria-hidden="true">
                                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m5 10V5m5 14v-7m5 7V3" /></svg>
                            </div>
                        </div>
                        <p class="mt-3 text-sm leading-6 t-muted">Ringkasan perkembangan kebiasaan keamanan Anda.</p>
                        <Link :href="dashboard.awareness_score.action_url" class="mt-4 inline-flex min-h-[44px] items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold transition-colors duration-150 hover:bg-surface2 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" style="color: var(--brand-contrast)">
                            Lihat progres
                            <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                        </Link>
                    </aside>
                </div>
            </template>
        </div>
    </AppLayout>
</template>

<style scoped>
.course-visual {
    background: linear-gradient(145deg, var(--brand-strong), var(--brand));
    color: var(--on-hero);
}
.recovery-card { border-color: var(--warn); transition: border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.recovery-card:hover { box-shadow: var(--shadow-md); transform: translateY(-1px); }
.recovery-card:focus-within { box-shadow: var(--glow); }
.recovery-card:active { transform: translateY(0); }

@media (min-width: 768px) {
    .continue-card {
        box-shadow: 0 18px 44px -32px var(--brand);
    }
}

@media (prefers-reduced-motion: reduce) {
    .dashboard-intro,
    .continue-card {
        animation: none;
    }
    .recovery-card { transition: none; }
    .recovery-card:hover { transform: none; }
}
</style>
