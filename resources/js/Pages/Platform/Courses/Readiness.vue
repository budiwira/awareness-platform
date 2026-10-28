<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({ course: { type: Object, required: true }, readiness: Object });
const confirmOpen = ref(false);
const cloning = ref(false);
const form = useForm({ version_id: props.course.draft_version_id });
const blockers = computed(() => props.readiness?.blocking_errors ?? []);
const warnings = computed(() => props.readiness?.warnings ?? []);
const hasGovernanceBlocker = computed(() => blockers.value.some(issue => issue.code.startsWith('governance.')));
function publishCourse() { form.post(route('platform.courses.publish', props.course.id), { onSuccess: () => { confirmOpen.value = false; } }); }
function createDraft() { cloning.value = true; router.post(route('platform.courses.draft.store', props.course.id), {}, { onFinish: () => { cloning.value = false; } }); }
</script>

<template>
    <Head title="Review & Publish Course" />
    <AppLayout title="Course Builder">
        <CourseBuilderShell :course="course" active="review">
            <template #actions><BaseButton v-if="!course.draft && course.published && !course.retired_at" :loading="cloning" @click="createDraft">{{ cloning ? 'Membuat Draft…' : 'Create Draft to Edit' }}</BaseButton></template>
            <BaseAlert v-if="!course.draft" variant="info" title="Published Course">Tidak ada draft untuk ditinjau. Published v{{ course.published?.version_number }} tetap immutable.</BaseAlert>
            <template v-else-if="!course.retired_at">
                <section class="grid gap-5 lg:grid-cols-2">
                    <div class="card p-5 sm:p-6"><div class="flex items-center justify-between gap-3"><h2 class="font-display text-xl t-ink">Publication Blockers</h2><BaseBadge :variant="blockers.length ? 'danger' : 'success'">{{ blockers.length }}</BaseBadge></div><ul v-if="blockers.length" class="mt-5 space-y-3"><li v-for="issue in blockers" :key="`${issue.code}-${JSON.stringify(issue.context)}`" class="rounded-2xl border p-4 text-sm" style="border-color:var(--danger);background:var(--danger-bg)"><strong class="block t-ink">{{ issue.message }}</strong><span class="mt-1 block font-mono text-xs t-muted">{{ issue.code }}</span></li></ul><p v-else class="mt-5 text-sm t-muted">Tidak ada blocker. Draft memenuhi syarat publikasi.</p><Link v-if="hasGovernanceBlocker" :href="route('platform.courses.governance.show', course.id)" class="btn btn-secondary mt-5">Lengkapi Governance</Link></div>
                    <div class="card p-5 sm:p-6"><div class="flex items-center justify-between gap-3"><h2 class="font-display text-xl t-ink">Warnings</h2><BaseBadge :variant="warnings.length ? 'warning' : 'neutral'">{{ warnings.length }}</BaseBadge></div><ul v-if="warnings.length" class="mt-5 space-y-3"><li v-for="issue in warnings" :key="`${issue.code}-${JSON.stringify(issue.context)}`" class="rounded-2xl border p-4 text-sm" style="border-color:var(--warn);background:var(--warn-bg)"><strong class="block t-ink">{{ issue.message }}</strong><span class="mt-1 block font-mono text-xs t-muted">{{ issue.code }}</span></li></ul><p v-else class="mt-5 text-sm t-muted">Tidak ada warning untuk draft ini.</p></div>
                </section>
                <BaseAlert v-if="form.errors.readiness || form.errors.version_id" variant="danger" title="Publikasi gagal">{{ Array.isArray(form.errors.readiness) ? form.errors.readiness.join(' ') : (form.errors.readiness || form.errors.version_id) }}</BaseAlert>
                <section class="card flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-7"><div><h2 class="font-display text-xl t-ink">Publish Draft v{{ course.draft.version_number }}</h2><p class="mt-1 text-sm t-muted">Publishing makes this Course version immutable. Future edits will create a new draft version.</p></div><BaseButton class="w-full sm:w-auto" :disabled="!readiness?.ready" @click="confirmOpen = true">Publish Course</BaseButton></section>
            </template>
            <section v-else class="card p-5 sm:p-7" aria-labelledby="retired-draft-heading">
                <h2 id="retired-draft-heading" class="font-display text-xl t-ink">Riwayat Draft v{{ course.draft.version_number }}</h2>
                <p class="mt-2 text-sm leading-6 t-muted">Draft tetap tersedia untuk referensi historis, tetapi tidak dapat diterbitkan karena Course telah retired.</p>
            </section>
            <Modal :show="confirmOpen" max-width="lg" @close="confirmOpen = false"><div class="p-6" aria-labelledby="publish-title"><h2 id="publish-title" class="font-display text-2xl t-ink">Konfirmasi publikasi</h2><p class="mt-3 text-sm leading-6 t-muted">Publishing membuat Draft v{{ course.draft?.version_number }} immutable. Perubahan berikutnya harus melalui draft baru.</p><div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="form.processing" @click="confirmOpen = false">Batal</BaseButton><BaseButton :loading="form.processing" @click="publishCourse">{{ form.processing ? 'Menerbitkan…' : 'Publish Course' }}</BaseButton></div></div></Modal>
        </CourseBuilderShell>
    </AppLayout>
</template>
