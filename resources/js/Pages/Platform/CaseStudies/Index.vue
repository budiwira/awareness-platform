<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseAlert, BaseBadge, BaseTableContainer } from '@/Components';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ cases: { type: Array, default: () => [] } });
const statusFilter = ref('all');
const filteredCases = computed(() => statusFilter.value === 'all'
    ? props.cases
    : props.cases.filter((caseStudy) => caseStudy.status === statusFilter.value));
const statusCounts = computed(() => ({
    all: props.cases.length,
    draft: props.cases.filter((caseStudy) => caseStudy.status === 'draft').length,
    published: props.cases.filter((caseStudy) => caseStudy.status === 'published').length,
    archived: props.cases.filter((caseStudy) => caseStudy.status === 'archived').length,
}));
const difficultyBadge = (difficulty) => ({ beginner: 'success', intermediate: 'warning', advanced: 'danger' }[difficulty] ?? 'neutral');
const statusBadge = (status) => ({ draft: 'draft', published: 'published', archived: 'archived' }[status] ?? 'neutral');
const statusLabel = (status) => ({ draft: 'Draft', published: 'Terbit', archived: 'Diarsipkan' }[status] ?? status);
</script>

<template>
    <Head title="Arsip Case Study" />
    <AppLayout title="Arsip Case Study">
        <section class="card mb-6 p-5 sm:p-6 fade-in">
            <p class="text-xs font-semibold uppercase tracking-wider t-muted">Kompatibilitas legacy</p>
            <h2 class="mt-2 font-display text-2xl font-bold t-ink">Referensi Case Study standalone</h2>
            <p class="mt-2 max-w-3xl text-sm leading-6 t-muted">Konten ini dipertahankan untuk histori dan impor konten secara manual. Pembuatan, penerbitan, pengarsipan, dan perubahan scene tidak lagi tersedia.</p>
            <BaseAlert class="mt-5" variant="info" title="Gunakan Course untuk authoring baru">
                Impor hanya menyalin konten ke draf Course. Riwayat learner, keputusan, skor, dan completion legacy tetap terpisah.
            </BaseAlert>
            <Link :href="route('platform.courses.index')" class="btn btn-primary mt-5 inline-flex min-h-11 items-center justify-center rounded-full px-5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">
                Buka Course
            </Link>
        </section>

        <div class="mb-6 flex flex-wrap gap-2" aria-label="Filter status arsip">
            <button v-for="(count, key) in statusCounts" :key="key" type="button" @click="statusFilter = key"
                class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium transition-all duration-150 active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
                :class="statusFilter === key ? 'chip-active shadow-sm' : 'bg-surface t-ink hover:bg-app b-line'">
                {{ key === 'all' ? 'Semua' : statusLabel(key) }} <span class="opacity-75">({{ count }})</span>
            </button>
        </div>

        <BaseTableContainer class="fade-in" aria-label="Daftar arsip Case Study">
            <table class="w-full text-sm">
                <thead><tr class="border-b text-left t-muted b-line">
                    <th class="px-6 py-3 font-medium">Judul</th><th class="px-6 py-3 font-medium">Kesulitan</th>
                    <th class="px-6 py-3 font-medium">Status</th><th class="px-6 py-3 text-right font-medium">Scene</th>
                    <th class="px-6 py-3 text-right font-medium">Durasi</th><th class="px-6 py-3 text-right font-medium">Aksi</th>
                </tr></thead>
                <tbody>
                    <tr v-if="filteredCases.length === 0"><td colspan="6"><EmptyState title="Arsip tidak ditemukan" message="Tidak ada Case Study legacy dengan status ini." /></td></tr>
                    <tr v-for="caseStudy in filteredCases" :key="caseStudy.id" class="border-b transition-colors duration-150 hover:bg-app b-line">
                        <td class="px-6 py-3 font-medium t-ink">{{ caseStudy.title }}</td>
                        <td class="px-6 py-3"><BaseBadge :variant="difficultyBadge(caseStudy.difficulty)">{{ caseStudy.difficulty }}</BaseBadge></td>
                        <td class="px-6 py-3"><BaseBadge :variant="statusBadge(caseStudy.status)">{{ statusLabel(caseStudy.status) }}</BaseBadge></td>
                        <td class="px-6 py-3 text-right tabular-nums t-muted">{{ caseStudy.scenes_count }}</td>
                        <td class="px-6 py-3 text-right tabular-nums t-muted">{{ caseStudy.duration_minutes }} menit</td>
                        <td class="px-6 py-3 text-right"><Link :href="route('platform.cases.show', caseStudy.id)" class="inline-flex min-h-11 items-center rounded-lg px-3 font-medium text-[var(--brand)] transition-colors duration-150 hover:bg-[var(--brand-soft)] active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Lihat arsip</Link></td>
                    </tr>
                </tbody>
            </table>
        </BaseTableContainer>
    </AppLayout>
</template>
