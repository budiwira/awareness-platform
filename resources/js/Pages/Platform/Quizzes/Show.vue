<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({ quiz: { type: Object, required: true }, isFrozen: Boolean });
const form = useForm({ question: '', options: ['', ''], correct_index: 0 });

const purposeLabel = (purpose) => ({ pretest: 'Pretest', posttest: 'Posttest', practice: 'Latihan' }[purpose] ?? 'Quiz');
const optionLetter = (index) => String.fromCharCode(65 + index);

const addOption = () => {
    if (form.options.length < 6) form.options.push('');
};

const removeOption = (index) => {
    if (form.options.length <= 2) return;
    form.options.splice(index, 1);
    if (form.correct_index >= form.options.length) form.correct_index = 0;
};

const submit = () => {
    form.post(route('platform.quizzes.questions.store', props.quiz.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <Head :title="quiz.title" />

    <AppLayout :title="quiz.title">
        <main class="quiz-authoring fade-in space-y-6">
            <Link :href="route('platform.quizzes.index')" class="back-link">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                Kembali ke daftar Quiz
            </Link>

            <header class="quiz-context card">
                <div class="min-w-0">
                    <p class="quiz-eyebrow">Training Legacy · Quiz authoring</p>
                    <h1 class="font-display break-words">{{ quiz.title }}</h1>
                    <p>Kelola pertanyaan dan kunci jawaban untuk modul <strong>{{ quiz.module?.title ?? 'yang tidak tersedia' }}</strong>.</p>
                </div>
                <div class="context-badges">
                    <BaseBadge variant="info">{{ purposeLabel(quiz.purpose) }}</BaseBadge>
                    <BaseBadge variant="neutral">{{ quiz.questions?.length ?? 0 }} soal</BaseBadge>
                </div>
                <dl class="quiz-meta">
                    <div><dt>Passing score</dt><dd>{{ quiz.passing_score }}%</dd></div>
                    <div><dt>Jumlah pertanyaan</dt><dd>{{ quiz.questions?.length ?? 0 }}</dd></div>
                    <div><dt>Visibilitas kunci</dt><dd>Platform Admin</dd></div>
                </dl>
            </header>
            <BaseAlert :variant="isFrozen ? 'info' : 'warning'" :title="isFrozen ? 'Bukti Quiz dibekukan' : 'Quiz legacy sementara'">
                {{ isFrozen ? 'Pertanyaan dan kunci jawaban hanya dapat ditinjau. Perubahan diblokir server-side karena Module pernah ditugaskan.' : 'Quiz ini hanya dapat diperbaiki selama Module belum pernah ditugaskan; Course tetap menjadi authoring utama.' }}
            </BaseAlert>

            <section aria-labelledby="question-list-title">
                <div class="section-heading">
                    <div><p class="section-kicker">Bank pertanyaan</p><h2 id="question-list-title" class="font-display">Pertanyaan Quiz</h2><p>Kunci jawaban ditandai dengan ikon dan label, bukan warna saja.</p></div>
                </div>

                <div v-if="quiz.questions?.length" class="mt-4 space-y-4">
                    <article v-for="(question, questionIndex) in quiz.questions" :key="question.id" class="question-card card">
                        <header class="question-header">
                            <span class="question-number" aria-hidden="true">{{ questionIndex + 1 }}</span>
                            <div class="min-w-0"><p class="question-label">Pertanyaan {{ questionIndex + 1 }}</p><h3 class="break-words">{{ question.question }}</h3></div>
                        </header>
                        <ol class="answer-list" :aria-label="`Pilihan jawaban pertanyaan ${questionIndex + 1}`">
                            <li v-for="(option, optionIndex) in question.options" :key="optionIndex" :class="['answer-option', { 'is-correct': optionIndex === question.correct_index }]">
                                <span class="answer-letter">{{ optionLetter(optionIndex) }}</span>
                                <span class="min-w-0 flex-1 break-words">{{ option }}</span>
                                <span v-if="optionIndex === question.correct_index" class="correct-label">
                                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" /></svg>
                                    Kunci jawaban
                                </span>
                            </li>
                        </ol>
                    </article>
                </div>
                <div v-else class="card mt-4"><EmptyState title="Belum ada pertanyaan" :message="isFrozen ? 'Bukti Quiz ini tidak memiliki pertanyaan dan tetap baca-saja.' : 'Gunakan formulir di bawah untuk menambahkan pertanyaan pertama.'" /></div>
            </section>

            <section v-if="!isFrozen" class="question-editor card" aria-labelledby="question-editor-title">
                <div class="section-heading">
                    <div><p class="section-kicker">Question editor</p><h2 id="question-editor-title" class="font-display">Tambah pertanyaan</h2><p>Tambahkan 2–6 pilihan, lalu tandai satu pilihan sebagai kunci jawaban.</p></div>
                </div>

                <form class="mt-6 space-y-6" @submit.prevent="submit">
                    <BaseTextarea id="quiz-question" v-model="form.question" label="Pertanyaan" placeholder="Tulis pertanyaan yang jelas dan tidak ambigu" :rows="4" :maxlength="1000" :error="form.errors.question" hint="Maksimum 1.000 karakter" required />

                    <fieldset class="option-fieldset">
                        <legend class="font-display">Pilihan jawaban</legend>
                        <p class="option-help">Pilih radio untuk menentukan kunci jawaban. Server tetap memvalidasi seluruh opsi saat disimpan.</p>
                        <div class="mt-4 space-y-3">
                            <div v-for="(_, index) in form.options" :key="index" :class="['option-editor', { 'is-selected': form.correct_index === index }]">
                                <label class="correct-control">
                                    <input v-model="form.correct_index" type="radio" name="correct-answer" :value="index" :aria-label="`Jadikan pilihan ${optionLetter(index)} kunci jawaban`" />
                                    <span class="radio-visual" aria-hidden="true"></span>
                                    <span class="sr-only">Kunci jawaban pilihan {{ optionLetter(index) }}</span>
                                </label>
                                <span class="option-letter" aria-hidden="true">{{ optionLetter(index) }}</span>
                                <BaseInput :id="`quiz-option-${index}`" v-model="form.options[index]" :label="`Pilihan ${optionLetter(index)}`" :error="form.errors[`options.${index}`]" class="min-w-0 flex-1" required />
                                <BaseButton v-if="form.options.length > 2" variant="ghost" :aria-label="`Hapus pilihan ${optionLetter(index)}`" @click="removeOption(index)">
                                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="M6 12h12" /></svg>
                                    <span class="hidden sm:inline">Hapus</span>
                                </BaseButton>
                            </div>
                        </div>
                        <p v-if="form.errors.options" class="field-error" role="alert">{{ form.errors.options }}</p>
                        <p v-if="form.errors.correct_index" class="field-error" role="alert">{{ form.errors.correct_index }}</p>
                        <BaseButton class="mt-4" variant="secondary" :disabled="form.options.length >= 6 || form.processing" @click="addOption">
                            <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="M12 5v14M5 12h14" /></svg>
                            Tambah pilihan
                        </BaseButton>
                    </fieldset>

                    <div class="editor-actions">
                        <Link :href="route('platform.quizzes.index')" class="btn btn-secondary">Selesai</Link>
                        <BaseButton type="submit" :loading="form.processing">
                            {{ form.processing ? 'Menyimpan pertanyaan…' : 'Simpan pertanyaan' }}
                        </BaseButton>
                    </div>
                </form>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.quiz-authoring{max-width:1100px;margin:0 auto}.back-link{min-height:44px;display:inline-flex;align-items:center;gap:8px;border-radius:10px;color:var(--nav-hover-text);font-size:.875rem;font-weight:600}.back-link svg{width:18px;height:18px}.back-link:hover{text-decoration:underline;text-underline-offset:3px}.back-link:focus-visible{outline:2px solid var(--nav-active-bg);outline-offset:3px}.quiz-context{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:20px;padding:clamp(24px,4vw,34px);background:linear-gradient(135deg,var(--surface),var(--surface-2))}.quiz-eyebrow,.section-kicker{margin:0;color:var(--nav-hover-text);font-size:.72rem;font-weight:700;letter-spacing:.11em;text-transform:uppercase}.quiz-context h1{margin-top:8px;color:var(--ink);font-size:clamp(1.75rem,4vw,2.35rem);line-height:1.15}.quiz-context p:not(.quiz-eyebrow){max-width:720px;margin-top:10px;color:var(--muted);font-size:.9rem;line-height:1.6}.quiz-context strong{color:var(--ink)}.context-badges{display:flex;align-items:flex-start;justify-content:flex-end;gap:8px;flex-wrap:wrap}.quiz-meta{grid-column:1/-1;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.quiz-meta div{padding:14px;border:1px solid var(--line);border-radius:14px;background:var(--surface)}.quiz-meta dt{color:var(--muted);font-size:.72rem}.quiz-meta dd{margin-top:5px;color:var(--ink);font-weight:700;text-align:right;font-variant-numeric:tabular-nums}.section-heading h2{margin-top:6px;color:var(--ink);font-size:1.35rem}.section-heading p:not(.section-kicker){margin-top:6px;color:var(--muted);font-size:.86rem}.question-card{padding:clamp(20px,3vw,28px)}.question-header{display:flex;align-items:flex-start;gap:14px}.question-number{width:36px;height:36px;display:grid;place-items:center;flex:none;border-radius:12px;color:var(--nav-hover-text);background:var(--brand-soft);font-family:var(--font-display);font-weight:700}.question-label{color:var(--muted);font-size:.72rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase}.question-header h3{margin-top:4px;color:var(--ink);font-size:1rem;font-weight:650;line-height:1.55}.answer-list{display:grid;gap:9px;margin-top:20px;padding:0;list-style:none}.answer-option{min-height:48px;display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid var(--line);border-radius:14px;color:var(--muted);background:var(--surface-2);font-size:.875rem}.answer-option.is-correct{border-color:var(--ok);color:var(--ink);background:var(--ok-bg)}.answer-letter,.option-letter{width:28px;height:28px;display:grid;place-items:center;flex:none;border:1px solid var(--line);border-radius:9px;color:var(--ink);background:var(--surface);font-size:.75rem;font-weight:700}.correct-label{display:inline-flex;align-items:center;gap:5px;flex:none;padding:4px 8px;border-radius:999px;color:var(--ok);background:var(--surface);font-size:.7rem;font-weight:700}.correct-label svg{width:14px;height:14px}.question-editor{padding:clamp(22px,4vw,32px)}.option-fieldset{padding:18px;border:1px solid var(--line);border-radius:18px;background:var(--surface-2)}.option-fieldset legend{padding:0 6px;color:var(--ink);font-weight:650}.option-help{color:var(--muted);font-size:.82rem;line-height:1.5}.option-editor{display:flex;align-items:center;gap:10px;padding:12px;border:1px solid var(--line);border-radius:16px;background:var(--surface);transition:border-color .18s ease,box-shadow .18s ease}.option-editor.is-selected{border-color:var(--brand);box-shadow:0 0 0 1px var(--brand-soft)}.correct-control{width:44px;height:44px;display:grid;place-items:center;flex:none;border-radius:12px;cursor:pointer}.correct-control:focus-within{outline:2px solid var(--nav-active-bg);outline-offset:2px}.correct-control input{position:absolute;width:1px;height:1px;opacity:0}.radio-visual{width:20px;height:20px;border:2px solid var(--input-border);border-radius:999px;background:var(--input-bg);box-shadow:inset 0 0 0 4px var(--input-bg)}.correct-control input:checked+.radio-visual{border-color:var(--nav-active-bg);background:var(--nav-active-bg)}.field-error{margin-top:8px;color:var(--danger);font-size:.8rem}.editor-actions{display:flex;justify-content:flex-end;gap:10px}.editor-actions>.btn{min-height:44px}@media(max-width:720px){.quiz-context{grid-template-columns:1fr}.context-badges{justify-content:flex-start}.quiz-meta{grid-template-columns:1fr}.option-editor{align-items:flex-start;flex-wrap:wrap}.option-editor :deep(.base-input-wrap){order:4;width:100%;flex-basis:100%}.editor-actions{flex-direction:column-reverse}.editor-actions>*{width:100%}.correct-label{white-space:normal}}@media(prefers-reduced-motion:reduce){.option-editor{transition:none}}
</style>
