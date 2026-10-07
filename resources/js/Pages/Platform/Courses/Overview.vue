<script setup>
import { Head } from '@inertiajs/vue3';
import CoursePhasePlaceholder from '@/Components/CoursePhasePlaceholder.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ course: Object });
</script>

<template>
    <Head title="Overview Course" />
    <AppLayout title="Overview Course">
        <CoursePhasePlaceholder
            title="Overview Course"
            description="Data overview draf dan versi terbit tersedia melalui kontrak aman. Editor visual lengkap akan diselesaikan pada Phase 2B."
        />
    </AppLayout>
</template>
