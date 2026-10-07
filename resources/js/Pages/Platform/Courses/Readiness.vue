<script setup>
import { Head } from '@inertiajs/vue3';
import CoursePhasePlaceholder from '@/Components/CoursePhasePlaceholder.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ course: Object, readiness: Object });
</script>

<template>
    <Head title="Kesiapan Course" />
    <AppLayout title="Kesiapan Course">
        <CoursePhasePlaceholder
            eyebrow="Review & Publish"
            title="Kesiapan Course"
            description="Hasil readiness terstruktur sudah tersedia. Pengalaman review dan publish lengkap akan diselesaikan pada Phase 2B."
        />
    </AppLayout>
</template>
