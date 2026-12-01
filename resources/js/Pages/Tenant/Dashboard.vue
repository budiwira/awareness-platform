<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseCard } from '@/Components';

const props = defineProps({
    stats: Object,
    phishingStats: Object,
    courseStats: Object,
});

const statePercent = count => {
    const total = props.courseStats.assigned + props.courseStats.in_progress + props.courseStats.needs_attention + props.courseStats.completed;
    return total > 0 ? (count / total * 100).toFixed(1) : 0;
};

const tenantName = computed(() => usePage().props.auth?.user?.tenant_name ?? 'Organisasi');
const lifecycle = computed(() => usePage().props.trial_lifecycle);
const isTrial = computed(() => lifecycle.value?.subscription_type === 'trial');
const isExpired = computed(() => lifecycle.value?.lifecycle_state === 'expired');
const formatDate = (value) => value
    ? new Date(value).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })
    : '—';
</script>

<template>
    <Head title="Tenant Dashboard" />

    <AppLayout title="Dashboard Organisasi">
        <!-- Hero section -->
        <div
            class="rounded-2xl p-8 mb-8 flex flex-col md:flex-row md:items-center md:justify-between gap-6 relative"
            style="background: linear-gradient(140deg, var(--brand) 0%, var(--brand-mid) 55%, var(--brand-strong) 100%)"
        >
            <div>
                <div class="text-sm mb-1 t-on-hero-muted">Organisasi</div>
                <h2 class="font-display text-2xl font-bold t-on-hero">{{ tenantName }}</h2>
                <p class="text-sm mt-2 max-w-xl t-on-hero-muted">
                    Pantau kesiapan keamanan anggota: tugaskan training, jalankan simulasi Tabletop,
                    dan ukur hasilnya lewat laporan awareness.
                </p>
            </div>
            <div class="flex gap-4">
                <div class="rounded-xl px-5 py-3 text-center" style="background: rgba(237,233,254,.1)">
                    <div class="text-2xl font-bold t-on-hero">{{ stats.active_users }}<span class="text-sm t-on-hero-muted">/{{ stats.total_users }}</span></div>
                    <div class="text-[11px] t-on-hero-muted">Anggota Aktif</div>
                </div>
                <div class="rounded-xl px-5 py-3 text-center" style="background: rgba(237,233,254,.1)">
                    <div class="text-2xl font-bold t-on-hero">{{ stats.admins }}</div>
                    <div class="text-[11px] t-on-hero-muted">Admin</div>
                </div>
            </div>
        </div>

        <BaseCard v-if="isTrial" class="mb-8 trial-status-card">
            <div class="grid gap-5 md:grid-cols-[1fr_auto] md:items-center">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="chip-brand">Free Trial</span>
                        <span v-if="isExpired" class="badge-danger">Berakhir</span>
                    </div>
                    <h2 class="mt-3 font-display text-xl font-bold t-ink">
                        {{ isExpired ? 'Free Trial Anda telah berakhir' : `${lifecycle.days_remaining} hari tersisa` }}
                    </h2>
                    <p class="mt-1 text-sm t-muted">
                        {{ isExpired ? 'Data organisasi tetap tersimpan. Ajukan paket untuk mengaktifkan kembali fitur.' : `Berakhir ${formatDate(lifecycle.expires_at)}` }}
                    </p>
                    <p class="mt-2 text-sm font-medium t-ink">
                        {{ lifecycle.users_used }} dari {{ lifecycle.user_limit }} pengguna · Paket {{ lifecycle.package_name }}
                    </p>
                </div>
                <Link
                    :href="route('tenant.billing.index')"
                    class="action-primary inline-flex min-h-[44px] items-center justify-center rounded-full px-5 py-2 font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                >
                    {{ isExpired ? 'Lihat paket & ajukan upgrade' : 'Lihat paket' }}
                </Link>
            </div>
        </BaseCard>

        <Link :href="route('tenant.course-assignments.index')" class="card mb-8 flex min-h-[44px] flex-col gap-4 p-6 transition duration-150 hover:shadow-md active:scale-[.995] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] sm:flex-row sm:items-center sm:justify-between">
            <div><h2 class="font-display text-lg font-semibold t-ink">Penugasan Course</h2><p class="mt-1 text-sm t-muted">{{ courseStats.active }} aktif · {{ courseStats.completed }} selesai · {{ courseStats.needs_attention }} perlu perhatian</p></div>
            <span class="font-semibold" style="color: var(--brand-contrast)">Kelola Course →</span>
        </Link>

        <section class="mb-8" aria-labelledby="course-state-heading">
            <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div><h2 id="course-state-heading" class="font-display text-xl font-bold t-ink">Status pembelajaran Course</h2><p class="mt-1 text-sm t-muted">Jumlah siklus penugasan menurut state authoritative Course, bukan skor komposit.</p></div>
                <p class="text-sm font-semibold tabular-nums t-ink">{{ courseStats.completion_rate === null ? 'Belum ada penugasan' : `${courseStats.completion_rate}% selesai` }}</p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <BaseCard><p class="text-xs font-semibold uppercase tracking-wide t-muted">Ditugaskan</p><p class="mt-2 text-right font-display text-3xl font-bold tabular-nums t-ink">{{ courseStats.assigned }}</p></BaseCard>
                <BaseCard><p class="text-xs font-semibold uppercase tracking-wide t-muted">Sedang dipelajari</p><p class="mt-2 text-right font-display text-3xl font-bold tabular-nums t-ink">{{ courseStats.in_progress }}</p></BaseCard>
                <BaseCard><p class="text-xs font-semibold uppercase tracking-wide t-muted">Perlu perhatian</p><p class="mt-2 text-right font-display text-3xl font-bold tabular-nums" style="color:var(--warn)">{{ courseStats.needs_attention }}</p></BaseCard>
                <BaseCard><p class="text-xs font-semibold uppercase tracking-wide t-muted">Selesai</p><p class="mt-2 text-right font-display text-3xl font-bold tabular-nums t-ink">{{ courseStats.completed }}</p></BaseCard>
            </div>
        </section>

        <BaseCard title="Distribusi state Course" class="mb-8">
            <div class="flex gap-1 h-8 rounded-lg overflow-hidden">
                <div
                    v-if="courseStats.assigned > 0"
                    class="transition-all"
                    style="background: var(--status-ready-fg)"
                    :style="{ width: statePercent(courseStats.assigned) + '%' }"
                    :title="`Ditugaskan: ${courseStats.assigned}`"
                ></div>
                <div
                    v-if="courseStats.in_progress > 0"
                    class="transition-all"
                    style="background: var(--brand)"
                    :style="{ width: statePercent(courseStats.in_progress) + '%' }"
                    :title="`Sedang dipelajari: ${courseStats.in_progress}`"
                ></div>
                <div
                    v-if="courseStats.needs_attention > 0"
                    class="transition-all"
                    style="background: var(--warn)"
                    :style="{ width: statePercent(courseStats.needs_attention) + '%' }"
                    :title="`Perlu perhatian: ${courseStats.needs_attention}`"
                ></div>
                <div
                    v-if="courseStats.completed > 0"
                    class="transition-all"
                    style="background: var(--ok)"
                    :style="{ width: statePercent(courseStats.completed) + '%' }"
                    :title="`Selesai: ${courseStats.completed}`"
                ></div>
            </div>
            <div class="flex items-center gap-6 mt-4 text-xs flex-wrap">
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--status-ready-fg)"></div>
                    <span class="text-xs t-muted">Ditugaskan ({{ courseStats.assigned }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--brand)"></div>
                    <span class="text-xs t-muted">Sedang dipelajari ({{ courseStats.in_progress }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--warn)"></div>
                    <span class="text-xs t-muted">Perlu perhatian ({{ courseStats.needs_attention }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--ok)"></div>
                    <span style="color: var(--muted)">Selesai ({{ courseStats.completed }})</span>
                </div>
            </div>
        </BaseCard>

        <!-- Phishing stats -->
        <BaseCard v-if="phishingStats" class="mb-8">
            <template #header>
                <div class="flex items-center justify-between w-full">
                    <h3 class="font-display font-semibold t-ink">Phishing Awareness</h3>
                    <Link v-if="!isExpired" :href="route('tenant.phishing.index')" class="text-sm text-brand hover:underline">
                        Lihat riwayat
                    </Link>
                </div>
            </template>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Total Kampanye Tercatat</div>
                    <div class="font-display text-2xl font-bold t-ink">{{ phishingStats.campaigns_total }}</div>
                    <div class="text-xs t-muted mt-1">Termasuk draft historis</div>
                </div>
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Klik Tercatat</div>
                    <div class="font-display text-2xl font-bold t-ink">{{ phishingStats.recorded_clicks }}</div>
                    <div class="text-xs t-muted mt-1">Peristiwa klik dengan bukti waktu pada kampanye non-draft</div>
                </div>
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Pengguna dengan Klik Tercatat</div>
                    <div class="font-display text-2xl font-bold t-ink">{{ phishingStats.users_with_recorded_clicks }}</div>
                    <div class="text-xs t-muted mt-1">Jumlah pengguna unik, bukan kategori risiko</div>
                </div>
            </div>
        </BaseCard>

        <!-- Quick actions -->
        <div class="mb-4">
            <div class="text-sm font-medium t-muted">Akses cepat</div>
            <p class="text-sm mt-1 t-muted">Kelola program awareness dan pantau tindak lanjut organisasi.</p>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <Link v-if="!isExpired" :href="route('tenant.course-assignments.index')">
                <BaseCard interactive>
                    <div class="flex items-center justify-between">
                        <div class="font-display font-semibold t-ink">Penugasan Course</div>
                        <span class="text-xs font-medium t-muted">Kelola</span>
                    </div>
                    <p class="text-sm mt-1" style="color: var(--muted)">Tugaskan Course terbit ke learner.</p>
                </BaseCard>
            </Link>
            <Link v-if="!isExpired" :href="route('tenant.ttx.sessions.index')">
                <BaseCard interactive>
                    <div class="flex items-center justify-between">
                        <div class="font-display font-semibold t-ink">Tabletop Sessions</div>
                        <span class="text-xs font-medium t-muted">Buka</span>
                    </div>
                    <p class="text-sm mt-1" style="color: var(--muted)">Siapkan dan jalankan exercise.</p>
                </BaseCard>
            </Link>
            <Link :href="route('tenant.reports')">
                <BaseCard interactive>
                    <div class="flex items-center justify-between">
                        <div class="font-display font-semibold t-ink">Laporan</div>
                        <span class="text-xs font-medium t-muted">Lihat</span>
                    </div>
                    <p class="text-sm mt-1" style="color: var(--muted)">Bukti Course dan riwayat legacy terpisah.</p>
                </BaseCard>
            </Link>
            <Link :href="route('tenant.billing.index')">
                <BaseCard interactive>
                    <div class="flex items-center justify-between">
                        <div class="font-display font-semibold t-ink">Billing</div>
                        <span class="text-xs font-medium t-muted">Kelola</span>
                    </div>
                    <p class="text-sm mt-1" style="color: var(--muted)">Package & langganan organisasi.</p>
                </BaseCard>
            </Link>
        </div>
    </AppLayout>
</template>
