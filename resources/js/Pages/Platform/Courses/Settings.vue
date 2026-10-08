<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';

defineProps({ course: { type: Object, required: true } });
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';
</script>

<template>
    <Head title="Settings Course" />
    <AppLayout title="Course Builder">
        <CourseBuilderShell :course="course" active="settings">
            <BaseAlert variant="info" title="Settings read-only">Belum ada pengaturan Course yang dapat diedit pada fase ini. Metadata berikut berasal dari model Course saat ini.</BaseAlert>
            <section class="card p-5 sm:p-7" aria-labelledby="settings-heading">
                <h2 id="settings-heading" class="font-display text-xl t-ink">Metadata Course</h2>
                <dl class="mt-6 grid gap-5 sm:grid-cols-2">
                    <div><dt class="text-sm t-muted">Kode Course</dt><dd class="mt-1 font-mono font-semibold t-ink">{{ course.code }}</dd></div>
                    <div><dt class="text-sm t-muted">Lifecycle</dt><dd class="mt-1 font-semibold t-ink">{{ course.retired_at ? 'Retired' : course.draft ? 'Draft aktif' : 'Published' }}</dd></div>
                    <div><dt class="text-sm t-muted">Draft version</dt><dd class="mt-1 t-ink">{{ course.draft ? `v${course.draft.version_number}` : '—' }}</dd></div>
                    <div><dt class="text-sm t-muted">Published version</dt><dd class="mt-1 t-ink">{{ course.published ? `v${course.published.version_number}` : '—' }}</dd></div>
                    <div><dt class="text-sm t-muted">Published at</dt><dd class="mt-1 t-ink">{{ formatDate(course.published?.published_at) }}</dd></div>
                    <div><dt class="text-sm t-muted">Retired at</dt><dd class="mt-1 t-ink">{{ formatDate(course.retired_at) }}</dd></div>
                </dl>
            </section>
        </CourseBuilderShell>
    </AppLayout>
</template>
