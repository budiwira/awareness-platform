<script setup>
defineProps({
    eyebrow: { type: String, default: 'Course Authoring' },
    title: { type: String, required: true },
    description: { type: String, required: true },
});
</script>

<template>
    <section class="card fade-in overflow-hidden p-8 sm:p-10" aria-labelledby="course-page-title">
        <div class="max-w-3xl">
            <div class="chip-brand mb-5 flex h-12 w-12 items-center justify-center rounded-2xl border">
                <svg aria-hidden="true" viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5v-15Z" />
                    <path stroke-linecap="round" d="M8 7h8M8 11h6" />
                </svg>
            </div>
            <p class="mb-2 text-sm font-semibold uppercase tracking-wider t-ink">{{ eyebrow }}</p>
            <h1 id="course-page-title" class="font-display text-3xl font-semibold t-ink">{{ title }}</h1>
            <p class="mt-4 max-w-2xl text-sm leading-7 t-muted">{{ description }}</p>
        </div>
    </section>
</template>
