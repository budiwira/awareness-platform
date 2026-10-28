<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ paths: { type: Array, default: () => [] } });
const loading = ref(false);
const loadError = ref('');
const reload = () => router.reload({ onStart: () => { loading.value = true; loadError.value = ''; }, onError: () => { loadError.value = 'Katalog Learning Path tidak dapat dimuat.'; }, onFinish: () => { loading.value = false; } });
const statusLabel = { draft: 'Draft', active: 'Aktif', inactive: 'Tidak aktif' };
const statusVariant = { draft: 'neutral', active: 'success', inactive: 'warning' };
const formatDate = value => new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value));
</script>

<template>
    <Head title="Learning Paths" />
    <AppLayout title="Learning Paths">
        <main class="fade-in space-y-6">
            <header class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-end sm:justify-between sm:p-8">
                <div><p class="text-sm font-semibold uppercase tracking-wide t-muted">Katalog platform</p><h1 class="font-display mt-2 text-3xl t-ink">Learning Paths</h1><p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Susun urutan Course global yang dapat dipakai untuk penugasan mendatang. Bukti belajar tetap dikelola oleh CourseAssignment.</p></div>
                <Link :href="route('platform.learning-paths.create')" class="inline-flex min-h-11 items-center justify-center rounded-full bg-[var(--action-primary)] px-5 font-semibold text-[var(--action-primary-text)] transition hover:bg-[var(--action-primary-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Buat Learning Path</Link>
            </header>
            <BaseAlert v-if="loadError" variant="danger" title="Terjadi kesalahan"><span>{{ loadError }}</span><BaseButton class="mt-3" variant="secondary" @click="reload">Coba lagi</BaseButton></BaseAlert>
            <div v-if="loading" class="grid gap-4" aria-label="Memuat Learning Paths" aria-live="polite"><div v-for="n in 4" :key="n" class="skeleton h-24 rounded-2xl" /></div>
            <template v-else-if="paths.length">
                <BaseTableContainer class="hidden md:block" aria-label="Daftar Learning Paths"><table class="w-full text-left text-sm"><thead><tr><th class="px-5 py-4">Path</th><th class="px-5 py-4">Status</th><th class="px-5 py-4 text-right">Course</th><th class="px-5 py-4 text-right">Wajib</th><th class="px-5 py-4">Diperbarui</th><th class="px-5 py-4 text-right">Aksi</th></tr></thead><tbody><tr v-for="path in paths" :key="path.id"><td class="px-5 py-4"><strong class="block t-ink">{{ path.name }}</strong><span class="font-mono text-xs t-muted">{{ path.code }}</span></td><td class="px-5 py-4"><BaseBadge :variant="statusVariant[path.status]">{{ statusLabel[path.status] }}</BaseBadge></td><td class="px-5 py-4 text-right tabular-nums">{{ path.course_count }}</td><td class="px-5 py-4 text-right tabular-nums">{{ path.required_course_count }}</td><td class="px-5 py-4 t-muted">{{ formatDate(path.updated_at) }}</td><td class="px-5 py-4 text-right"><Link :href="route('platform.learning-paths.edit', path.id)" class="inline-flex min-h-11 items-center rounded-full border border-[var(--line)] px-4 font-semibold t-ink transition hover:border-[var(--brand)] hover:bg-[var(--surface-2)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Kelola</Link></td></tr></tbody></table></BaseTableContainer>
                <div class="grid gap-4 md:hidden"><article v-for="path in paths" :key="path.id" class="card p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="font-display text-lg t-ink">{{ path.name }}</h2><p class="mt-1 font-mono text-xs t-muted">{{ path.code }}</p></div><BaseBadge :variant="statusVariant[path.status]">{{ statusLabel[path.status] }}</BaseBadge></div><dl class="mt-5 grid grid-cols-3 gap-3 text-sm"><div><dt class="t-muted">Course</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ path.course_count }}</dd></div><div><dt class="t-muted">Wajib</dt><dd class="mt-1 text-right font-semibold tabular-nums t-ink">{{ path.required_course_count }}</dd></div><div><dt class="t-muted">Diperbarui</dt><dd class="mt-1 text-right text-xs t-ink">{{ formatDate(path.updated_at) }}</dd></div></dl><Link :href="route('platform.learning-paths.edit', path.id)" class="base-btn base-btn--secondary mt-5 w-full">Kelola</Link></article></div>
            </template>
            <section v-else class="card"><EmptyState title="Belum ada Learning Path" message="Buat Path pertama untuk menyusun rangkaian Course global yang linear." /><div class="flex justify-center pb-8"><Link :href="route('platform.learning-paths.create')" class="inline-flex min-h-11 items-center justify-center rounded-full bg-[var(--action-primary)] px-5 font-semibold text-[var(--action-primary-text)] transition hover:bg-[var(--action-primary-hover)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Buat Learning Path</Link></div></section>
        </main>
    </AppLayout>
</template>
