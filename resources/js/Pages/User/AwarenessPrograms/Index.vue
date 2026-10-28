<script setup>
import { Head, router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import EmptyState from '@/Components/EmptyState.vue';
import ProgramCard from '@/Components/ProgramCard.vue';

defineProps({ programs: { type: Array, required: true }, error: { type: String, default: null } });

const loading = ref(false);
const stopStart = router.on('start', () => { loading.value = true; });
const stopFinish = router.on('finish', () => { loading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });
</script>

<template>
    <Head title="Program Saya" />
    <AppLayout title="Program Saya">
        <main class="program-page fade-in">
            <header class="program-hero">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color:var(--brand-contrast)">Program organisasi</p>
                    <h1 class="font-display mt-2 text-3xl font-bold t-ink">Program Saya</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Ikuti kampanye pembelajaran organisasi, pantau jadwal, dan lanjutkan Course yang masih tersedia.</p>
                </div>
            </header>

            <section class="mt-6" aria-label="Daftar Program">
                <div v-if="loading" class="program-grid" aria-label="Memuat Program" aria-live="polite">
                    <div v-for="index in 4" :key="index" class="skeleton-card" aria-hidden="true">
                        <div class="skeleton h-12 w-12 rounded-2xl" />
                        <div class="min-w-0 flex-1"><div class="skeleton h-4 w-1/3" /><div class="skeleton mt-3 h-6 w-3/4" /><div class="skeleton mt-6 h-2 w-full" /><div class="skeleton mt-6 h-11 w-full" /></div>
                    </div>
                </div>

                <BaseAlert v-else-if="error" variant="danger" title="Program belum dapat dimuat">
                    <p>{{ error }}</p>
                    <button type="button" class="btn btn-secondary mt-4" @click="router.reload()">Coba lagi</button>
                </BaseAlert>

                <div v-else-if="programs.length" class="program-grid">
                    <ProgramCard v-for="program in programs" :key="program.id" :program="program" />
                </div>

                <div v-else class="empty-card">
                    <EmptyState title="Belum ada Program aktif" message="Program organisasi yang melibatkan Anda akan muncul di sini setelah dijadwalkan." />
                </div>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.program-page { padding-bottom:2rem; }
.program-hero { display:flex; min-height:10rem; align-items:center; border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.5rem,4vw,2.5rem); background:linear-gradient(135deg,var(--surface),var(--brand-soft)); box-shadow:var(--shadow-sm); }
.program-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; }
.skeleton-card { display:flex; gap:1rem; min-width:0; border:1px solid var(--line); border-radius:1.5rem; padding:1.25rem; background:var(--surface); }
.empty-card { overflow:hidden; border:1px solid var(--line); border-radius:1.5rem; background:var(--surface); }
@media (min-width:1024px) { .program-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
</style>

