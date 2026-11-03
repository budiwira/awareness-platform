<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ rows: { type: Array, default: () => [] }, learning_sources: { type: Object, required: true } });
const metric = value => value === null || value === undefined ? '—' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });
</script>

<template>
    <Head title="Platform Learning Reports" />
    <AppLayout title="Laporan Pembelajaran Lintas Tenant">
        <main class="fade-in space-y-8">
            <header class="card p-6 sm:p-8">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Platform analytics</p>
                <h1 class="mt-2 font-display text-3xl font-bold t-ink">Adopsi Course dan riwayat legacy</h1>
                <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Course menjadi sumber utama untuk pembelajaran baru. Angka Training legacy dipertahankan sebagai cohort historis terpisah dan tidak dijumlahkan ke Learning Gain Course.</p>
            </header>

            <section class="grid gap-6 lg:grid-cols-2" aria-label="Ringkasan sumber pembelajaran platform">
                <article class="card p-5 sm:p-6"><p class="text-xs font-semibold uppercase tracking-[0.14em] t-brand">Canonical Course</p><h2 class="mt-1 font-display text-xl font-semibold t-ink">Current learning adoption</h2><dl class="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Assignments</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ learning_sources.course.assignments }}</dd></div><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Selesai</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ learning_sources.course.completed }}</dd></div><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Perlu perhatian</dt><dd class="mt-2 text-right font-display text-2xl font-semibold" style="color: var(--warn)">{{ learning_sources.course.needs_attention }}</dd></div><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Rata-rata Pretest</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metric(learning_sources.course.average_pretest) }}</dd></div><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Best Posttest</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metric(learning_sources.course.average_best_posttest) }}</dd></div><div class="rounded-xl bg-surface2 p-4"><dt class="text-xs t-muted">Learning Gain</dt><dd class="mt-2 text-right font-display text-2xl font-semibold t-ink">{{ metric(learning_sources.course.average_learning_gain) }}</dd></div></dl></article>
                <article class="card p-5 sm:p-6"><p class="text-xs font-semibold uppercase tracking-[0.14em] t-muted">Legacy Training</p><h2 class="mt-1 font-display text-xl font-semibold t-ink">Historical compatibility cohort</h2><p class="mt-2 text-sm leading-6 t-muted">Skor historis tidak diperlakukan sebagai Course Learning Gain.</p><dl class="mt-5 space-y-3"><div class="flex items-center justify-between"><dt class="text-sm t-muted">Assignments historis</dt><dd class="font-semibold tabular-nums t-ink">{{ learning_sources.legacy.assignments }}</dd></div><div class="flex items-center justify-between"><dt class="text-sm t-muted">Selesai historis</dt><dd class="font-semibold tabular-nums t-ink">{{ learning_sources.legacy.completed }}</dd></div><div class="flex items-center justify-between"><dt class="text-sm t-muted">Skor historis rata-rata</dt><dd class="font-semibold tabular-nums t-ink">{{ metric(learning_sources.legacy.average_historical_score) }}</dd></div></dl></article>
            </section>

            <section class="card overflow-hidden" aria-labelledby="tenant-report-heading">
                <div class="border-b b-line px-5 py-4 sm:px-6"><h2 id="tenant-report-heading" class="font-display text-xl font-semibold t-ink">Performa per organisasi</h2><p class="mt-1 text-sm t-muted">Course dan Legacy ditampilkan pada kolom yang berbeda agar tidak terjadi duplicate counting.</p></div>
                <BaseTableContainer v-if="rows.length" labelled-by="tenant-report-heading"><table class="w-full min-w-[1000px] text-sm"><thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Organisasi</th><th class="px-3 py-3 text-right">Anggota</th><th class="px-3 py-3 text-right">Course</th><th class="px-3 py-3 text-right">Course selesai</th><th class="px-3 py-3 text-right">Needs attention</th><th class="px-3 py-3 text-right">Avg gain</th><th class="px-3 py-3 text-right">Legacy</th><th class="px-5 py-3 text-right">Legacy score</th></tr></thead><tbody><tr v-for="row in rows" :key="row.id" class="border-b b-line last:border-0"><td class="px-5 py-4"><span class="block font-semibold t-ink">{{ row.name }}</span><span class="text-xs t-muted">Tenant {{ row.id }}</span></td><td class="px-3 py-4 text-right tabular-nums t-muted">{{ row.users }}</td><template v-if="row.course_data_available"><td class="px-3 py-4 text-right tabular-nums t-ink">{{ row.course.total_assignments }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ row.course.completed }}</td><td class="px-3 py-4 text-right tabular-nums" style="color: var(--warn)">{{ row.course.needs_attention }}</td><td class="px-3 py-4 text-right tabular-nums t-ink">{{ metric(row.course.average_learning_gain) }}</td></template><td v-else colspan="4" class="px-3 py-4 text-center text-xs t-muted">Data Course tidak tersedia — tenant belum memiliki admin aktif.</td><td class="px-3 py-4 text-right tabular-nums t-muted">{{ row.legacy.total_assignments }}</td><td class="px-5 py-4 text-right tabular-nums t-muted">{{ metric(row.legacy.average_historical_score) }}</td></tr></tbody></table></BaseTableContainer>
                <EmptyState v-else title="Belum ada laporan tenant" message="Data akan muncul setelah organisasi memiliki aktivitas pembelajaran." />
            </section>
        </main>
    </AppLayout>
</template>
