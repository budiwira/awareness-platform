<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ course: { type: Object, required: true }, taxonomy: { type: Object, required: true }, editable: Boolean });
const version = computed(() => props.course.draft ?? props.course.published);
const topicSearch = ref('');
const form = useForm({
    version_id: version.value.id,
    topic_ids: [...props.taxonomy.selected_topic_ids],
    audience_ids: [...props.taxonomy.selected_audience_ids],
});
const filteredTopics = computed(() => {
    const query = topicSearch.value.trim().toLocaleLowerCase('id-ID');
    return query ? props.taxonomy.topics.filter((topic) => `${topic.name} ${topic.description ?? ''}`.toLocaleLowerCase('id-ID').includes(query)) : props.taxonomy.topics;
});
const toggle = (field, id) => {
    const values = form[field];
    form[field] = values.includes(id) ? values.filter((value) => value !== id) : [...values, id];
};
const save = () => form.put(route('platform.courses.awareness.update', props.course.id), { preserveScroll: true });
</script>

<template>
    <Head title="Audience & Topics Course" />
    <AppLayout title="Course Builder">
        <CourseBuilderShell :course="course" active="awareness">
            <BaseAlert v-if="!editable" variant="info" :title="`Metadata Published v${version.version_number}`">
                Audience dan Topics di bawah adalah snapshot read-only milik versi ini.
            </BaseAlert>

            <form v-if="editable" class="space-y-6" @submit.prevent="save">
                <section class="card p-5 sm:p-7" aria-labelledby="audience-heading">
                    <div class="max-w-3xl"><p class="text-sm font-semibold uppercase tracking-wide t-muted">Audience</p><h2 id="audience-heading" class="font-display mt-2 text-2xl t-ink">Untuk siapa Course ini relevan?</h2><p class="mt-2 text-sm leading-6 t-muted">Pilih satu atau lebih kelompok yang akan paling terbantu oleh materi Course ini. Audience bukan role atau aturan akses.</p></div>
                    <div v-if="taxonomy.audiences.length" class="mt-6 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        <label v-for="audience in taxonomy.audiences" :key="audience.id" class="flex min-h-24 cursor-pointer items-start gap-3 rounded-2xl border p-4 transition hover:border-[var(--brand)] focus-within:ring-2 focus-within:ring-[var(--brand)] active:translate-y-px" :class="form.audience_ids.includes(audience.id) ? 'bg-[var(--brand-soft)] border-[var(--brand)]' : 'bg-[var(--surface-2)] border-[var(--line)]'">
                            <input type="checkbox" class="mt-1 rounded border-[var(--line)] text-[var(--brand)] focus:ring-[var(--brand)]" :checked="form.audience_ids.includes(audience.id)" :disabled="!audience.is_active && !form.audience_ids.includes(audience.id)" @change="toggle('audience_ids', audience.id)">
                            <span><span class="flex flex-wrap items-center gap-2 font-semibold t-ink">{{ audience.name }}<BaseBadge v-if="!audience.is_active" variant="warning" size="sm">Tidak aktif</BaseBadge></span><span v-if="audience.description" class="mt-1 block text-sm leading-5 t-muted">{{ audience.description }}</span></span>
                        </label>
                    </div>
                    <EmptyState v-else title="Tidak ada Audience tersedia" message="Tambahkan Audience melalui Course Taxonomy sebelum mengklasifikasikan Course." />
                    <p v-if="form.errors.audience_ids" class="mt-3 text-sm text-[var(--danger)]" role="alert">{{ form.errors.audience_ids }}</p>
                </section>

                <section class="card p-5 sm:p-7" aria-labelledby="topics-heading">
                    <div class="max-w-3xl"><p class="text-sm font-semibold uppercase tracking-wide t-muted">Awareness Topics</p><h2 id="topics-heading" class="font-display mt-2 text-2xl t-ink">Topik keamanan apa yang dibahas?</h2><p class="mt-2 text-sm leading-6 t-muted">Topics menjelaskan cakupan awareness Course pada versi ini.</p></div>
                    <BaseInput id="topic-search" v-model="topicSearch" class="mt-5 max-w-xl" label="Cari Topic" placeholder="Contoh: phishing atau data handling" />
                    <div v-if="filteredTopics.length" class="mt-5 flex flex-wrap gap-3">
                        <label v-for="topic in filteredTopics" :key="topic.id" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold transition hover:border-[var(--brand)] focus-within:ring-2 focus-within:ring-[var(--brand)] active:translate-y-px" :class="form.topic_ids.includes(topic.id) ? 'bg-[var(--brand-soft)] border-[var(--brand)] t-ink' : 'bg-[var(--surface-2)] border-[var(--line)] t-muted'">
                            <input type="checkbox" class="sr-only" :checked="form.topic_ids.includes(topic.id)" :disabled="!topic.is_active && !form.topic_ids.includes(topic.id)" @change="toggle('topic_ids', topic.id)">
                            <svg aria-hidden="true" viewBox="0 0 20 20" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path v-if="form.topic_ids.includes(topic.id)" d="m4 10 4 4 8-8"/><circle v-else cx="10" cy="10" r="7"/></svg>
                            {{ topic.name }}
                            <BaseBadge v-if="!topic.is_active" variant="warning" size="sm">Tidak aktif</BaseBadge>
                        </label>
                    </div>
                    <EmptyState v-else :title="taxonomy.topics.length ? 'Topic tidak ditemukan' : 'Tidak ada Awareness Topics tersedia'" :message="taxonomy.topics.length ? 'Ubah kata pencarian untuk melihat Topic lain.' : 'Tambahkan Topic agar Course dapat diklasifikasikan berdasarkan risiko dan materi awareness.'" />
                    <p v-if="form.errors.topic_ids" class="mt-3 text-sm text-[var(--danger)]" role="alert">{{ form.errors.topic_ids }}</p>
                </section>

                <BaseAlert v-if="form.hasErrors" variant="danger" title="Metadata belum tersimpan">Periksa pilihan Audience dan Topic yang ditandai.</BaseAlert>
                <div class="flex justify-end"><BaseButton type="submit" :loading="form.processing">{{ form.processing ? 'Menyimpan…' : 'Simpan Audience & Topics' }}</BaseButton></div>

                <section v-if="course.published" class="card p-5 sm:p-7" data-testid="published-awareness-reference" aria-labelledby="published-reference-heading">
                    <p class="text-sm font-semibold uppercase tracking-wide t-muted">Referensi immutable</p>
                    <h2 id="published-reference-heading" class="font-display mt-2 text-xl t-ink">Published v{{ course.published.version_number }}</h2>
                    <p class="mt-2 text-sm leading-6 t-muted">Metadata versi terbit tetap utuh saat Draft ini diubah.</p>
                    <dl class="mt-5 grid gap-5 lg:grid-cols-2">
                        <div><dt class="text-sm font-semibold t-ink">Audience</dt><dd class="mt-2 flex flex-wrap gap-2"><BaseBadge v-for="audience in course.published.awareness_audiences" :key="audience.id" variant="neutral">{{ audience.name }}</BaseBadge><span v-if="!course.published.awareness_audiences.length" class="text-sm t-muted">Belum diklasifikasikan.</span></dd></div>
                        <div><dt class="text-sm font-semibold t-ink">Awareness Topics</dt><dd class="mt-2 flex flex-wrap gap-2"><BaseBadge v-for="topic in course.published.awareness_topics" :key="topic.id" variant="brand">{{ topic.name }}</BaseBadge><span v-if="!course.published.awareness_topics.length" class="text-sm t-muted">Belum diklasifikasikan.</span></dd></div>
                    </dl>
                </section>
            </form>

            <div v-else class="grid gap-5 lg:grid-cols-2">
                <section class="card p-5 sm:p-7" aria-labelledby="published-audience"><h2 id="published-audience" class="font-display text-xl t-ink">Audience</h2><div v-if="taxonomy.selected_audiences.length" class="mt-4 flex flex-wrap gap-2"><BaseBadge v-for="audience in taxonomy.selected_audiences" :key="audience.id" variant="neutral">{{ audience.name }}</BaseBadge></div><p v-else class="mt-4 text-sm t-muted">Versi historis ini belum memiliki metadata Audience.</p></section>
                <section class="card p-5 sm:p-7" aria-labelledby="published-topics"><h2 id="published-topics" class="font-display text-xl t-ink">Awareness Topics</h2><div v-if="taxonomy.selected_topics.length" class="mt-4 flex flex-wrap gap-2"><BaseBadge v-for="topic in taxonomy.selected_topics" :key="topic.id" variant="brand">{{ topic.name }}</BaseBadge></div><p v-else class="mt-4 text-sm t-muted">Versi historis ini belum memiliki Awareness Topics.</p></section>
            </div>
        </CourseBuilderShell>
    </AppLayout>
</template>
