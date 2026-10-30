<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseBadge, BaseTableContainer } from '@/Components';

const props = defineProps({
    report: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
});
const page = usePage();

const form = useForm({
    from: props.report.date_range.from,
    to: props.report.date_range.to,
    course: props.report.filters.course,
    status: props.report.filters.status,
    view: props.report.filters.view,
    program: props.report.filters.program,
    program_status: props.report.filters.program_status,
    organization_mode: props.report.filters.organization_mode,
    unit: props.report.filters.unit,
    topic: props.report.filters.topic,
    path: props.report.filters.path,
    remediation_status: props.report.filters.remediation_status,
    attention_remediation_state: props.report.filters.attention_remediation_state,
});
const navigating = ref(false);
const stopStart = router.on('start', () => { navigating.value = true; });
const stopFinish = router.on('finish', () => { navigating.value = false; });
onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const isLoading = computed(() => navigating.value || form.processing);
const hasErrors = computed(() => Object.keys(props.errors).length > 0);
const performance = computed(() => props.report.course_performance);
const drilldown = computed(() => props.report.drilldown);
const programs = computed(() => props.report.program_performance);
const organization = computed(() => props.report.organizational_units);
const topics = computed(() => props.report.topic_performance);
const paths = computed(() => props.report.path_performance);
const remediations = computed(() => props.report.remediation_performance);
const attention = computed(() => props.report.needs_attention_report);
const learningEvidence = computed(() => props.report.learning_evidence);
const canExport = computed(() => page.props.entitlements?.features?.includes('reports_export') ?? false);
const trendMaximum = computed(() => Math.max(
    1,
    ...props.report.trend.flatMap((point) => [point.assignments, point.completions]),
));

const statusLabels = {
    active: 'Aktif',
    assigned: 'Ditugaskan',
    in_progress: 'Sedang berjalan',
    needs_attention: 'Perlu perhatian',
    completed: 'Selesai',
    cancelled: 'Dibatalkan',
};

const statusVariant = (status) => ({
    active: 'info',
    assigned: 'neutral',
    in_progress: 'info',
    needs_attention: 'warning',
    completed: 'success',
    cancelled: 'danger',
}[status] ?? 'neutral');

const programStatusLabels = {
    draft: 'Draf',
    scheduled: 'Terjadwal',
    active: 'Aktif',
    completed: 'Ditutup administratif',
    cancelled: 'Dibatalkan',
};

const remediationStatusLabels = {
    active: 'Aktif',
    completed: 'Selesai',
    cancelled: 'Dibatalkan',
};

const remediationStateLabels = {
    none: 'Belum ada pembelajaran tambahan',
    active: 'Aktif',
    completed: 'Selesai',
    cancelled: 'Dibatalkan',
};

const completionPolicyLabels = {
    accept_existing_completion: 'Menerima penyelesaian yang sudah ada',
    require_fresh_completion: 'Memerlukan penyelesaian baru',
};

const percentageLabel = (metric) => metric.percentage === null
    ? '—'
    : `${metric.numerator} / ${metric.denominator} · ${metric.percentage.toFixed(1)}%`;

const rateLabel = (row) => row.completion_rate === null
    ? '—'
    : `${row.completed} / ${row.denominator} · ${row.completion_rate.toFixed(1)}%`;

const formatDate = (value, withTime = false) => {
    if (!value) return '—';
    return new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        ...(withTime ? { hour: '2-digit', minute: '2-digit', hour12: false } : {}),
        timeZone: 'UTC',
    }).format(new Date(value));
};

const formatMonth = (value) => new Intl.DateTimeFormat('id-ID', {
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
}).format(new Date(`${value}-01T00:00:00Z`));

const barHeight = (value) => value === 0 ? '0%' : `${Math.max(4, (value / trendMaximum.value) * 100)}%`;

const applyFilters = () => {
    const filters = Object.fromEntries(
        Object.entries(form.data()).filter(([, value]) => value !== null && value !== ''),
    );
    router.get(route('tenant.reports'), filters, {
        preserveScroll: true,
        preserveState: false,
    });
};

const openCourse = (courseId) => {
    form.course = courseId;
    form.status = null;
    applyFilters();
};

const closeDrilldown = () => {
    form.course = null;
    form.status = null;
    applyFilters();
};

const resetRange = () => {
    router.get(route('tenant.reports'), {}, {
        preserveScroll: true,
        preserveState: false,
    });
};

const resetViewFilters = () => {
    form.course = null;
    form.status = null;
    form.program = null;
    form.program_status = null;
    form.organization_mode = null;
    form.unit = null;
    form.topic = null;
    form.path = null;
    form.remediation_status = null;
    form.attention_remediation_state = null;
};

const switchView = (view) => {
    resetViewFilters();
    form.view = view;
    if (view === 'organization') {
        form.organization_mode = 'historical';
    }
    applyFilters();
};

const openProgram = (programId) => {
    form.view = 'program';
    form.program = programId;
    form.unit = null;
    applyFilters();
};

const closeProgram = () => {
    form.program = null;
    form.unit = null;
    applyFilters();
};

const showProgramOrganization = (programId) => {
    form.view = 'organization';
    form.organization_mode = 'historical';
    form.program = programId;
    form.unit = null;
    applyFilters();
};

const switchOrganizationMode = (mode) => {
    form.organization_mode = mode;
    form.unit = null;
    applyFilters();
};

const openUnit = (unitId) => {
    form.unit = unitId;
    applyFilters();
};

const openTopic = (code) => {
    form.view = 'topic';
    form.topic = code;
    applyFilters();
};

const closeTopic = () => {
    form.topic = null;
    applyFilters();
};

const openPath = (pathId) => {
    form.view = 'path';
    form.path = pathId;
    applyFilters();
};

const closePath = () => {
    form.path = null;
    applyFilters();
};

const applyAttentionFilters = () => {
    form.view = 'needs_attention';
    applyFilters();
};

const exportAttentionUrl = computed(() => route('tenant.reports.export', {
    report_type: 'needs_attention',
    view: 'needs_attention',
    course: form.course || undefined,
    unit: form.unit || undefined,
    attention_remediation_state: form.attention_remediation_state || undefined,
}));
const exportCourseLearningUrl = computed(() => route('tenant.reports.export', { report_type: 'course_learning' }));
const exportLegacyHistoryUrl = computed(() => route('tenant.reports.export', { report_type: 'legacy_history' }));

const metricLabel = (value, suffix = '') => value === null || value === undefined ? '—' : `${Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 })}${suffix}`;
</script>

