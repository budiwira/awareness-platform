<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import AwarenessProgramForm from '@/Components/AwarenessProgramForm.vue';

defineProps({ options: { type: Object, required: true } });
</script>

<template>
    <Head title="Buat Awareness Program" />
    <AppLayout title="Awareness Program">
        <section class="program-hero fade-in"><div><p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Program kesadaran</p><h1 class="font-display mt-2 text-2xl font-semibold t-ink">Susun Awareness Program</h1><p class="mt-3 max-w-2xl text-sm leading-6 t-muted">Tentukan detail, target, Course, jadwal, lalu tinjau dampaknya. Cohort participant dibekukan saat Program dijadwalkan.</p></div><Link :href="route('tenant.awareness-programs.index')" class="btn btn-secondary">Kembali ke daftar</Link></section>
        <AwarenessProgramForm :options="options" :action="route('tenant.awareness-programs.store')" />
    </AppLayout>
</template>

<style scoped>.program-hero{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:1.25rem;border:1px solid var(--line);border-radius:1.5rem;padding:clamp(1.5rem,4vw,2.5rem);background:linear-gradient(135deg,var(--surface),var(--brand-soft));box-shadow:var(--shadow-sm)}</style>
