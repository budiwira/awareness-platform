<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';

const props = defineProps({ course: { type: Object, required: true }, active: { type: String, required: true } });
const displayVersion = computed(() => props.course.draft ?? props.course.published);
const tabs = computed(() => [
    { key: 'overview', label: 'Overview', href: route('platform.courses.show', props.course.id) },
    { key: 'curriculum', label: 'Curriculum', href: route('platform.courses.curriculum.show', props.course.id) },
    { key: 'awareness', label: 'Audience & Topics', href: route('platform.courses.awareness.show', props.course.id) },
    { key: 'governance', label: 'Governance', href: route('platform.courses.governance.show', props.course.id) },
    { key: 'settings', label: 'Settings', href: route('platform.courses.settings', props.course.id) },
    { key: 'review', label: 'Readiness', href: route('platform.courses.readiness', props.course.id) },
]);
</script>

<template>
    <section class="fade-in space-y-5">
        <header class="card overflow-hidden p-5 sm:p-7">
            <Link :href="route('platform.courses.index')" class="inline-flex min-h-11 items-center gap-2 rounded-xl text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">
                <svg aria-hidden="true" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6" /></svg>
                Kembali ke Courses
            </Link>
            <div class="mt-4 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <BaseBadge v-if="course.draft" variant="draft">Draft v{{ course.draft.version_number }}</BaseBadge>
                        <BaseBadge v-if="course.published" variant="published">Published v{{ course.published.version_number }}</BaseBadge>
                        <BaseBadge v-if="course.retired_at" variant="archived">Retired</BaseBadge>
                    </div>
                    <h2 class="font-display mt-3 break-words text-2xl t-ink sm:text-3xl">{{ displayVersion?.title ?? 'Course' }}</h2>
                    <p class="mt-1 font-mono text-sm t-muted">{{ course.code }}</p>
                    <p v-if="!course.retired_at && course.draft && course.published" class="mt-2 text-sm t-muted">Editing Draft v{{ course.draft.version_number }} berdasarkan Published v{{ course.published.version_number }}.</p>
                    <p v-else-if="!course.retired_at && course.published && !course.draft" class="mt-2 text-sm t-muted">Versi terbit bersifat immutable. Buat draft untuk melakukan perubahan.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <slot name="actions" />
                    <a v-if="course.draft" :href="route('platform.courses.preview.show', [course.id, course.draft.id])" target="_blank" rel="noopener" class="btn btn-secondary" data-testid="preview-draft">
                        Preview Draft v{{ course.draft.version_number }}
                    </a>
                    <a v-if="course.published" :href="route('platform.courses.preview.show', [course.id, course.published.id])" target="_blank" rel="noopener" class="btn btn-secondary" data-testid="preview-published">
                        Preview Published v{{ course.published.version_number }}
                    </a>
                </div>
            </div>
        </header>
        <BaseAlert v-if="course.retired_at" variant="info" title="Course retired">
            Authoring, publikasi, penugasan baru, dan penambahan ke Package telah dinonaktifkan. Penugasan learner yang sudah ada dan bukti historis tetap tersedia; learner yang memenuhi syarat masih dapat menyelesaikan Course dan memperoleh sertifikat.
        </BaseAlert>
        <nav class="card sticky top-16 z-10 overflow-x-auto p-2" aria-label="Navigasi Course Builder">
            <div class="flex min-w-max gap-1" role="tablist">
                <Link v-for="tab in tabs" :key="tab.key" :href="tab.href" role="tab" :aria-selected="active === tab.key" class="inline-flex min-h-11 items-center rounded-2xl px-4 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="active === tab.key ? 'bg-[var(--nav-active-bg)] text-[var(--nav-active-text)]' : 't-muted hover:bg-[var(--surface-2)] hover:t-ink'">{{ tab.label }}</Link>
            </div>
        </nav>
        <slot />
    </section>
</template>
