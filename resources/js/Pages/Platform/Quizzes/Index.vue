<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    quizzes: { type: Array, default: () => [] },
    modules: { type: Array, default: () => [] },
});

const showForm = ref(false);
const form = useForm({
    training_module_id: '',
    purpose: 'posttest',
    title: '',
    passing_score: 70,
});

const purposeLabel = (purpose) => ({
    pretest: 'Pretest',
    posttest: 'Posttest',
    practice: 'Latihan',
}[purpose] ?? 'Quiz');

const openForm = () => {
    showForm.value = true;
    requestAnimationFrame(() => document.getElementById('quiz-module')?.focus());
};

const closeForm = () => {
    if (form.processing) return;
    showForm.value = false;
    form.clearErrors();
};

const submit = () => {
    form.post(route('platform.quizzes.store'));
};
</script>

<template>
    <Head title="Quiz Legacy" />

    <AppLayout title="Quiz Legacy">
        <main class="quiz-page fade-in space-y-6">
            <header class="quiz-hero card">
                <div>
                    <p class="quiz-eyebrow">Content · Training Legacy</p>
                    <h1 class="font-display">Quiz authoring</h1>
                    <p class="quiz-intro">
                        Kelola Quiz berbasis modul training legacy. Kunci jawaban hanya tersedia pada ruang authoring Platform Admin.
                    </p>
                </div>
                <BaseButton v-if="modules.length" class="w-full sm:w-auto" @click="showForm ? closeForm() : openForm()">
                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path v-if="!showForm" stroke-linecap="round" d="M12 5v14M5 12h14" />
                        <path v-else stroke-linecap="round" d="M6 12h12" />
                    </svg>
                    {{ showForm ? 'Tutup formulir' : 'Buat Quiz' }}
                </BaseButton>
            </header>
            <BaseAlert variant="info" title="Quiz legacy dalam transisi baca-saja">Quiz pada Module yang pernah ditugaskan dibekukan. Authoring sementara hanya tersedia untuk Module yang belum pernah ditugaskan.</BaseAlert>

            <section v-if="showForm" class="card quiz-create" aria-labelledby="create-quiz-title">
                <div class="section-heading">
                    <div>
                        <p class="section-kicker">Quiz baru</p>
                        <h2 id="create-quiz-title" class="font-display">Hubungkan Quiz ke modul</h2>
                        <p>Quiz dibuat menggunakan validasi dan otorisasi server yang sudah ada.</p>
                    </div>
                </div>

                <form class="mt-6 grid gap-5 md:grid-cols-2 xl:grid-cols-4" @submit.prevent="submit">
                    <BaseSelect id="quiz-module" v-model="form.training_module_id" label="Modul training" :error="form.errors.training_module_id" required>
                        <option value="" disabled>Pilih modul</option>
                        <option v-for="module in modules" :key="module.id" :value="module.id">{{ module.title }}</option>
                    </BaseSelect>
                    <BaseSelect id="quiz-purpose" v-model="form.purpose" label="Tujuan Quiz" :error="form.errors.purpose" required>
                        <option value="pretest">Pretest</option>
                        <option value="posttest">Posttest</option>
                        <option value="practice">Latihan</option>
                    </BaseSelect>
                    <BaseInput id="quiz-title" v-model="form.title" label="Judul Quiz" placeholder="Contoh: Evaluasi Phishing" :error="form.errors.title" required />
                    <BaseInput id="quiz-passing-score" v-model.number="form.passing_score" type="number" label="Passing score (%)" hint="Nilai 1–100" :error="form.errors.passing_score" required />
                    <div class="flex flex-col-reverse gap-2 md:col-span-2 sm:flex-row sm:justify-end xl:col-span-4">
                        <BaseButton variant="ghost" :disabled="form.processing" @click="closeForm">Batal</BaseButton>
                        <BaseButton type="submit" :loading="form.processing">
                            {{ form.processing ? 'Menyimpan Quiz…' : 'Simpan Quiz' }}
                        </BaseButton>
                    </div>
                </form>
            </section>

            <section aria-labelledby="quiz-list-title">
                <div class="section-heading mb-4">
                    <div>
                        <p class="section-kicker">Katalog legacy</p>
                        <h2 id="quiz-list-title" class="font-display">Daftar Quiz</h2>
                        <p>{{ quizzes.length }} Quiz terhubung ke modul training.</p>
                    </div>
                </div>

                <template v-if="quizzes.length">
                    <BaseTableContainer class="hidden md:block" aria-label="Daftar Quiz">
                        <table class="w-full text-left text-sm">
                            <thead>
                                <tr>
                                    <th class="px-5 py-4">Quiz</th>
                                    <th class="px-5 py-4">Modul</th>
                                    <th class="px-5 py-4">Tujuan</th>
                                    <th class="px-5 py-4 text-right">Soal</th>
                                    <th class="px-5 py-4 text-right">Passing</th>
                                    <th class="px-5 py-4 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="quiz in quizzes" :key="quiz.id">
                                    <td class="px-5 py-4"><strong class="t-ink">{{ quiz.title }}</strong></td>
                                    <td class="px-5 py-4 t-muted">{{ quiz.module?.title ?? 'Modul tidak tersedia' }}</td>
                                    <td class="px-5 py-4"><BaseBadge variant="info">{{ purposeLabel(quiz.purpose) }}</BaseBadge></td>
                                    <td class="px-5 py-4 text-right tabular-nums t-ink">{{ quiz.questions?.length ?? 0 }}</td>
                                    <td class="px-5 py-4 text-right tabular-nums t-ink">{{ quiz.passing_score }}%</td>
                                    <td class="px-5 py-4 text-right"><Link :href="route('platform.quizzes.show', quiz.id)" class="btn" :class="quiz.module?.assignments_exists ? 'btn-secondary' : 'btn-primary'">{{ quiz.module?.assignments_exists ? 'Lihat bukti' : 'Buka edit' }}</Link></td>
                                </tr>
                            </tbody>
                        </table>
                    </BaseTableContainer>

                    <div class="grid gap-4 md:hidden">
                        <article v-for="quiz in quizzes" :key="quiz.id" class="card quiz-mobile-card">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0"><h3 class="font-display break-words text-lg t-ink">{{ quiz.title }}</h3><p class="mt-1 text-sm t-muted">{{ quiz.module?.title ?? 'Modul tidak tersedia' }}</p></div>
                                <BaseBadge variant="info">{{ purposeLabel(quiz.purpose) }}</BaseBadge>
                            </div>
                            <dl class="quiz-metrics">
                                <div><dt>Jumlah soal</dt><dd>{{ quiz.questions?.length ?? 0 }}</dd></div>
                                <div><dt>Passing score</dt><dd>{{ quiz.passing_score }}%</dd></div>
                            </dl>
                            <Link :href="route('platform.quizzes.show', quiz.id)" class="btn mt-5 w-full" :class="quiz.module?.assignments_exists ? 'btn-secondary' : 'btn-primary'">{{ quiz.module?.assignments_exists ? 'Lihat bukti' : 'Buka edit' }}</Link>
                        </article>
                    </div>
                </template>

                <div v-else class="card">
                    <EmptyState title="Belum ada Quiz legacy" message="Quiz baru hanya dapat ditambahkan sementara pada Module lama yang belum pernah ditugaskan." />
                    <div v-if="modules.length" class="flex justify-center px-6 pb-8"><BaseButton @click="openForm">Tambah Quiz kompatibilitas</BaseButton></div>
                </div>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.quiz-page{max-width:1200px;margin:0 auto}.quiz-hero{display:flex;align-items:center;justify-content:space-between;gap:24px;padding:clamp(24px,4vw,34px);background:linear-gradient(135deg,var(--surface),var(--surface-2))}.quiz-eyebrow,.section-kicker{margin:0;color:var(--nav-hover-text);font-size:.72rem;font-weight:700;letter-spacing:.11em;text-transform:uppercase}.quiz-hero h1{margin-top:8px;color:var(--ink);font-size:clamp(1.8rem,4vw,2.4rem);line-height:1.1}.quiz-intro{max-width:720px;margin-top:10px;color:var(--muted);font-size:.93rem;line-height:1.6}.quiz-create{padding:clamp(22px,4vw,32px)}.section-heading{display:flex;align-items:flex-end;justify-content:space-between;gap:16px}.section-heading h2{margin-top:6px;color:var(--ink);font-size:1.35rem}.section-heading p:not(.section-kicker){margin-top:6px;color:var(--muted);font-size:.86rem}.quiz-mobile-card{padding:20px}.quiz-metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:20px}.quiz-metrics div{padding:12px;border:1px solid var(--line);border-radius:14px;background:var(--surface-2)}.quiz-metrics dt{color:var(--muted);font-size:.72rem}.quiz-metrics dd{margin-top:5px;color:var(--ink);font-weight:700;text-align:right;font-variant-numeric:tabular-nums}@media(max-width:640px){.quiz-hero{align-items:flex-start;flex-direction:column}.section-heading{align-items:flex-start;flex-direction:column}}
</style>
