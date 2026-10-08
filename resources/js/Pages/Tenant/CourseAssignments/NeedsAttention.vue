<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({ assignments: { type: Array, required: true } });
const selected = ref(null);
const loading = ref(false);
const pageError = ref('');
const form = useForm({ reason: '' });
const hasAssignments = computed(() => props.assignments.length > 0);
const dateFormatter = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const formatDate = (value) => value ? dateFormatter.format(new Date(value)) : '—';
const openGrant = (assignment) => {
    selected.value = assignment;
    pageError.value = '';
    form.reset();
    form.clearErrors();
};
const closeGrant = () => {
    if (form.processing) return;
    selected.value = null;
};
const grant = () => {
    if (!selected.value) return;
    loading.value = true;
    pageError.value = '';
    form.post(route('tenant.course-assignments.quiz-attempt-grants.store', [selected.value.assignment_id, selected.value.learning_item_id]), {
        preserveScroll: true,
        onSuccess: () => { selected.value = null; },
        onError: (errors) => { pageError.value = errors.reason ?? errors.message ?? 'Attempt tambahan tidak dapat diberikan.'; },
        onFinish: () => { loading.value = false; },
    });
};
</script>

<template>
    <Head title="Course Perlu Perhatian" />
    <AppLayout title="Course Perlu Perhatian">
        <section class="needs-hero fade-in">
            <p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Intervensi learner</p>
            <h1 class="font-display mt-2 text-2xl font-semibold t-ink">Quiz yang kehabisan attempt</h1>
            <p class="mt-3 max-w-3xl text-sm leading-6 t-muted">Tinjau learner yang terhenti pada Quiz wajib. Setiap persetujuan menambahkan tepat satu attempt dan tercatat dalam audit.</p>
        </section>

        <div v-if="pageError" class="mt-6 rounded-xl border p-4 text-sm fade-in" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ pageError }}</div>
        <section class="card mt-6 overflow-hidden fade-in" aria-live="polite">
            <div v-if="loading" class="space-y-3 p-6" aria-label="Memuat daftar Course yang perlu perhatian">
                <div v-for="index in 3" :key="index" class="skeleton h-16" />
            </div>
            <EmptyState v-else-if="!hasAssignments" title="Tidak ada Quiz yang terblokir" message="Semua learner masih memiliki attempt atau telah menyelesaikan Quiz wajib." />
            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead style="background: var(--surface-2)">
                        <tr class="t-muted"><th class="px-5 py-3 font-semibold">Learner</th><th class="px-5 py-3 font-semibold">Course dan Quiz</th><th class="px-5 py-3 text-right font-semibold">Attempt</th><th class="px-5 py-3 font-semibold">Diperbarui</th><th class="px-5 py-3 text-right font-semibold">Tindakan</th></tr>
                    </thead>
                    <tbody class="divide-y b-line">
                        <tr v-for="assignment in assignments" :key="`${assignment.assignment_id}-${assignment.learning_item_id}`">
                            <td class="px-5 py-4 font-medium t-ink">{{ assignment.learner.name }}</td>
                            <td class="px-5 py-4"><div class="font-medium t-ink">{{ assignment.course_title }} <span class="t-muted">v{{ assignment.version_number }}</span></div><div class="mt-1 t-muted">{{ assignment.quiz_title }}</div></td>
                            <td class="px-5 py-4 text-right tabular-nums t-ink">{{ assignment.attempts_used }} / {{ assignment.attempt_limit }}</td>
                            <td class="px-5 py-4 whitespace-nowrap t-muted">{{ formatDate(assignment.needs_attention_at) }}</td>
                            <td class="px-5 py-4 text-right"><button type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" @click="openGrant(assignment)">Beri 1 attempt</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <Modal :show="selected !== null" max-width="lg" @close="closeGrant">
            <form class="p-6 sm:p-8" @submit.prevent="grant">
                <h2 class="font-display text-xl font-semibold t-ink">Beri 1 attempt tambahan</h2>
                <p class="mt-2 text-sm leading-6 t-muted">{{ selected?.learner.name }} akan memperoleh tepat satu kesempatan baru untuk {{ selected?.quiz_title }}.</p>
                <label class="mt-6 block text-sm font-semibold t-ink" for="grant-reason">Alasan pemberian attempt</label>
                <textarea id="grant-reason" v-model="form.reason" class="input mt-2 min-h-28 resize-y" maxlength="1000" required placeholder="Contoh: learner telah menyelesaikan sesi remediasi." :aria-invalid="Boolean(form.errors.reason)" :aria-describedby="form.errors.reason ? 'grant-reason-error' : undefined" />
                <p v-if="form.errors.reason" id="grant-reason-error" class="mt-2 text-sm" style="color: var(--danger)" role="alert">{{ form.errors.reason }}</p>
                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <button type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="form.processing" @click="closeGrant">Batal</button>
                    <button type="submit" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="form.processing || !form.reason.trim()">{{ form.processing ? 'Memberikan attempt…' : 'Konfirmasi +1 attempt' }}</button>
                </div>
            </form>
        </Modal>
    </AppLayout>
</template>

<style scoped>
.needs-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
tbody tr { transition: background-color 160ms ease; }
tbody tr:hover { background: var(--surface-2); }
@media (prefers-reduced-motion: reduce) { tbody tr { transition: none; } }
</style>
