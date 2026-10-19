<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseBadge, BaseTableContainer } from '@/Components';

const props = defineProps({ 
    summary: Object,
    trend: Object,
    risk_tiers: Object,
    users: Array,
    can_export: Boolean,
});

const filterTier = ref('semua');

const getTierLabel = (tier) => {
    const labels = {
        'baik': 'Baik',
        'cukup': 'Cukup',
        'perlu_perbaikan': 'Perlu Perbaikan',
        'belum_mengerjakan': 'Belum Mengerjakan',
    };
    return labels[tier] || tier;
};

const filteredUsers = computed(() => {
    if (filterTier.value === 'semua') return props.users;
    return props.users.filter(u => u.tier === filterTier.value);
});

const tierVariant = (tier) => ({
    baik: 'success',
    cukup: 'warning',
    perlu_perbaikan: 'danger',
    belum_mengerjakan: 'neutral',
}[tier] ?? 'neutral');

const progressBarColor = (score) => {
    if (score >= 80) return 'var(--brand-contrast)';
    if (score >= 60) return 'var(--warn)';
    if (score > 0) return 'var(--danger)';
    return 'var(--muted)';
};

// Simple line chart using SVG
const chartWidth = 800;
const chartHeight = 200;
const padding = 40;

const getChartPath = (data, max = 100) => {
    if (!data || data.length === 0) return '';
    const width = chartWidth - padding * 2;
    const height = chartHeight - padding * 2;
    const stepX = width / (data.length - 1);
    
    return data.map((value, i) => {
        const x = padding + i * stepX;
        const y = padding + height - (value / max) * height;
        return i === 0 ? `M ${x} ${y}` : `L ${x} ${y}`;
    }).join(' ');
};

const completionPath = computed(() => getChartPath(props.trend.completion_trend, 100));
const quizScorePath = computed(() => getChartPath(props.trend.quiz_score_trend, 100));
const phishingPath = computed(() => getChartPath(props.trend.phishing_click_trend, 100));
</script>