<template>
    <Head title="Laporan Course" />

    <AppLayout title="Laporan">
        <main class="fade-in space-y-8">
            <header class="relative overflow-hidden rounded-2xl border p-6 shadow-sm sm:p-8" style="border-color: var(--line); background: linear-gradient(135deg, var(--surface), var(--brand-soft));">
                <div class="relative max-w-3xl">
                    <p class="mb-2 text-sm font-semibold uppercase tracking-[0.16em] t-brand">Course V2 · Pelaporan organisasi</p>
                    <h1 class="font-display text-3xl font-bold t-ink sm:text-4xl">Kinerja pembelajaran yang dapat ditelusuri</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 t-muted sm:text-base">
                        Metrik berasal dari siklus CourseAssignment dan versi Course yang dipatok. Populasi learner aktif adalah kondisi saat ini; metrik aktivitas mengikuti rentang UTC.
                    </p>
                    <div class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-xs t-muted">
                        <span>Data per {{ formatDate(report.as_of, true) }} UTC</span>
                        <span>{{ formatDate(report.date_range.from) }}–{{ formatDate(report.date_range.to) }} UTC</span>
                    </div>
                </div>
            </header>

            <nav class="card grid gap-2 p-2 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-8" aria-label="Bagian laporan Course">
                <button
                    v-for="item in [
                        { value: 'overview', label: 'Ringkasan' },
                        { value: 'course', label: 'Course' },
                        { value: 'program', label: 'Program' },
                        { value: 'organization', label: 'Organisasi' },
                        { value: 'topic', label: 'Topik' },
                        { value: 'path', label: 'Path Pembelajaran' },
                        { value: 'remediation', label: 'Remediasi' },
                        { value: 'needs_attention', label: 'Perlu perhatian' },
                    ]"
                    :key="item.value"
                    type="button"
                    class="min-h-11 rounded-xl px-4 py-2 text-sm font-semibold transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px"
                    :class="form.view === item.value ? 't-brand' : 't-ink'"
                    :style="{ background: form.view === item.value ? 'var(--brand-soft)' : 'transparent', outlineColor: 'var(--brand)' }"
                    :aria-current="form.view === item.value ? 'page' : undefined"
                    :disabled="isLoading"
                    @click="switchView(item.value)"
                >
                    {{ item.label }}
                </button>
            </nav>

            <section class="card p-5 sm:p-6" aria-labelledby="report-filter-title">
                <div class="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div>
                        <h2 id="report-filter-title" class="font-display text-xl font-semibold t-ink">Rentang laporan</h2>
                        <p class="mt-1 text-sm t-muted">Maksimal 24 bulan. Batas waktu menggunakan UTC dan hari akhir bersifat inklusif.</p>
                    </div>
                    <form class="grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(150px,1fr)_minmax(150px,1fr)_auto_auto]" @submit.prevent="applyFilters">
                        <label class="block text-sm font-medium t-ink">
                            Dari
                            <input v-model="form.from" type="date" name="from" class="report-date-input mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand);" :aria-invalid="Boolean(errors.from)" required>
                            <span v-if="errors.from" class="mt-1 block text-xs" style="color: var(--danger)">{{ errors.from }}</span>
                        </label>
                        <label class="block text-sm font-medium t-ink">
                            Sampai
                            <input v-model="form.to" type="date" name="to" class="report-date-input mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand);" :aria-invalid="Boolean(errors.to)" required>
                            <span v-if="errors.to" class="mt-1 block text-xs" style="color: var(--danger)">{{ errors.to }}</span>
                        </label>
                        <button type="submit" class="btn btn-primary min-h-11 self-end focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="isLoading">
                            {{ isLoading ? 'Memproses…' : 'Terapkan' }}
                        </button>
                        <button type="button" class="btn btn-secondary min-h-11 self-end focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="isLoading" @click="resetRange">
                            Atur ulang
                        </button>
                    </form>
                </div>
                <div v-if="hasErrors" class="mt-4 rounded-xl border px-4 py-3 text-sm" role="alert" style="border-color: var(--danger); color: var(--danger); background: var(--surface-2);">
                    Filter belum dapat diterapkan. Periksa kembali rentang tanggal yang dipilih.
                </div>
            </section>

            <section v-if="form.view === 'overview'" aria-labelledby="overview-title">
                <div class="mb-4">
                    <h2 id="overview-title" class="font-display text-2xl font-semibold t-ink">Ringkasan organisasi</h2>
                    <p class="mt-1 text-sm t-muted">Kartu saat ini dan cohort dipisahkan agar maknanya tetap jelas.</p>
                </div>
                <div v-if="isLoading" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Memuat ringkasan">
                    <div v-for="item in 5" :key="item" class="skeleton h-36 rounded-2xl"></div>
                </div>
                <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Learner aktif</p><p class="mt-3 text-right font-display text-4xl font-bold t-ink">{{ report.overview.active_learners }}</p><p class="mt-2 text-xs leading-5 t-muted">Populasi learner aktif saat ini</p></article>
                    <article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Siklus ditugaskan</p><p class="mt-3 text-right font-display text-4xl font-bold t-ink">{{ report.overview.assignment_cycles }}</p><p class="mt-2 text-xs leading-5 t-muted">{{ report.overview.unique_learners }} learner unik · rentang terpilih</p></article>
                    <article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Penyelesaian cohort</p><p class="mt-3 text-right font-display text-2xl font-bold t-ink">{{ percentageLabel(report.overview.cohort_completion) }}</p><p class="mt-2 text-xs leading-5 t-muted">Selesai sebelum batas cohort; pembatalan dikecualikan</p></article>
                    <article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Course selesai</p><p class="mt-3 text-right font-display text-4xl font-bold t-ink">{{ report.overview.completions }}</p><p class="mt-2 text-xs leading-5 t-muted">Volume penyelesaian dalam rentang</p></article>
                    <article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Perlu perhatian</p><p class="mt-3 text-right font-display text-4xl font-bold" style="color: var(--warn)">{{ report.overview.needs_attention }}</p><p class="mt-2 text-xs leading-5 t-muted">CourseAssignment aktif saat ini</p></article>
                </div>
            </section>

            <section v-if="form.view === 'overview'" class="grid gap-6 lg:grid-cols-[minmax(0,1.6fr)_minmax(18rem,0.8fr)]" aria-label="Rekonsiliasi sumber pembelajaran">
                <article class="card p-5 sm:p-6">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                        <div><p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Current Course Learning</p><h2 class="mt-1 font-display text-xl font-semibold t-ink">Metrik assessment authoritative</h2><p class="mt-1 text-sm t-muted">Pretest, Best Posttest, dan Learning Gain berasal dari siklus Course yang sama.</p></div>
                        <a v-if="canExport" :href="exportCourseLearningUrl" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Ekspor Course</a>
                    </div>
                    <dl class="mt-5 grid gap-3 sm:grid-cols-3">
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Rata-rata Pretest</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metricLabel(learningEvidence.course.average_pretest) }}</dd></div>
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Rata-rata Best Posttest</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metricLabel(learningEvidence.course.average_best_posttest) }}</dd></div>
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Rata-rata Learning Gain</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metricLabel(learningEvidence.course.average_learning_gain) }}</dd></div>
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Selesai</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ learningEvidence.course.completed }}</dd></div>
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Perlu perhatian</dt><dd class="mt-2 text-right font-display text-2xl font-semibold" style="color: var(--warn)">{{ learningEvidence.course.needs_attention }}</dd></div>
                        <div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Pass rate Posttest</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metricLabel(learningEvidence.course.pass_rate, '%') }}</dd></div>
                    </dl>
                    <p class="mt-4 text-xs t-muted">{{ learningEvidence.course.overdue_note }}</p>
                </article>

                <article class="card p-5 sm:p-6">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] t-muted">Legacy Training History</p>
                    <h2 class="mt-1 font-display text-xl font-semibold t-ink">Bukti historis terpisah</h2>
                    <p class="mt-2 text-sm leading-6 t-muted">{{ learningEvidence.legacy.evidence_note }}</p>
                    <dl class="mt-5 space-y-3">
                        <div class="flex items-center justify-between gap-4"><dt class="text-sm t-muted">Aktif kompatibilitas</dt><dd class="text-right font-semibold tabular-nums t-ink">{{ learningEvidence.legacy.active_compatibility }}</dd></div>
                        <div class="flex items-center justify-between gap-4"><dt class="text-sm t-muted">Selesai historis</dt><dd class="text-right font-semibold tabular-nums t-ink">{{ learningEvidence.legacy.completed }}</dd></div>
                        <div class="flex items-center justify-between gap-4"><dt class="text-sm t-muted">Dibatalkan</dt><dd class="text-right font-semibold tabular-nums t-ink">{{ learningEvidence.legacy.cancelled }}</dd></div>
                        <div class="flex items-center justify-between gap-4"><dt class="text-sm t-muted">Skor historis rata-rata</dt><dd class="text-right font-semibold tabular-nums t-ink">{{ metricLabel(learningEvidence.legacy.average_historical_score) }}</dd></div>
                    </dl>
                    <a v-if="canExport" :href="exportLegacyHistoryUrl" class="btn btn-secondary mt-5 min-h-11 w-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Ekspor riwayat legacy</a>
                </article>
            </section>

            <section v-if="form.view === 'overview'" class="card p-5 sm:p-6" aria-labelledby="activity-title">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                    <div><h2 id="activity-title" class="font-display text-2xl font-semibold t-ink">Aktivitas Course</h2><p class="mt-1 text-sm t-muted">Siklus ditugaskan dan diselesaikan per bulan UTC—bukan tren tingkat penyelesaian.</p></div>
                    <div class="flex gap-4 text-xs t-muted" aria-hidden="true"><span class="flex items-center gap-2"><i class="h-2.5 w-2.5 rounded-sm" style="background: var(--brand)"></i>Ditugaskan</span><span class="flex items-center gap-2"><i class="h-2.5 w-2.5 rounded-sm" style="background: var(--brand-contrast)"></i>Selesai</span></div>
                </div>
                <div v-if="isLoading" class="skeleton mt-6 h-52 rounded-2xl" aria-label="Memuat tren"></div>
                <EmptyState v-else-if="report.trend.every((point) => point.assignments === 0 && point.completions === 0)" message="Belum ada aktivitas Course dalam rentang ini." class="mt-5" />
                <template v-else>
                    <div class="mt-6 flex h-56 items-end gap-3 overflow-x-auto pb-2" role="img" aria-label="Diagram batang siklus Course ditugaskan dan diselesaikan per bulan UTC">
                        <div v-for="point in report.trend" :key="point.month" class="flex min-w-16 flex-1 flex-col items-center justify-end gap-2">
                            <div class="flex h-40 w-full items-end justify-center gap-1.5"><span class="w-4 rounded-t-md transition-[height] duration-150" :style="{ height: barHeight(point.assignments), background: 'var(--brand)' }" :title="`${point.assignments} ditugaskan`"></span><span class="w-4 rounded-t-md transition-[height] duration-150" :style="{ height: barHeight(point.completions), background: 'var(--brand-contrast)' }" :title="`${point.completions} selesai`"></span></div>
                            <span class="whitespace-nowrap text-[11px] t-muted">{{ formatMonth(point.month) }}</span>
                        </div>
                    </div>
                    <details class="mt-4 rounded-xl border p-4" style="border-color: var(--line)">
                        <summary class="cursor-pointer text-sm font-semibold t-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">Lihat data tren dalam tabel</summary>
                        <BaseTableContainer class="mt-4" aria-label="Data tren aktivitas Course"><table class="w-full text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-4 py-3">Bulan UTC</th><th class="px-4 py-3 text-right">Ditugaskan</th><th class="px-4 py-3 text-right">Selesai</th></tr></thead><tbody><tr v-for="point in report.trend" :key="`table-${point.month}`" class="border-b" style="border-color: var(--line)"><td class="px-4 py-3 t-ink">{{ formatMonth(point.month) }}</td><td class="px-4 py-3 text-right t-ink">{{ point.assignments }}</td><td class="px-4 py-3 text-right t-ink">{{ point.completions }}</td></tr></tbody></table></BaseTableContainer>
                    </details>
                </template>
            </section>

            <section v-if="form.view === 'course'" class="card overflow-hidden" aria-labelledby="performance-title">
                <div class="border-b p-5 sm:p-6" style="border-color: var(--line)"><h2 id="performance-title" class="font-display text-2xl font-semibold t-ink">Kinerja per Course</h2><p class="mt-1 text-sm t-muted">Dikelompokkan dengan identitas Course stabil. Judul berasal dari versi historis yang dipatok pada siklus terbaru dalam cohort.</p></div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat kinerja Course"><div v-for="item in 4" :key="item" class="skeleton h-16 rounded-xl"></div></div>
                <div v-else-if="hasErrors" class="p-6"><div class="rounded-xl border p-4 text-sm" role="alert" style="border-color: var(--danger); color: var(--danger)">Data Course belum dapat ditampilkan karena filter tidak valid.</div></div>
                <EmptyState v-else-if="performance.data.length === 0" message="Belum ada siklus Course yang ditugaskan dalam rentang ini." />
                <template v-else>
                    <BaseTableContainer class="hidden md:block" aria-label="Kinerja per Course">
                        <table class="w-full text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Course</th><th class="px-3 py-3 text-right font-medium">Siklus</th><th class="px-3 py-3 text-right font-medium">Learner unik</th><th class="px-3 py-3 text-right font-medium">Penyelesaian cohort</th><th class="px-3 py-3 text-right font-medium">Perlu perhatian</th><th class="px-3 py-3 text-right font-medium">Dibatalkan</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead>
                            <tbody><tr v-for="course in performance.data" :key="course.course_id" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ course.course_title }}</p><p class="mt-1 text-xs t-ink">{{ course.pinned_versions }} versi historis dipatok</p></td><td class="px-3 py-4 text-right font-semibold t-ink">{{ course.assignment_cycles }}</td><td class="px-3 py-4 text-right t-ink">{{ course.unique_learners }}</td><td class="px-3 py-4 text-right font-semibold t-ink">{{ rateLabel(course) }}</td><td class="px-3 py-4 text-right t-ink">{{ course.needs_attention }}</td><td class="px-3 py-4 text-right t-ink">{{ course.cancelled }}</td><td class="px-5 py-4"><button type="button" class="rounded-lg px-3 py-2 text-sm font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openCourse(course.course_id)">Lihat detail</button></td></tr></tbody>
                        </table>
                    </BaseTableContainer>
                    <div class="space-y-3 p-4 md:hidden"><article v-for="course in performance.data" :key="`card-${course.course_id}`" class="rounded-2xl border p-4" style="border-color: var(--line)"><h3 class="font-semibold t-ink">{{ course.course_title }}</h3><p class="mt-1 text-xs t-ink">{{ course.pinned_versions }} versi historis dipatok</p><dl class="mt-4 grid grid-cols-2 gap-3 text-sm"><div><dt class="t-muted">Siklus</dt><dd class="mt-1 text-right font-semibold t-ink">{{ course.assignment_cycles }}</dd></div><div><dt class="t-muted">Learner unik</dt><dd class="mt-1 text-right font-semibold t-ink">{{ course.unique_learners }}</dd></div><div class="col-span-2"><dt class="t-muted">Penyelesaian cohort</dt><dd class="mt-1 text-right font-semibold t-ink">{{ rateLabel(course) }}</dd></div></dl><button type="button" class="btn btn-secondary mt-4 min-h-11 w-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openCourse(course.course_id)">Lihat detail</button></article></div>
                    <nav v-if="performance.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman kinerja Course"><Link v-for="link in performance.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :class="link.active ? 't-brand' : 't-muted'" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </template>
            </section>

            <section v-if="form.view === 'course' && drilldown.course" class="card overflow-hidden" aria-labelledby="drilldown-title">
                <div class="flex flex-col gap-4 border-b p-5 sm:flex-row sm:items-end sm:justify-between sm:p-6" style="border-color: var(--line)"><div><p class="text-xs font-semibold uppercase tracking-wide t-brand">Drilldown cohort</p><h2 id="drilldown-title" class="mt-1 font-display text-2xl font-semibold t-ink">{{ drilldown.course.title }}</h2><p class="mt-1 text-sm t-muted">Siklus yang ditugaskan pada rentang terpilih, beserta versi historis yang dipatok.</p></div><div class="flex flex-col gap-3 sm:flex-row sm:items-end"><label class="text-sm font-medium t-ink">Status saat ini<select v-model="form.status" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)" @change="applyFilters"><option :value="null">Semua status</option><option v-for="(label, value) in statusLabels" :key="value" :value="value">{{ label }}</option></select></label><button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="isLoading" @click="closeDrilldown">Tutup detail</button></div></div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat detail Course"><div v-for="item in 3" :key="item" class="skeleton h-16 rounded-xl"></div></div>
                <EmptyState v-else-if="!drilldown.assignments || drilldown.assignments.data.length === 0" message="Belum ada siklus yang sesuai dengan status dan rentang ini." />
                <template v-else>
                    <BaseTableContainer aria-label="Detail siklus Course"><table class="w-full min-w-[860px] text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Learner</th><th class="px-4 py-3 font-medium">Versi dipatok</th><th class="px-4 py-3 font-medium">Ditugaskan</th><th class="px-4 py-3 font-medium">Dimulai</th><th class="px-4 py-3 font-medium">Selesai</th><th class="px-5 py-3 font-medium">Status saat ini</th></tr></thead><tbody><tr v-for="assignment in drilldown.assignments.data" :key="assignment.id" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ assignment.learner }}</p><p class="mt-1 text-xs t-muted">{{ assignment.email }}</p></td><td class="px-4 py-4 t-ink">{{ assignment.version }}</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ formatDate(assignment.assigned_at, true) }} UTC</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ assignment.started_at ? `${formatDate(assignment.started_at, true)} UTC` : '—' }}</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ assignment.completed_at ? `${formatDate(assignment.completed_at, true)} UTC` : '—' }}</td><td class="px-5 py-4"><BaseBadge :variant="statusVariant(assignment.status)">{{ statusLabels[assignment.status] }}</BaseBadge></td></tr></tbody></table></BaseTableContainer>
                    <nav v-if="drilldown.assignments.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman detail Course"><Link v-for="link in drilldown.assignments.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :class="link.active ? 't-brand' : 't-muted'" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </template>
            </section>

            <section v-if="form.view === 'program'" class="card overflow-hidden" aria-labelledby="program-performance-title">
                <div class="flex flex-col gap-4 border-b p-5 lg:flex-row lg:items-end lg:justify-between sm:p-6" style="border-color: var(--line)">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide t-brand">Program Performance</p>
                        <h2 id="program-performance-title" class="mt-1 font-display text-2xl font-semibold t-ink">Kinerja Program berbasis snapshot</h2>
                        <p class="mt-1 max-w-3xl text-sm t-muted">Cohort dipilih dari waktu Program dijadwalkan. Penyelesaian peserta dan penyelesaian sel Course ditampilkan terpisah.</p>
                    </div>
                    <label class="text-sm font-medium t-ink">
                        Status Program
                        <select v-model="form.program_status" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)" @change="form.program = null; applyFilters()">
                            <option :value="null">Aktif dan historis non-batal</option>
                            <option v-for="(label, value) in programStatusLabels" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </label>
                </div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat kinerja Program"><div v-for="item in 4" :key="item" class="skeleton h-20 rounded-xl"></div></div>
                <EmptyState v-else-if="programs.programs.data.length === 0" message="Belum ada Program yang dijadwalkan dalam rentang dan status ini." />
                <template v-else>
                    <BaseTableContainer aria-label="Kinerja Program">
                        <table class="w-full min-w-[1100px] text-sm">
                            <thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Program</th><th class="px-3 py-3 text-right font-medium">Target learner</th><th class="px-3 py-3 text-right font-medium">Sel diharapkan</th><th class="px-3 py-3 text-right font-medium">Peserta selesai</th><th class="px-3 py-3 text-right font-medium">Sel selesai</th><th class="px-3 py-3 text-right font-medium">Blocked</th><th class="px-3 py-3 text-right font-medium">Terlambat</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead>
                            <tbody><tr v-for="program in programs.programs.data" :key="program.id" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ program.name }}</p><div class="mt-1 flex flex-wrap gap-2 text-xs t-muted"><span>{{ programStatusLabels[program.status] }}</span><span>·</span><span>{{ completionPolicyLabels[program.completion_policy] }}</span><span>·</span><span>{{ program.course_count }} Course dipatok</span></div></td><td class="px-3 py-4 text-right font-semibold t-ink">{{ program.targeted_learners }}</td><td class="px-3 py-4 text-right t-ink">{{ program.expected_cells }}</td><td class="px-3 py-4 text-right font-semibold t-ink">{{ percentageLabel(program.participant_completion) }}</td><td class="px-3 py-4 text-right font-semibold t-ink">{{ percentageLabel(program.cell_completion) }}</td><td class="px-3 py-4 text-right t-ink">{{ program.blocked_resolutions }} resolusi · {{ program.blocked_participants }} peserta</td><td class="px-3 py-4 text-right t-ink">{{ program.overdue_participants }}</td><td class="px-5 py-4"><div class="flex gap-2"><button type="button" class="rounded-lg px-3 py-2 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openProgram(program.id)">Detail</button><button type="button" class="rounded-lg px-3 py-2 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="showProgramOrganization(program.id)">Unit historis</button></div></td></tr></tbody>
                        </table>
                    </BaseTableContainer>
                    <nav v-if="programs.programs.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman Program"><Link v-for="link in programs.programs.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </template>
                <div v-if="programs.detail" class="border-t p-5 sm:p-6" style="border-color: var(--line)">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"><div><h3 class="font-display text-xl font-semibold t-ink">Peserta dan versi yang dipatok</h3><p class="mt-1 text-sm t-muted">Blocked tetap berada dalam denominator. Status Program tidak menggantikan bukti penyelesaian assignment.</p></div><button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="closeProgram">Tutup detail</button></div>
                    <div class="mt-4 flex flex-wrap gap-2"><BaseBadge v-for="course in programs.detail.pinned_courses" :key="course.course_version_id" variant="neutral">{{ course.title }} · v{{ course.version_number }}</BaseBadge></div>
                    <BaseTableContainer class="mt-5" aria-label="Peserta Program"><table class="w-full min-w-[820px] text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-4 py-3 font-medium">Learner</th><th class="px-4 py-3 font-medium">Snapshot unit</th><th class="px-4 py-3 text-right font-medium">Course selesai</th><th class="px-4 py-3 text-right font-medium">Blocked</th><th class="px-4 py-3 font-medium">Status belajar</th></tr></thead><tbody><tr v-for="participant in programs.detail.participants.data" :key="participant.id" class="border-b" style="border-color: var(--line)"><td class="px-4 py-4"><p class="font-semibold t-ink">{{ participant.learner }}</p><p class="text-xs t-muted">{{ participant.email }}</p></td><td class="px-4 py-4 t-muted">{{ participant.unit_name_snapshot || 'Tanpa snapshot unit' }}</td><td class="px-4 py-4 text-right t-ink">{{ participant.completed_cells }} / {{ participant.expected_cells }}</td><td class="px-4 py-4 text-right t-ink">{{ participant.blocked_cells }}</td><td class="px-4 py-4"><BaseBadge :variant="participant.state === 'completed' ? 'success' : participant.state === 'blocked' ? 'danger' : 'warning'">{{ participant.state === 'completed' ? 'Selesai penuh' : participant.state === 'blocked' ? 'Terblokir' : 'Belum lengkap' }}</BaseBadge></td></tr></tbody></table></BaseTableContainer>
                </div>
            </section>

            <section v-if="form.view === 'organization'" class="card overflow-hidden" aria-labelledby="organization-title">
                <div class="border-b p-5 sm:p-6" style="border-color: var(--line)">
                    <p class="text-xs font-semibold uppercase tracking-wide t-brand">Organizational Unit</p>
                    <h2 id="organization-title" class="mt-1 font-display text-2xl font-semibold t-ink">Dua lensa organisasi yang tidak dicampur</h2>
                    <p class="mt-1 max-w-3xl text-sm t-muted">Pilih snapshot historis Program atau membership operasional saat ini. Setiap mode memakai denominator dan waktu acuannya sendiri.</p>
                    <div class="mt-5 grid gap-4 md:grid-cols-[auto_minmax(240px,1fr)] md:items-end">
                        <div class="inline-flex rounded-xl border p-1" style="border-color: var(--line)"><button v-for="mode in [{ value: 'historical', label: 'Historis Program' }, { value: 'current', label: 'Membership saat ini' }]" :key="mode.value" type="button" class="min-h-11 rounded-lg px-4 text-sm font-semibold transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :class="form.organization_mode === mode.value ? 't-brand' : 't-muted'" :style="{ background: form.organization_mode === mode.value ? 'var(--brand-soft)' : 'transparent', outlineColor: 'var(--brand)' }" @click="switchOrganizationMode(mode.value)">{{ mode.label }}</button></div>
                        <label v-if="form.organization_mode === 'historical'" class="text-sm font-medium t-ink">Program snapshot<select v-model="form.program" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)" @change="form.unit = null; applyFilters()"><option :value="null">Pilih Program</option><option v-for="program in programs.programs.data" :key="program.id" :value="program.id">{{ program.name }}</option></select></label>
                    </div>
                </div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat laporan organisasi"><div v-for="item in 3" :key="item" class="skeleton h-20 rounded-xl"></div></div>
                <EmptyState v-else-if="!organization.available" :message="organization.reason" />
                <EmptyState v-else-if="organization.units.data.length === 0" message="Belum ada unit atau cohort assignment untuk mode ini." />
                <template v-else>
                    <div class="border-b px-5 py-4 text-sm t-muted" style="border-color: var(--line)">{{ organization.definition }}</div>
                    <BaseTableContainer aria-label="Kinerja unit organisasi"><table class="w-full min-w-[820px] text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Unit</th><th class="px-4 py-3 text-right font-medium">{{ form.organization_mode === 'historical' ? 'Target snapshot' : 'Learner aktif' }}</th><th class="px-4 py-3 text-right font-medium">{{ form.organization_mode === 'historical' ? 'Selesai penuh' : 'Siklus ditugaskan' }}</th><th class="px-4 py-3 text-right font-medium">Tingkat selesai</th><th class="px-4 py-3 text-right font-medium">{{ form.organization_mode === 'historical' ? 'Peserta blocked' : 'Perlu perhatian' }}</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead><tbody><tr v-for="unit in organization.units.data" :key="unit.unit_id_snapshot || unit.unit_id" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ unit.unit_name_snapshot || unit.unit_name }}</p><p class="mt-1 text-xs t-muted">{{ unit.unit_code_snapshot || unit.unit_code }}<span v-if="form.organization_mode === 'current'"> · {{ unit.is_active ? 'Aktif' : 'Nonaktif' }}</span></p></td><td class="px-4 py-4 text-right t-ink">{{ form.organization_mode === 'historical' ? unit.targeted_learners : unit.active_learners }}</td><td class="px-4 py-4 text-right t-ink">{{ form.organization_mode === 'historical' ? unit.fully_completed : unit.assignment_cycles }}</td><td class="px-4 py-4 text-right font-semibold t-ink">{{ form.organization_mode === 'historical' ? percentageLabel(unit.completion) : (unit.completion_rate === null ? '—' : `${unit.completed} / ${unit.denominator} · ${unit.completion_rate.toFixed(1)}%`) }}</td><td class="px-4 py-4 text-right t-ink">{{ form.organization_mode === 'historical' ? unit.blocked_participants : unit.needs_attention }}</td><td class="px-5 py-4"><button type="button" class="rounded-lg px-3 py-2 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openUnit(unit.unit_id_snapshot || unit.unit_id)">Lihat learner</button></td></tr></tbody></table></BaseTableContainer>
                    <div v-if="organization.learners" class="border-t p-5 sm:p-6" style="border-color: var(--line)"><div class="flex items-center justify-between gap-3"><h3 class="font-display text-xl font-semibold t-ink">Learner pada unit terpilih</h3><button type="button" class="btn btn-secondary min-h-11" @click="form.unit = null; applyFilters()">Tutup</button></div><div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><article v-for="learner in organization.learners.data" :key="learner.id" class="rounded-xl border p-4" style="border-color: var(--line)"><p class="font-semibold t-ink">{{ learner.name }}</p><p class="mt-1 text-xs t-muted">{{ learner.email }}</p><p class="mt-3 text-right text-sm t-ink">{{ form.organization_mode === 'historical' ? learner.completed_cells : learner.completed }} / {{ form.organization_mode === 'historical' ? learner.expected_cells : learner.denominator }} selesai</p></article></div></div>
                </template>
            </section>

            <section v-if="form.view === 'topic'" class="card overflow-hidden" aria-labelledby="topic-title">
                <div class="border-b p-5 sm:p-6" style="border-color: var(--line)"><p class="text-xs font-semibold uppercase tracking-wide t-brand">Topic Performance</p><h2 id="topic-title" class="mt-1 font-display text-2xl font-semibold t-ink">Cakupan taxonomy pada versi yang dipatok</h2><p class="mt-1 max-w-3xl text-sm t-muted">{{ topics.definitions.warning }}</p></div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat kinerja topik"><div v-for="item in 3" :key="item" class="skeleton h-20 rounded-xl"></div></div>
                <EmptyState v-else-if="topics.topics.data.length === 0" message="Belum ada assignment bertopik dalam rentang ini." />
                <template v-else>
                    <BaseTableContainer aria-label="Kinerja topik"><table class="w-full min-w-[820px] text-sm"><thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Topik</th><th class="px-4 py-3 text-right font-medium">Siklus ditugaskan</th><th class="px-4 py-3 text-right font-medium">Learner unik</th><th class="px-4 py-3 text-right font-medium">Penyelesaian cohort</th><th class="px-4 py-3 text-right font-medium">Perlu perhatian</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead><tbody><tr v-for="topic in topics.topics.data" :key="topic.code" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ topic.name }}</p><p class="mt-1 text-xs t-muted">{{ topic.code }} · {{ topic.is_active ? 'Aktif' : 'Historis' }}</p></td><td class="px-4 py-4 text-right t-ink">{{ topic.assignment_cycles }}</td><td class="px-4 py-4 text-right t-ink">{{ topic.unique_learners }}</td><td class="px-4 py-4 text-right font-semibold t-ink">{{ topic.completion_rate === null ? '—' : `${topic.completed} / ${topic.denominator} · ${topic.completion_rate.toFixed(1)}%` }}</td><td class="px-4 py-4 text-right t-ink">{{ topic.needs_attention }}</td><td class="px-5 py-4"><button type="button" class="rounded-lg px-3 py-2 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openTopic(topic.code)">Lihat assignment</button></td></tr></tbody></table></BaseTableContainer>
                    <div v-if="topics.detail" class="border-t p-5 sm:p-6" style="border-color: var(--line)"><div class="flex items-center justify-between gap-3"><div><h3 class="font-display text-xl font-semibold t-ink">Assignment topik {{ topics.detail.code }}</h3><p class="mt-1 text-sm t-muted">CourseVersion yang ditampilkan adalah versi historis yang dipatok assignment.</p></div><button type="button" class="btn btn-secondary min-h-11" @click="closeTopic">Tutup</button></div><div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><article v-for="assignment in topics.detail.assignments.data" :key="assignment.id" class="rounded-xl border p-4" style="border-color: var(--line)"><p class="font-semibold t-ink">{{ assignment.learner }}</p><p class="mt-1 text-xs t-muted">{{ assignment.version }}</p><div class="mt-3 flex items-center justify-between gap-3"><span class="text-xs t-muted">{{ formatDate(assignment.assigned_at) }}</span><BaseBadge :variant="statusVariant(assignment.status)">{{ statusLabels[assignment.status] }}</BaseBadge></div></article></div></div>
                </template>
            </section>

            <section v-if="form.view === 'path'" class="card overflow-hidden" aria-labelledby="path-title">
                <div class="border-b p-5 sm:p-6" style="border-color: var(--line)">
                    <p class="text-xs font-semibold uppercase tracking-wide t-brand">Learning Path Performance</p>
                    <h2 id="path-title" class="mt-1 font-display text-2xl font-semibold t-ink">Kinerja Path berbasis snapshot penugasan</h2>
                    <p class="mt-1 max-w-3xl text-sm t-muted">Nama, urutan Course, required/optional, dan versi berasal dari snapshot historis. Pembatalan tetap terlihat tetapi dikecualikan dari denominator penyelesaian.</p>
                </div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat kinerja Path"><div v-for="item in 4" :key="item" class="skeleton h-20 rounded-xl"></div></div>
                <div v-else-if="hasErrors" class="p-6"><div class="rounded-xl border p-4 text-sm" role="alert" style="border-color: var(--danger); color: var(--danger)">Laporan Path belum dapat ditampilkan karena filter tidak valid.</div></div>
                <EmptyState v-else-if="paths.paths.data.length === 0" message="Belum ada Path yang ditugaskan dalam rentang ini." />
                <template v-else>
                    <BaseTableContainer class="hidden md:block" aria-label="Kinerja Learning Path">
                        <table class="w-full min-w-[1100px] text-sm">
                            <thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Path snapshot</th><th class="px-3 py-3 text-right font-medium">Diterbitkan</th><th class="px-3 py-3 text-right font-medium">Aktif</th><th class="px-3 py-3 text-right font-medium">Selesai</th><th class="px-3 py-3 text-right font-medium">Dibatalkan</th><th class="px-3 py-3 text-right font-medium">Tingkat selesai</th><th class="px-3 py-3 text-right font-medium">Course wajib</th><th class="px-3 py-3 text-right font-medium">Perlu perhatian</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead>
                            <tbody><tr v-for="path in paths.paths.data" :key="`${path.learning_path_id}-${path.code_snapshot}-${path.name_snapshot}`" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ path.name_snapshot }}</p><p class="mt-1 text-xs t-muted">{{ path.code_snapshot }}</p></td><td class="px-3 py-4 text-right t-ink">{{ path.issued }}</td><td class="px-3 py-4 text-right t-ink">{{ path.active }}</td><td class="px-3 py-4 text-right t-ink">{{ path.completed }}</td><td class="px-3 py-4 text-right t-ink">{{ path.cancelled }}</td><td class="px-3 py-4 text-right font-semibold t-ink">{{ percentageLabel(path.completion) }}</td><td class="px-3 py-4 text-right font-semibold t-ink">{{ percentageLabel(path.required_progress) }}</td><td class="px-3 py-4 text-right"><BaseBadge :variant="path.blocked_active > 0 ? 'warning' : 'neutral'">{{ path.blocked_active }} administrator</BaseBadge></td><td class="px-5 py-4"><button type="button" class="rounded-lg px-3 py-2 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openPath(path.learning_path_id)">Lihat assignment</button></td></tr></tbody>
                        </table>
                    </BaseTableContainer>
                    <div class="space-y-3 p-4 md:hidden">
                        <article v-for="path in paths.paths.data" :key="`path-card-${path.learning_path_id}-${path.name_snapshot}`" class="rounded-2xl border p-4" style="border-color: var(--line)">
                            <h3 class="font-semibold t-ink">{{ path.name_snapshot }}</h3>
                            <p class="mt-1 text-xs t-muted">{{ path.code_snapshot }}</p>
                            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                                <div><dt class="t-muted">Diterbitkan</dt><dd class="text-right font-semibold t-ink">{{ path.issued }}</dd></div>
                                <div><dt class="t-muted">Aktif</dt><dd class="text-right font-semibold t-ink">{{ path.active }}</dd></div>
                                <div><dt class="t-muted">Selesai</dt><dd class="text-right font-semibold t-ink">{{ path.completed }}</dd></div>
                                <div><dt class="t-muted">Dibatalkan</dt><dd class="text-right font-semibold t-ink">{{ path.cancelled }}</dd></div>
                                <div class="col-span-2"><dt class="t-muted">Tingkat selesai</dt><dd class="text-right font-semibold t-ink">{{ percentageLabel(path.completion) }}</dd></div>
                                <div class="col-span-2"><dt class="t-muted">Course wajib</dt><dd class="text-right font-semibold t-ink">{{ percentageLabel(path.required_progress) }}</dd></div>
                                <div class="col-span-2"><dt class="t-muted">Perlu perhatian</dt><dd class="text-right font-semibold t-ink">{{ path.blocked_active }}</dd></div>
                            </dl>
                            <button type="button" class="btn btn-secondary mt-4 min-h-11 w-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="openPath(path.learning_path_id)">Lihat assignment</button>
                        </article>
                    </div>
                    <nav v-if="paths.paths.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman kinerja Path"><Link v-for="link in paths.paths.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </template>
                <div v-if="paths.detail" class="border-t p-5 sm:p-6" style="border-color: var(--line)">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"><div><h3 class="font-display text-xl font-semibold t-ink">Assignment Path</h3><p class="mt-1 text-sm t-muted">Course ditampilkan sesuai urutan dan versi snapshot saat Path diterbitkan.</p></div><button type="button" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" @click="closePath">Tutup detail</button></div>
                    <div v-if="paths.detail.assignments.data.length === 0" class="mt-4"><EmptyState message="Belum ada assignment Path pada cohort ini." /></div>
                    <div v-else class="mt-5 space-y-4">
                        <article v-for="assignment in paths.detail.assignments.data" :key="assignment.id" class="rounded-2xl border p-4 sm:p-5" style="border-color: var(--line)">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"><div><p class="font-semibold t-ink">{{ assignment.learner }}</p><p class="mt-1 text-xs t-muted">{{ assignment.email }} · {{ assignment.name_snapshot }}</p></div><div class="flex flex-wrap items-center gap-2"><BaseBadge :variant="statusVariant(assignment.status)">{{ statusLabels[assignment.status] || assignment.status }}</BaseBadge><BaseBadge v-if="assignment.blocked" variant="warning">Perlu perhatian administrator</BaseBadge></div></div>
                            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-5">
                                <div><dt class="t-muted">Ditugaskan</dt><dd class="mt-1 t-ink">{{ formatDate(assignment.assigned_at, true) }} UTC</dd></div>
                                <div><dt class="t-muted">Selesai</dt><dd class="mt-1 t-ink">{{ assignment.completed_at ? `${formatDate(assignment.completed_at, true)} UTC` : '—' }}</dd></div>
                                <div><dt class="t-muted">Dibatalkan</dt><dd class="mt-1 t-ink">{{ assignment.cancelled_at ? `${formatDate(assignment.cancelled_at, true)} UTC` : '—' }}</dd></div>
                                <div><dt class="t-muted">Course wajib</dt><dd class="mt-1 text-right font-semibold t-ink">{{ percentageLabel(assignment.required_progress) }}</dd></div>
                            </dl>
                            <div class="mt-3 text-right"><Link :href="assignment.detail_url" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Buka detail</Link></div>
                            <ol class="mt-4 space-y-2" aria-label="Course snapshot"><li v-for="course in assignment.courses" :key="`${assignment.id}-${course.position}`" class="flex flex-col gap-2 rounded-xl border px-3 py-3 text-sm sm:flex-row sm:items-center sm:justify-between" style="border-color: var(--line)"><span class="t-ink"><strong>{{ course.position }}. {{ course.title }}</strong> · v{{ course.version_number }}</span><span class="flex items-center gap-2"><BaseBadge :variant="course.required ? 'info' : 'neutral'">{{ course.required ? 'Wajib' : 'Opsional' }}</BaseBadge><BaseBadge :variant="statusVariant(course.assignment_status)">{{ statusLabels[course.assignment_status] }}</BaseBadge></span></li></ol>
                        </article>
                    </div>
                    <nav v-if="paths.detail.assignments.last_page > 1" class="mt-4 flex flex-wrap items-center justify-center gap-2" aria-label="Halaman assignment Path"><Link v-for="link in paths.detail.assignments.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </div>
            </section>

            <section v-if="form.view === 'remediation'" class="space-y-5" aria-labelledby="remediation-title">
                <div class="card p-5 sm:p-6"><p class="text-xs font-semibold uppercase tracking-wide t-brand">Targeted Remediation Outcomes</p><div class="mt-1 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between"><div><h2 id="remediation-title" class="font-display text-2xl font-semibold t-ink">Hasil pembelajaran tambahan terarah</h2><p class="mt-1 max-w-3xl text-sm t-muted">Cohort berasal dari waktu remediasi diterbitkan. Alasan administratif tidak ditampilkan.</p></div><label class="text-sm font-medium t-ink">Status remediasi<select v-model="form.remediation_status" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)" :disabled="isLoading" @change="applyFilters"><option :value="null">Semua status</option><option v-for="(label, value) in remediationStatusLabels" :key="value" :value="value">{{ label }}</option></select></label></div></div>
                <div v-if="isLoading" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Memuat ringkasan remediasi"><div v-for="item in 5" :key="item" class="skeleton h-32 rounded-2xl"></div></div>
                <div v-else-if="hasErrors" class="card p-5"><div class="rounded-xl border p-4 text-sm" role="alert" style="border-color: var(--danger); color: var(--danger)">Laporan remediasi belum dapat ditampilkan karena filter tidak valid.</div></div>
                <template v-else>
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5"><article v-for="metric in [{ label: 'Diterbitkan', value: remediations.summary.issued }, { label: 'Aktif', value: remediations.summary.active }, { label: 'Selesai', value: remediations.summary.completed }, { label: 'Dibatalkan', value: remediations.summary.cancelled }]" :key="metric.label" class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">{{ metric.label }}</p><p class="mt-3 text-right font-display text-4xl font-bold t-ink">{{ metric.value }}</p></article><article class="card p-5"><p class="text-xs font-semibold uppercase tracking-wide t-muted">Tingkat selesai</p><p class="mt-3 text-right font-display text-xl font-bold t-ink">{{ percentageLabel(remediations.summary.completion) }}</p></article></div>
                    <div class="grid gap-5 lg:grid-cols-2"><section class="card p-5" aria-labelledby="source-distribution-title"><h3 id="source-distribution-title" class="font-display text-lg font-semibold t-ink">Course sumber</h3><EmptyState v-if="remediations.source_distribution.length === 0" message="Belum ada distribusi Course sumber." /><ol v-else class="mt-4 space-y-3"><li v-for="row in remediations.source_distribution" :key="row.course_version_id" class="flex items-center justify-between gap-4 rounded-xl border p-3" style="border-color: var(--line)"><span class="t-ink">{{ row.title }} · v{{ row.version_number }}</span><strong class="text-right t-ink">{{ row.count }}</strong></li></ol></section><section class="card p-5" aria-labelledby="target-distribution-title"><h3 id="target-distribution-title" class="font-display text-lg font-semibold t-ink">Course target</h3><EmptyState v-if="remediations.target_distribution.length === 0" message="Belum ada distribusi Course target." /><ol v-else class="mt-4 space-y-3"><li v-for="row in remediations.target_distribution" :key="row.course_version_id" class="flex items-center justify-between gap-4 rounded-xl border p-3" style="border-color: var(--line)"><span class="t-ink">{{ row.title }} · v{{ row.version_number }}</span><strong class="text-right t-ink">{{ row.count }}</strong></li></ol></section></div>
                    <section class="card overflow-hidden" aria-labelledby="remediation-detail-title">
                        <div class="border-b p-5 sm:p-6" style="border-color: var(--line)"><h3 id="remediation-detail-title" class="font-display text-xl font-semibold t-ink">Detail remediasi</h3><p class="mt-1 text-sm t-muted">Target yang dibatalkan tetap ditandai aman dan tidak diubah otomatis oleh laporan.</p></div>
                        <EmptyState v-if="remediations.detail.data.length === 0" message="Belum ada remediasi pada rentang dan status ini." />
                        <BaseTableContainer v-else aria-label="Detail remediasi">
                            <table class="w-full min-w-[1260px] text-sm">
                                <thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Learner</th><th class="px-4 py-3 font-medium">Sumber</th><th class="px-4 py-3 font-medium">Target</th><th class="px-4 py-3 font-medium">Diterbitkan</th><th class="px-4 py-3 font-medium">Selesai</th><th class="px-4 py-3 font-medium">Dibatalkan</th><th class="px-4 py-3 font-medium">Status</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead>
                                <tbody><tr v-for="row in remediations.detail.data" :key="row.id" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ row.learner }}</p><p class="text-xs t-muted">{{ row.email }}</p></td><td class="px-4 py-4"><p class="t-ink">{{ row.source.course }} · v{{ row.source.version_number }}</p><p class="mt-1 text-xs t-muted">{{ row.source.quiz }}</p></td><td class="px-4 py-4"><p class="t-ink">{{ row.target.course }} · v{{ row.target.version_number }}</p><BaseBadge v-if="row.target.blocked" class="mt-1" variant="warning">Target dibatalkan</BaseBadge><p v-else class="mt-1 text-xs t-muted">{{ statusLabels[row.target.assignment_status] }}</p></td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ formatDate(row.assigned_at, true) }} UTC</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ row.completed_at ? `${formatDate(row.completed_at, true)} UTC` : '—' }}</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ row.cancelled_at ? `${formatDate(row.cancelled_at, true)} UTC` : '—' }}</td><td class="px-4 py-4"><BaseBadge :variant="row.status === 'completed' ? 'success' : row.status === 'cancelled' ? 'danger' : 'info'">{{ remediationStatusLabels[row.status] }}</BaseBadge></td><td class="px-5 py-4"><Link :href="row.detail_url" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Buka detail</Link></td></tr></tbody>
                            </table>
                        </BaseTableContainer>
                        <nav v-if="remediations.detail.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman detail remediasi"><Link v-for="link in remediations.detail.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                    </section>
                </template>
            </section>

            <section v-if="form.view === 'needs_attention'" class="card overflow-hidden" aria-labelledby="attention-title">
                <div class="border-b p-5 sm:p-6" style="border-color: var(--line)">
                    <p class="text-xs font-semibold uppercase tracking-wide t-brand">Current Action Queue</p>
                    <div class="mt-1 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                        <div><h2 id="attention-title" class="font-display text-2xl font-semibold t-ink">Perlu perhatian administrator</h2><p class="mt-1 max-w-3xl text-sm t-muted">Queue ini mengikuti state saat ini dan event Quiz authoritative; rentang tanggal tidak menyembunyikan kasus lama yang masih unresolved.</p></div>
                        <a v-if="canExport" :href="exportAttentionUrl" class="btn btn-primary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" aria-label="Ekspor queue Perlu perhatian sebagai CSV"><svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14" /></svg>Ekspor CSV</a>
                    </div>
                    <form class="mt-5 grid gap-4 md:grid-cols-3 lg:grid-cols-[1fr_1fr_1fr_auto]" @submit.prevent="applyAttentionFilters"><label class="text-sm font-medium t-ink">Course<select v-model="form.course" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)"><option :value="null">Semua Course</option><option v-for="course in attention.filter_options.courses" :key="course.id" :value="course.id">{{ course.title }}</option></select></label><label class="text-sm font-medium t-ink">Unit saat ini<select v-model="form.unit" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)"><option :value="null">Semua unit</option><option v-for="unit in attention.filter_options.units" :key="unit.id" :value="unit.id">{{ unit.name }}</option></select></label><label class="text-sm font-medium t-ink">Status remediasi<select v-model="form.attention_remediation_state" class="mt-1 min-h-11 w-full rounded-xl border bg-transparent px-3 transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="border-color: var(--line); outline-color: var(--brand)"><option :value="null">Semua status</option><option v-for="(label, value) in remediationStateLabels" :key="value" :value="value">{{ label }}</option></select></label><button type="submit" class="btn btn-secondary min-h-11 self-end focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)" :disabled="isLoading">{{ isLoading ? 'Memproses…' : 'Terapkan filter' }}</button></form>
                </div>
                <div v-if="isLoading" class="space-y-3 p-6" aria-label="Memuat queue Perlu perhatian"><div v-for="item in 4" :key="item" class="skeleton h-20 rounded-xl"></div></div>
                <div v-else-if="hasErrors" class="p-6"><div class="rounded-xl border p-4 text-sm" role="alert" style="border-color: var(--danger); color: var(--danger)">Queue belum dapat ditampilkan karena filter tidak valid.</div></div>
                <EmptyState v-else-if="attention.queue.data.length === 0" message="Tidak ada assignment yang saat ini memerlukan perhatian administrator." />
                <template v-else>
                    <BaseTableContainer aria-label="Queue Course yang perlu perhatian">
                        <table class="w-full min-w-[1320px] text-sm">
                            <thead><tr class="border-b text-left t-muted" style="border-color: var(--line)"><th class="px-5 py-3 font-medium">Learner</th><th class="px-4 py-3 font-medium">Course dipatok</th><th class="px-4 py-3 font-medium">Quiz</th><th class="px-4 py-3 font-medium">Sejak</th><th class="px-4 py-3 text-right font-medium">Percobaan</th><th class="px-4 py-3 font-medium">Tambahan percobaan</th><th class="px-4 py-3 font-medium">Unit saat ini</th><th class="px-4 py-3 font-medium">Remediasi</th><th class="px-5 py-3 font-medium">Tindakan</th></tr></thead>
                            <tbody><tr v-for="row in attention.queue.data" :key="`${row.email}-${row.course}-${row.quiz}`" class="border-b transition-colors duration-150 hover:bg-surface-2" style="border-color: var(--line)"><td class="px-5 py-4"><p class="font-semibold t-ink">{{ row.learner }}</p><p class="mt-1 text-xs t-muted">{{ row.email }}</p></td><td class="px-4 py-4 t-ink">{{ row.course }} · v{{ row.version_number }}</td><td class="px-4 py-4 t-ink">{{ row.quiz }}</td><td class="px-4 py-4 whitespace-nowrap t-muted">{{ formatDate(row.needs_attention_at, true) }} UTC</td><td class="px-4 py-4 text-right font-semibold t-ink">{{ row.attempts.used }} / {{ row.attempts.limit }}</td><td class="px-4 py-4"><BaseBadge :variant="row.extra_attempt.granted ? 'info' : 'neutral'">{{ row.extra_attempt.label }}</BaseBadge></td><td class="px-4 py-4 t-ink">{{ row.current_unit || 'Belum ada membership unit' }}</td><td class="px-4 py-4"><BaseBadge :variant="row.remediation.state === 'completed' ? 'success' : row.remediation.state === 'active' ? 'info' : row.remediation.state === 'cancelled' ? 'danger' : 'warning'">{{ row.remediation.label }}</BaseBadge></td><td class="px-5 py-4"><Link :href="row.detail_url" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold t-brand transition duration-150 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Buka assignment</Link></td></tr></tbody>
                        </table>
                    </BaseTableContainer>
                    <nav v-if="attention.queue.last_page > 1" class="flex flex-wrap items-center justify-center gap-2 border-t p-4" style="border-color: var(--line)" aria-label="Halaman queue Perlu perhatian"><Link v-for="link in attention.queue.links" :key="link.label" :href="link.url || '#'" class="min-h-11 min-w-11 rounded-xl border px-3 py-2 text-center text-sm transition duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" :style="{ borderColor: 'var(--line)', outlineColor: 'var(--brand)', pointerEvents: link.url ? 'auto' : 'none', opacity: link.url ? 1 : 0.5 }" v-html="link.label"></Link></nav>
                </template>
            </section>

            <section class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6" aria-labelledby="ctf-entry-title">
                <div class="flex items-start gap-4"><span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl t-brand" style="background: var(--brand-soft)"><svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m6 10V5m6 14v-7m4 7H2" /></svg></span><div><h2 id="ctf-entry-title" class="font-display text-lg font-semibold t-ink">CTF Analytics</h2><p class="mt-1 text-sm t-muted">Analitik CTF tetap terpisah dari kontrak metrik Course.</p></div></div>
                <Link :href="route('tenant.reports.ctf')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">Buka CTF Analytics<svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg></Link>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.report-date-input {
    color: var(--ink) !important;
    -webkit-text-fill-color: var(--ink);
    color-scheme: light dark;
    opacity: 1;
}

.report-date-input::-webkit-datetime-edit,
.report-date-input::-webkit-datetime-edit-fields-wrapper,
.report-date-input::-webkit-datetime-edit-text,
.report-date-input::-webkit-datetime-edit-day-field,
.report-date-input::-webkit-datetime-edit-month-field,
.report-date-input::-webkit-datetime-edit-year-field {
    color: var(--ink);
    -webkit-text-fill-color: var(--ink);
}

@media (prefers-reduced-motion: reduce) {
    .transition,
    [class*="transition-"] {
        transition: none !important;
    }
}
</style>
