<script setup>
import { Head } from '@inertiajs/vue3';
import CoursePhasePlaceholder from '@/Components/CoursePhasePlaceholder.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ curriculum: Object });
</script>

<template>
    <Head title="Kurikulum Course" />
    <AppLayout title="Kurikulum Course">
        <CoursePhasePlaceholder
            title="Kurikulum Course"
            description="Endpoint Module, Learning Item, Video, Artikel, dan Quiz kontekstual telah siap. Builder visual lengkap akan diselesaikan pada Phase 2B."
        />
    </AppLayout>
</template>