<template>
    <Head title="Laporan" />

    <AppLayout title="Laporan & Analitik">
        <div class="mb-8 max-w-3xl">
            <p class="text-sm font-medium t-muted mb-2">Ringkasan keamanan dan pembelajaran tenant</p>
            <h1 class="font-display text-3xl font-bold t-ink mb-2">Laporan &amp; Analitik</h1>
            <p class="t-muted">Pantau perkembangan pelatihan, hasil kuis, dan respons simulasi phishing untuk menentukan tindak lanjut yang tepat.</p>
        </div>

        <section class="card mb-8 flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between" aria-labelledby="ctf-analytics-entry-title">
            <div class="flex items-start gap-4">
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl t-brand" style="background: var(--brand-soft)">
                    <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m6 10V5m6 14v-7m4 7H2" /></svg>
                </span>
                <div>
                    <h2 id="ctf-analytics-entry-title" class="font-display text-xl font-semibold t-ink">CTF Analytics</h2>
                    <p class="mt-1 max-w-2xl text-sm leading-6 t-muted">Tinjau partisipasi, hasil historis, poin kompetitif, dan kelengkapan evidence Security Lab.</p>
                </div>
            </div>
            <Link :href="route('tenant.reports.ctf')" class="btn btn-secondary min-h-11 shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 active:translate-y-px" style="outline-color: var(--brand)">
                Buka CTF Analytics
                <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg>
            </Link>
        </section>

        <!-- Executive Summary Cards -->
        <div class="grid grid-cols-1 md:grid-cols-5 gap-6 mb-8">
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Skor Kesadaran Rata-rata</div>
                <div class="font-display text-4xl font-bold t-ink">{{ summary.avg_awareness_score }}</div>
                <div class="text-xs mt-2 t-muted">Dari seluruh pengguna</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Tingkat Penyelesaian</div>
                <div class="font-display text-4xl font-bold t-ink">{{ summary.completion_rate }}%</div>
                <div class="text-xs mt-2 t-muted">Penugasan pelatihan</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Nilai Kuis Rata-rata</div>
                <div class="font-display text-4xl font-bold t-ink">{{ summary.avg_quiz_score }}</div>
                <div class="text-xs mt-2 t-muted">Dari seluruh percobaan</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Rasio Klik Phishing</div>
                <div class="font-display text-4xl font-bold t-ink">{{ summary.phishing_click_rate }}%</div>
                <div class="text-xs mt-2 t-muted">Semakin rendah semakin baik</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Pengguna Berisiko</div>
                <div class="font-display text-4xl font-bold" style="color: var(--danger)">{{ summary.users_at_risk }}</div>
                <div class="text-xs mt-2 t-muted">Perlu perhatian lanjutan</div>
            </div>
        </div>

        <!-- Trend Chart -->
        <div class="card p-6 mb-8">
            <div class="flex items-start justify-between gap-4 mb-4">
                <div>
                    <div class="font-semibold t-ink">Tren 30 Hari Terakhir</div>
                    <p class="text-sm t-muted mt-1">Perbandingan penyelesaian, nilai kuis, dan klik phishing dari waktu ke waktu.</p>
                </div>
                <span class="badge badge-ok">Skala persentase</span>
            </div>
            <svg :width="chartWidth" :height="chartHeight" class="w-full" style="max-width: 100%; height: auto;">
                <!-- Grid lines -->
                <line v-for="i in 5" :key="'grid-' + i" 
                    :x1="padding" :y1="padding + (chartHeight - padding * 2) * i / 5" 
                    :x2="chartWidth - padding" :y2="padding + (chartHeight - padding * 2) * i / 5" 
                    stroke="var(--line)" stroke-width="1" />
                
                <!-- Completion trend -->
                <path :d="completionPath" stroke="var(--brand)" stroke-width="2" fill="none" />
                
                <!-- Quiz score trend -->
                <path :d="quizScorePath" stroke="var(--brand)" stroke-width="2" fill="none" />
                
                <!-- Phishing click trend -->
                <path :d="phishingPath" stroke="var(--danger)" stroke-width="2" fill="none" />
                
                <!-- Y-axis labels -->
                <text x="10" :y="padding" class="text-xs" fill="var(--muted)">100%</text>
                <text x="10" :y="padding + (chartHeight - padding * 2) / 2" class="text-xs" fill="var(--muted)">50%</text>
                <text x="10" :y="chartHeight - padding" class="text-xs" fill="var(--muted)">0%</text>
            </svg>
            
            <div class="flex items-center gap-6 mt-4 text-sm">
                <div class="flex items-center gap-2">
                    <div class="w-4 h-1 rounded" style="background: var(--brand)"></div>
                    <span class="t-muted">Penyelesaian</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-4 h-1 rounded" style="background: var(--brand)"></div>
                    <span class="t-muted">Nilai kuis</span>
                </div>
                <div class="flex items-center gap-2">
                    <div class="w-4 h-1 rounded" style="background: var(--danger)"></div>
                    <span class="t-muted">Klik phishing</span>
                </div>
            </div>
        </div>

        <!-- Risk Tier Breakdown -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Baik</div>
                <div class="font-display text-3xl font-bold" style="color: var(--brand-contrast)">{{ risk_tiers.baik }}</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Cukup</div>
                <div class="font-display text-3xl font-bold" style="color: var(--warn)">{{ risk_tiers.cukup }}</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Perlu Perbaikan</div>
                <div class="font-display text-3xl font-bold" style="color: var(--danger)">{{ risk_tiers.perlu_perbaikan }}</div>
            </div>
            <div class="card p-6">
                <div class="text-xs mb-2 t-muted">Belum Mengerjakan</div>
                <div class="font-display text-3xl font-bold t-muted">{{ risk_tiers.belum_mengerjakan }}</div>
            </div>
        </div>

        <!-- User Risk Table -->
        <div class="card overflow-hidden">
            <div class="px-6 py-4 flex justify-between items-center border-b" style="border-color: var(--line)">
                <div>
                    <div class="font-semibold t-ink">Risiko per Pengguna</div>
                    <div class="text-sm t-muted mt-1">Gunakan filter untuk meninjau kelompok yang membutuhkan perhatian.</div>
                    <div class="flex items-center gap-2 mt-2 flex-wrap">
                        <button 
                            @click="filterTier = 'semua'" 
                            class="chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                            :class="filterTier === 'semua' ? 'chip-active' : ''"
                        >
                            Semua
                        </button>
                        <button 
                            @click="filterTier = 'baik'" 
                            class="chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                            :class="filterTier === 'baik' ? 'chip-active' : ''"
                        >
                            Baik
                        </button>
                        <button 
                            @click="filterTier = 'cukup'" 
                            class="chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                            :class="filterTier === 'cukup' ? 'chip-active' : ''"
                        >
                            Cukup
                        </button>
                        <button 
                            @click="filterTier = 'perlu_perbaikan'" 
                            class="chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                            :class="filterTier === 'perlu_perbaikan' ? 'chip-active' : ''"
                        >
                            Perlu Perbaikan
                        </button>
                        <button 
                            @click="filterTier = 'belum_mengerjakan'" 
                            class="chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                            :class="filterTier === 'belum_mengerjakan' ? 'chip-active' : ''"
                        >
                            Belum Mengerjakan
                        </button>
                    </div>
                </div>
                <a 
                    v-if="can_export" 
                    :href="route('tenant.reports.export')" 
                    class="btn btn-secondary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                >
                    <svg class="w-4 h-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    Ekspor CSV
                </a>
                <div v-else class="text-sm t-muted max-w-xs text-right">
                    Ekspor belum tersedia pada paket Anda. Hubungi administrator untuk informasi lebih lanjut.
                </div>
            </div>
            <BaseTableContainer v-if="filteredUsers.length > 0" aria-label="Laporan pengguna">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left border-b t-muted" style="border-color: var(--line)">
                        <th class="px-6 py-3 font-medium">Nama</th>
                        <th class="px-6 py-3 font-medium">Email</th>
                        <th class="px-6 py-3 font-medium text-right">Skor Kesadaran</th>
                        <th class="px-6 py-3 font-medium text-right">Penyelesaian</th>
                        <th class="px-6 py-3 font-medium text-right">Klik Phishing</th>
                        <th class="px-6 py-3 font-medium">Tingkat Risiko</th>
                        <th class="px-6 py-3 font-medium">Tindakan</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="user in filteredUsers" :key="user.id" class="border-b transition-colors hover:bg-surface-2" style="border-color: var(--line)">
                        <td class="px-6 py-3">
                            <div class="font-medium t-ink">{{ user.name }}</div>
                        </td>
                        <td class="px-6 py-3 t-muted">{{ user.email }}</td>
                        <td class="px-6 py-3 text-right">
                            <div class="flex items-center justify-end gap-2">
                                <div class="h-1.5 rounded-full overflow-hidden" style="width: 60px; background: var(--surface-2);">
                                    <div
                                        class="h-full rounded-full transition-all"
                                        :style="{ width: user.awareness_score + '%', backgroundColor: progressBarColor(user.awareness_score) }"
                                    ></div>
                                </div>
                                <span class="font-semibold t-ink">{{ user.awareness_score }}</span>
                            </div>
                        </td>
                        <td class="px-6 py-3 text-right font-semibold t-ink">{{ user.completion_rate }}%</td>
                        <td class="px-6 py-3 text-right font-semibold t-ink">{{ user.phishing_clicked }}</td>
                        <td class="px-6 py-3">
                            <BaseBadge :variant="tierVariant(user.tier)">
                                {{ getTierLabel(user.tier) }}
                            </BaseBadge>
                        </td>
                        <td class="px-6 py-3">
                            <Link 
                                :href="route('tenant.reports.users.show', user.id)" 
                                class="text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                                style="color: var(--brand)"
                                @mouseenter="$event.target.style.color = 'var(--brand-mid)'"
                                @mouseleave="$event.target.style.color = 'var(--brand)'"
                            >
                                Lihat Detail
                            </Link>
                        </td>
                    </tr>
                </tbody>
            </table>
            </BaseTableContainer>
            <EmptyState v-else message="Belum ada pengguna yang sesuai dengan tingkat risiko ini." />
        </div>
    </AppLayout>
</template>
