<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseAlert, BaseBadge } from '@/Components';

defineProps({ caseStudy: { type: Object, required: true } });
const qualityVariant = (quality) => ({ best: 'success', acceptable: 'warning', poor: 'danger' }[quality] ?? 'neutral');
</script>

<template>
    <Head :title="`Arsip: ${caseStudy.title}`" />
    <AppLayout :title="caseStudy.title">
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <Link :href="route('platform.cases.index')" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm t-muted transition-colors duration-150 hover:bg-app hover:text-[var(--ink)] active:translate-y-px focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">
                <svg class="mr-2 h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" /></svg>
                Kembali ke arsip
            </Link>
            <Link :href="route('platform.courses.index')" class="btn btn-secondary inline-flex min-h-11 items-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">Buka Course</Link>
        </div>

        <section class="card mb-6 p-5 sm:p-6 fade-in">
            <p class="text-xs font-semibold uppercase tracking-wider t-muted">Arsip baca-saja</p>
            <h2 class="mt-2 font-display text-2xl font-bold t-ink">{{ caseStudy.title }}</h2>
            <p class="mt-2 text-sm leading-6 t-muted">{{ caseStudy.description || 'Tidak ada deskripsi.' }}</p>
            <div class="mt-4 flex flex-wrap gap-2 text-xs t-muted">
                <span class="rounded-full border px-3 py-1.5 b-line">{{ caseStudy.difficulty }}</span>
                <span class="rounded-full border px-3 py-1.5 b-line">{{ caseStudy.duration_minutes }} menit</span>
                <span class="rounded-full border px-3 py-1.5 b-line">{{ caseStudy.scenes?.length ?? 0 }} scene</span>
            </div>
            <BaseAlert class="mt-5" variant="info" title="Konten legacy tidak dapat diubah">
                Untuk penggunaan baru, impor konten ini secara manual ke draf Course. Histori learner dan skor tidak ikut dipindahkan.
            </BaseAlert>
        </section>

        <section class="mb-8 space-y-4 fade-in" aria-label="Scene Case Study legacy">
            <article v-for="(scene, sceneIndex) in caseStudy.scenes" :key="scene.id" class="card p-5 sm:p-6">
                <p class="mb-2 text-xs font-semibold uppercase tracking-wider t-muted">Scene {{ sceneIndex + 1 }}</p>
                <h3 class="mb-4 font-medium leading-6 t-ink">{{ scene.situation }}</h3>
                <ul class="space-y-2">
                    <li v-for="(option, optionIndex) in scene.options" :key="optionIndex" class="rounded-xl border p-3 b-line">
                        <div class="flex flex-col items-start justify-between gap-2 sm:flex-row sm:items-center">
                            <span class="text-sm t-ink">{{ String.fromCharCode(65 + optionIndex) }}. {{ option.text }}</span>
                            <BaseBadge :variant="qualityVariant(option.quality)" size="sm">{{ option.quality }}</BaseBadge>
                        </div>
                        <p class="mt-2 text-xs leading-5 t-muted">{{ option.feedback }}</p>
                    </li>
                </ul>
            </article>
            <div v-if="(caseStudy.scenes?.length ?? 0) === 0" class="card"><EmptyState title="Arsip tanpa scene" message="Case Study legacy ini tidak memiliki scene tersimpan." /></div>
        </section>
    </AppLayout>
</template>
