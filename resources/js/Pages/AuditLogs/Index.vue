<script setup>
import { onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({
    logs: { type: Object, required: true },
    scopeLabel: { type: String, required: true },
    error: { type: String, default: null },
});

const isLoading = ref(false);
const stopStart = router.on('start', () => { isLoading.value = true; });
const stopFinish = router.on('finish', () => { isLoading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const actionLabel = value => value
    .split('.')
    .flatMap(part => part.split('_'))
    .map(part => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ');
const formatDate = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : 'Tidak tersedia';
</script>

<template>
    <Head title="Audit Log" />
    <AppLayout title="Audit Log">
        <main class="mx-auto max-w-7xl space-y-7 fade-in">
            <header class="audit-hero" aria-labelledby="audit-heading">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[.16em]" style="color:var(--brand-contrast)">Jejak aktivitas {{ scopeLabel }}</p>
                    <h1 id="audit-heading" class="mt-2 font-display text-3xl font-bold t-ink sm:text-4xl">Audit Log</h1>
                    <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Catatan read-only untuk tindakan penting. Detail sensitif seperti alamat IP, user agent, dan payload internal tidak ditampilkan.</p>
                </div>
            </header>

            <section v-if="isLoading" class="card space-y-3 p-5" role="status" aria-label="Memuat Audit Log">
                <div v-for="row in 7" :key="row" class="grid gap-3 border-b b-line py-3 sm:grid-cols-4"><span class="skeleton h-5" /><span class="skeleton h-5" /><span class="skeleton h-5" /><span class="skeleton h-5" /></div>
            </section>
            <section v-else-if="error" class="card p-6" role="alert">
                <h2 class="font-display text-xl font-semibold t-ink">Audit Log belum dapat dimuat</h2>
                <p class="mt-2 text-sm t-muted">{{ error }}</p>
                <button type="button" class="btn btn-primary mt-4" @click="router.reload()">Coba lagi</button>
            </section>
            <template v-else-if="logs.data.length">
                <BaseTableContainer labelled-by="audit-heading">
                    <table class="w-full min-w-[760px] text-sm">
                        <thead><tr class="border-b b-line text-left t-muted"><th class="px-5 py-3">Waktu</th><th class="px-4 py-3">Aktor</th><th class="px-4 py-3">Aktivitas</th><th class="px-4 py-3">Objek</th><th class="px-5 py-3">Lingkup</th></tr></thead>
                        <tbody><tr v-for="entry in logs.data" :key="entry.id" class="border-b b-line last:border-0"><td class="px-5 py-4 tabular-nums t-muted"><time :datetime="entry.created_at">{{ formatDate(entry.created_at) }}</time></td><td class="px-4 py-4 font-semibold t-ink">{{ entry.actor_name }}</td><td class="px-4 py-4"><span class="badge chip-brand">{{ actionLabel(entry.action) }}</span></td><td class="px-4 py-4 t-muted">{{ entry.subject_type || 'Tidak tersedia' }}</td><td class="px-5 py-4 t-muted">{{ entry.scope }}</td></tr></tbody>
                    </table>
                </BaseTableContainer>
                <nav v-if="logs.last_page > 1" class="flex items-center justify-between gap-4 rounded-2xl border b-line bg-surface p-3" aria-label="Paginasi Audit Log">
                    <Link v-if="logs.prev_page_url" :href="logs.prev_page_url" preserve-scroll class="btn btn-secondary">Sebelumnya</Link><span v-else class="text-sm t-muted">Sebelumnya</span>
                    <span class="text-sm tabular-nums t-muted">Halaman {{ logs.current_page }} dari {{ logs.last_page }}</span>
                    <Link v-if="logs.next_page_url" :href="logs.next_page_url" preserve-scroll class="btn btn-secondary">Berikutnya</Link><span v-else class="text-sm t-muted">Berikutnya</span>
                </nav>
            </template>
            <section v-else class="card"><EmptyState title="Belum ada aktivitas tercatat" message="Tindakan penting akan muncul di sini setelah aktivitas berlangsung." /></section>
        </main>
    </AppLayout>
</template>

<style scoped>
.audit-hero { border:1px solid var(--line); border-radius:var(--r-card); padding:clamp(1.5rem,4vw,2.25rem); background:linear-gradient(135deg,var(--surface),var(--surface-2)); box-shadow:var(--shadow-sm); }
</style>
