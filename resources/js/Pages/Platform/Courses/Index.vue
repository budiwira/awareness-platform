<script setup>
import { Head } from '@inertiajs/vue3';
import CoursePhasePlaceholder from '@/Components/CoursePhasePlaceholder.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ courses: Array, meta: Object, filters: Object });
</script>

<template>
    <Head title="Courses" />
    <AppLayout title="Courses">
        <CoursePhasePlaceholder
            title="Courses"
            description="Kontrak backend Course Authoring sudah tersedia. Daftar dan builder visual lengkap akan diselesaikan pada Phase 2B."
        />
    </AppLayout>
</template>
