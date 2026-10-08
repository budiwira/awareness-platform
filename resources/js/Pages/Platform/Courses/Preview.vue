<script setup>
import CourseRuntimePlayer from '@/Pages/User/Courses/Show.vue';

defineProps({
    runtime: { type: Object, required: true },
    preview_state: { type: String, required: true },
});
</script>

<template>
    <CourseRuntimePlayer :runtime="runtime" :preview-state="preview_state" preview-mode />
</template>
