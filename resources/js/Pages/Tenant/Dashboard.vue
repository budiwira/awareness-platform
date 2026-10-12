<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseCard } from '@/Components';
import ScoreRing from '@/Components/ScoreRing.vue';

const props = defineProps({
    stats: Object,
    phishingStats: Object,
    courseStats: Object,
});

const tierPercent = (count) => {
    const total = props.stats.tier_baik + props.stats.tier_cukup + props.stats.tier_perlu_perbaikan + props.stats.tier_belum_mengerjakan;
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
                    class="inline-flex min-h-[44px] items-center justify-center rounded-full px-5 py-2 font-semibold text-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2"
                    style="background: var(--brand)"
                >
                    {{ isExpired ? 'Lihat paket & ajukan upgrade' : 'Lihat paket' }}
                </Link>
            </div>
        </BaseCard>

        <Link :href="route('tenant.course-assignments.index')" class="card mb-8 flex min-h-[44px] flex-col gap-4 p-6 transition duration-150 hover:shadow-md active:scale-[.995] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] sm:flex-row sm:items-center sm:justify-between">
            <div><h2 class="font-display text-lg font-semibold t-ink">Penugasan Course</h2><p class="mt-1 text-sm t-muted">{{ courseStats.active }} aktif · {{ courseStats.completed }} selesai · {{ courseStats.needs_attention }} perlu perhatian</p></div>
            <span class="font-semibold" style="color: var(--brand-contrast)">Kelola Course →</span>
        </Link>

        <!-- Stats utama dengan ScoreRing -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <BaseCard>
                <div class="flex flex-col items-center">
                    <ScoreRing :value="stats.avg_awareness_score" :size="120" label="Rata-rata Skor Kesadaran" />
                </div>
            </BaseCard>

            <BaseCard>
                <div class="flex flex-col items-center">
                    <ScoreRing :value="stats.completion_rate" :size="120" label="Tingkat Penyelesaian" />
                </div>
            </BaseCard>

            <BaseCard title="Distribusi Kesadaran">
                <div class="space-y-2">
                    <div class="flex items-center justify-between text-sm">
                        <span class="chip-brand">Baik</span>
                        <span class="font-semibold" style="color: var(--ink)">{{ stats.tier_baik }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm">
                        <span class="badge-warn">Cukup</span>
                        <span class="font-semibold" style="color: var(--ink)">{{ stats.tier_cukup }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm">
                        <span class="badge-danger">Perlu Perbaikan</span>
                        <span class="font-semibold" style="color: var(--ink)">{{ stats.tier_perlu_perbaikan }}</span>
                    </div>
                    <div class="flex items-center justify-between text-sm">
                        <span class="t-muted">Belum Mengerjakan</span>
                        <span class="font-semibold" style="color: var(--ink)">{{ stats.tier_belum_mengerjakan }}</span>
                    </div>
                </div>
            </BaseCard>
        </div>

        <!-- Distribusi visual bar -->
        <BaseCard title="Distribusi Visual" class="mb-8">
            <div class="flex gap-1 h-8 rounded-lg overflow-hidden">
                <div
                    v-if="stats.tier_baik > 0"
                    class="transition-all"
                    style="background: var(--brand)"
                    :style="{ width: tierPercent(stats.tier_baik) + '%' }"
                    :title="`Baik: ${stats.tier_baik}`"
                ></div>
                <div
                    v-if="stats.tier_cukup > 0"
                    class="transition-all"
                    style="background: var(--warn)"
                    :style="{ width: tierPercent(stats.tier_cukup) + '%' }"
                    :title="`Cukup: ${stats.tier_cukup}`"
                ></div>
                <div
                    v-if="stats.tier_perlu_perbaikan > 0"
                    class="transition-all"
                    style="background: var(--danger)"
                    :style="{ width: tierPercent(stats.tier_perlu_perbaikan) + '%' }"
                    :title="`Perlu Perbaikan: ${stats.tier_perlu_perbaikan}`"
                ></div>
                <div
                    v-if="stats.tier_belum_mengerjakan > 0"
                    class="transition-all"
                    style="background: var(--line)"
                    :style="{ width: tierPercent(stats.tier_belum_mengerjakan) + '%' }"
                    :title="`Belum Mengerjakan: ${stats.tier_belum_mengerjakan}`"
                ></div>
            </div>
            <div class="flex items-center gap-6 mt-4 text-xs flex-wrap">
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--brand)"></div>
                    <span class="text-xs t-muted">Baik ({{ stats.tier_baik }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--warn)"></div>
                    <span class="text-xs t-muted">Cukup ({{ stats.tier_cukup }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--danger)"></div>
                    <span class="text-xs t-muted">Perlu Perbaikan ({{ stats.tier_perlu_perbaikan }})</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-3 h-3 rounded" style="background: var(--line)"></div>
                    <span style="color: var(--muted)">Belum Mengerjakan ({{ stats.tier_belum_mengerjakan }})</span>
                </div>
            </div>
        </BaseCard>

        <!-- Phishing stats -->
        <BaseCard v-if="phishingStats" class="mb-8">
            <template #header>
                <div class="flex items-center justify-between w-full">
                    <h3 class="font-display font-semibold t-ink">Phishing Awareness</h3>
                    <Link v-if="!isExpired" :href="route('tenant.phishing.index')" class="text-sm text-brand hover:underline">
                        Kelola kampanye
                    </Link>
                </div>
            </template>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Rata-rata Click Rate</div>
                    <div class="font-display text-2xl font-bold t-ink">{{ phishingStats.avg_click_rate }}%</div>
                    <div class="text-xs t-muted mt-1">Lebih rendah lebih baik</div>
                </div>
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Kampanye Terkirim</div>
                    <div class="font-display text-2xl font-bold t-ink">{{ phishingStats.campaigns_sent }}</div>
                    <div class="text-xs t-muted mt-1">Total simulasi</div>
                </div>
                <div class="p-4 rounded-xl bg-surface-alt">
                    <div class="text-xs t-muted mb-1">Pengguna Berisiko</div>
                    <div class="font-display text-2xl font-bold text-danger">{{ phishingStats.users_at_risk }}</div>
                    <div class="text-xs t-muted mt-1">Click rate > 50%</div>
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
                    <p class="text-sm mt-1" style="color: var(--muted)">Skor awareness + ekspor CSV.</p>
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
