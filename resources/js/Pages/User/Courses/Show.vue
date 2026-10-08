<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseBadge } from '@/Components';

const props = defineProps({ runtime: { type: Object, required: true } });
const form = useForm({});
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(value)) : '—';
const completeArticle = () => form.post(route('user.courses.items.complete', [props.runtime.assignment.id, props.runtime.requested_item.id]), { preserveScroll: true });
const iconPath = (item) => item.completed ? 'M5 13l4 4L19 7' : (item.locked ? 'M8 11V7a4 4 0 118 0v4m-9 0h10v9H7z' : 'M9 5l7 7-7 7');

const videoElement = ref(null);
const sessionId = ref(null);
const sessionError = ref('');
const sessionStarting = ref(false);
const progress = ref(props.runtime.requested_item?.video?.progress ?? null);
const video = computed(() => props.runtime.requested_item?.type === 'video' ? props.runtime.requested_item.video : null);
const externalUrl = computed(() => {
    if (video.value?.source_type === 'youtube') return `https://www.youtube-nocookie.com/embed/${video.value.external_video_id}`;
    if (video.value?.source_type === 'vimeo') return `https://player.vimeo.com/video/${video.value.external_video_id}`;
    return null;
});
const previousItem = computed(() => props.runtime.navigation?.previous ?? null);
const nextItem = computed(() => props.runtime.navigation?.next ?? null);
const quiz = computed(() => props.runtime.requested_item?.type === 'quiz' ? props.runtime.requested_item.quiz : null);
const quizAttempt = ref(null);
const quizResult = ref(null);
const quizReview = ref(null);
const quizError = ref('');
const quizBusy = ref(false);
const currentQuestion = ref(0);
const answers = ref({});
const remainingSeconds = ref(null);

const syncQuizTimer = () => {
    if (!quizAttempt.value?.deadline_at) {
        remainingSeconds.value = null;
        return;
    }
    remainingSeconds.value = Math.max(0, Math.floor((new Date(quizAttempt.value.deadline_at).getTime() - Date.now()) / 1000));
};
const timerLabel = computed(() => {
    if (remainingSeconds.value === null) return 'Tanpa batas waktu';
    const minutes = Math.floor(remainingSeconds.value / 60).toString().padStart(2, '0');
    const seconds = (remainingSeconds.value % 60).toString().padStart(2, '0');
    return `${minutes}:${seconds}`;
});
const startQuiz = async () => {
    quizBusy.value = true;
    quizError.value = '';
    try {
        const { data } = await axios.post(route('user.courses.items.quiz.start', [props.runtime.assignment.id, props.runtime.requested_item.id]));
        quizAttempt.value = data;
        answers.value = Object.fromEntries(data.questions.filter((question) => question.answer !== null).map((question) => [question.id, question.answer]));
        currentQuestion.value = 0;
        syncQuizTimer();
    } catch (error) {
        quizError.value = error.response?.data?.message ?? 'Attempt Quiz tidak dapat dimulai.';
    } finally {
        quizBusy.value = false;
    }
};
const submitQuiz = async () => {
    if (!window.confirm('Kirim jawaban Quiz sekarang? Jawaban tidak dapat diubah setelah dikirim.')) return;
    quizBusy.value = true;
    quizError.value = '';
    try {
        const { data } = await axios.post(route('user.courses.items.quiz.submit', [props.runtime.assignment.id, props.runtime.requested_item.id, quizAttempt.value.attempt_id]), { answers: answers.value });
        quizResult.value = data;
        quizAttempt.value = null;
    } catch (error) {
        quizError.value = error.response?.data?.message ?? 'Jawaban Quiz tidak dapat dikirim.';
    } finally {
        quizBusy.value = false;
    }
};
const loadQuizReview = async (attemptId = quizResult.value?.attempt_id ?? quiz.value?.passed_attempt_id) => {
    quizBusy.value = true;
    quizError.value = '';
    try {
        const { data } = await axios.get(route('user.courses.items.quiz.review', [props.runtime.assignment.id, props.runtime.requested_item.id, attemptId]));
        quizReview.value = data;
        quizResult.value = null;
    } catch (error) {
        quizError.value = error.response?.data?.message ?? 'Review Quiz tidak dapat dibuka.';
    } finally {
        quizBusy.value = false;
    }
};

let sequence = 0;
let lastPosition = 0;
let sessionStartedAt = 0;
let heartbeatTimer = null;
let sessionPromise = null;
let eventQueue = Promise.resolve();
let quizTimer = null;

const videoRouteArgs = () => [props.runtime.assignment.id, props.runtime.requested_item.id];
const stopHeartbeat = () => {
    if (heartbeatTimer !== null) window.clearInterval(heartbeatTimer);
    heartbeatTimer = null;
};
const startHeartbeat = (seconds = 10) => {
    stopHeartbeat();
    heartbeatTimer = window.setInterval(() => {
        if (videoElement.value && !videoElement.value.paused && !videoElement.value.ended) queueEvent('playing');
    }, seconds * 1000);
};
const ensureSession = async () => {
    if (sessionId.value || !video.value?.telemetry_enabled) return sessionId.value;
    if (sessionPromise) return sessionPromise;
    sessionStarting.value = true;
    sessionError.value = '';
    sessionPromise = axios.post(route('user.courses.items.video.session', videoRouteArgs()))
        .then(({ data }) => {
            sessionId.value = data.session_id;
            sessionStartedAt = performance.now();
            lastPosition = videoElement.value?.currentTime ?? 0;
            startHeartbeat(data.heartbeat_seconds);
            return data.session_id;
        })
        .catch(() => {
            sessionError.value = 'Sesi progres Video tidak dapat dimulai. Muat ulang halaman untuk mencoba lagi.';
            return null;
        })
        .finally(() => {
            sessionStarting.value = false;
            sessionPromise = null;
        });
    return sessionPromise;
};
const sendEvent = async (playerState, resetAnchor = false) => {
    const activeSession = await ensureSession();
    if (!activeSession || !videoElement.value) return;
    const currentPosition = videoElement.value.currentTime;
    const { data } = await axios.post(route('user.courses.items.video.events', videoRouteArgs()), {
        session_id: activeSession,
        sequence: ++sequence,
        from_seconds: resetAnchor ? currentPosition : lastPosition,
        to_seconds: currentPosition,
        client_elapsed_ms: Math.max(0, Math.round(performance.now() - sessionStartedAt)),
        player_state: playerState,
    });
    lastPosition = currentPosition;
    progress.value = data;
    if (data.completed) {
        stopHeartbeat();
        router.reload({ only: ['runtime'], preserveScroll: true });
    }
};
const queueEvent = (playerState, resetAnchor = false) => {
    if (!video.value?.telemetry_enabled) return;
    eventQueue = eventQueue
        .then(() => sendEvent(playerState, resetAnchor))
        .catch(() => { sessionError.value = 'Progres Video belum tersimpan. Pemutaran dapat dilanjutkan dan akan dicoba lagi.'; });
};
const handlePlay = () => {
    startHeartbeat();
    queueEvent('playing', true);
};
const handlePause = () => {
    if (videoElement.value?.ended) {
        stopHeartbeat();
        return;
    }
    queueEvent('playing');
    queueEvent('paused', true);
    stopHeartbeat();
};
const handleSeeked = () => queueEvent('seeking', true);
const handleEnded = () => {
    queueEvent('ended');
    stopHeartbeat();
};
const handleVisibility = () => {
    if (document.visibilityState === 'hidden' && videoElement.value && !videoElement.value.paused) {
        queueEvent('playing');
        queueEvent('hidden', true);
    }
};

onMounted(() => {
    document.addEventListener('visibilitychange', handleVisibility);
    quizTimer = window.setInterval(syncQuizTimer, 1000);
});
watch(() => props.runtime.requested_item?.id, () => {
    stopHeartbeat();
    sessionId.value = null;
    sessionError.value = '';
    progress.value = props.runtime.requested_item?.video?.progress ?? null;
    sequence = 0;
    lastPosition = 0;
    sessionStartedAt = 0;
    sessionPromise = null;
    eventQueue = Promise.resolve();
    quizAttempt.value = null;
    quizResult.value = null;
    quizReview.value = null;
    quizError.value = '';
    answers.value = {};
});
onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibility);
    stopHeartbeat();
    if (quizTimer !== null) window.clearInterval(quizTimer);
});
</script>

<template>
    <Head :title="runtime.course.title" />
    <AppLayout :title="runtime.course.title">
        <section class="course-hero fade-in">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="max-w-3xl">
                    <p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand)">Course v{{ runtime.course.version_number }}</p>
                    <h1 class="font-display mt-2 text-2xl font-semibold t-ink">{{ runtime.course.title }}</h1>
                    <p v-if="runtime.course.description" class="mt-3 text-sm leading-6 t-muted">{{ runtime.course.description }}</p>
                </div>
                <BaseBadge :variant="runtime.required_complete ? 'success' : runtime.assignment.status === 'needs_attention' ? 'danger' : 'info'">{{ runtime.required_complete ? 'Course selesai' : runtime.assignment.status === 'needs_attention' ? 'Perlu perhatian' : 'Sedang dipelajari' }}</BaseBadge>
            </div>
            <div class="mt-6 max-w-xl" aria-live="polite"><div class="flex items-center justify-between gap-3 text-sm"><span class="t-muted">Progres materi wajib</span><strong class="tabular-nums t-ink">{{ runtime.progress.percentage }}%</strong></div><div class="mt-2 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" aria-label="Progres Course" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="runtime.progress.percentage"><div class="h-full rounded-full transition-[width] duration-200" style="background: var(--brand)" :style="{ width: `${runtime.progress.percentage}%` }" /></div><p class="mt-2 text-xs t-muted">{{ runtime.progress.required_completed }} / {{ runtime.progress.required_total }} wajib<span v-if="runtime.progress.optional_total"> · {{ runtime.progress.optional_completed }} / {{ runtime.progress.optional_total }} opsional</span></p></div>
            <Link v-if="runtime.continue_learning" :href="route('user.courses.items.show', [runtime.assignment.id, runtime.continue_learning.item_id])" class="btn btn-primary mt-6 transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2">
                Lanjutkan: {{ runtime.continue_learning.title }}
            </Link>
        </section>

        <div class="mt-6 grid min-w-0 gap-6 xl:grid-cols-[20rem_minmax(0,1fr)]">
            <nav class="card self-start p-4 fade-in" aria-label="Navigasi Course">
                <section v-for="module in runtime.modules" :key="module.id" class="not-last:mb-5">
                    <h2 class="font-display px-2 text-sm font-semibold t-ink">{{ module.position }}. {{ module.title }}</h2>
                    <ul class="mt-2 space-y-1">
                        <li v-for="item in module.items" :key="item.id">
                            <Link
                                v-if="item.accessible"
                                :href="route('user.courses.items.show', [runtime.assignment.id, item.id])"
                                class="course-item-link"
                                :class="{ 'course-item-current': runtime.requested_item?.id === item.id }"
                            >
                                <svg class="h-4 w-4 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" :d="iconPath(item)" /></svg>
                                <span class="min-w-0 flex-1 truncate">{{ item.title }}</span><span v-if="!item.required" class="text-xs t-muted">Opsional</span>
                            </Link>
                            <span v-else class="course-item-link cursor-not-allowed opacity-60" aria-disabled="true">
                                <svg class="h-4 w-4 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" :d="iconPath(item)" /></svg>
                                <span class="min-w-0 flex-1 truncate">{{ item.title }}</span>
                            </span>
                        </li>
                    </ul>
                </section>
            </nav>

            <main class="min-w-0">
                <article v-if="runtime.requested_item?.type === 'article'" class="card p-6 sm:p-8 fade-in">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b b-line pb-5">
                        <div><p class="text-xs font-semibold uppercase tracking-wide t-muted">Article</p><h2 class="font-display mt-1 text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h2></div>
                        <BaseBadge :variant="runtime.requested_item.completed ? 'success' : 'neutral'">{{ runtime.requested_item.completed ? 'Selesai' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}</BaseBadge>
                    </div>
                    <div class="prose prose-slate mx-auto mt-7 max-w-3xl dark:prose-invert" v-html="runtime.requested_item.content_html" />
                    <form v-if="!runtime.requested_item.completed && runtime.assignment.status !== 'completed'" class="mt-8 border-t b-line pt-6" @submit.prevent="completeArticle">
                        <button class="btn btn-primary w-full justify-center transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 sm:w-auto" type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Menyimpan progres…' : 'Tandai sebagai selesai' }}
                        </button>
                    </form>
                </article>
                <article v-else-if="runtime.requested_item?.type === 'video'" class="card overflow-hidden fade-in">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b b-line p-6 sm:px-8">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide t-muted">Video</p>
                            <h2 class="font-display mt-1 text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h2>
                        </div>
                        <BaseBadge :variant="progress?.completed ? 'success' : 'neutral'">{{ progress?.completed ? 'Selesai' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}</BaseBadge>
                    </div>

                    <div class="video-stage">
                        <video
                            v-if="video.source_type === 'private'"
                            ref="videoElement"
                            class="aspect-video w-full bg-black"
                            :src="video.media_url"
                            :poster="video.poster_url || undefined"
                            controls
                            preload="metadata"
                            playsinline
                            @play="handlePlay"
                            @pause="handlePause"
                            @seeked="handleSeeked"
                            @ended="handleEnded"
                        >
                            <track
                                v-for="caption in video.captions.filter((track) => track.url)"
                                :key="`${caption.language_code}-${caption.label}`"
                                kind="captions"
                                :src="caption.url"
                                :srclang="caption.language_code"
                                :label="caption.label"
                                :default="caption.is_default"
                            >
                            Browser Anda tidak mendukung pemutar Video.
                        </video>
                        <iframe
                            v-else-if="externalUrl"
                            class="aspect-video w-full border-0"
                            :src="externalUrl"
                            :title="runtime.requested_item.title"
                            loading="lazy"
                            allow="accelerometer; autoplay; encrypted-media; picture-in-picture"
                            allowfullscreen
                        />
                    </div>

                    <div class="space-y-5 p-6 sm:p-8">
                        <div v-if="video.source_type === 'private'" aria-live="polite">
                            <div class="flex items-center justify-between gap-4 text-sm">
                                <span class="font-medium t-ink">Ditonton</span>
                                <span class="tabular-nums t-muted">{{ Number(progress?.coverage_percent ?? 0).toFixed(2) }}%</span>
                            </div>
                            <div class="mt-2 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" aria-label="Cakupan tonton unik" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress?.coverage_percent ?? 0">
                                <div class="h-full rounded-full transition-[width] duration-200" style="background: var(--brand)" :style="{ width: `${Math.min(100, progress?.coverage_percent ?? 0)}%` }" />
                            </div>
                            <p class="mt-2 text-xs leading-5 t-muted">Tonton setidaknya 90% video ini untuk menyelesaikan materi. Progres dihitung dari rentang pemutaran unik yang diterima server.</p>
                            <p v-if="sessionStarting" class="mt-3 text-sm t-muted">Menyiapkan sesi progres…</p>
                            <p v-if="sessionError" class="mt-3 rounded-xl border p-3 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ sessionError }}</p>
                        </div>
                        <p v-else class="text-sm leading-6 t-muted">Video eksternal opsional dapat ditonton, tetapi tidak menghasilkan completion otoritatif.</p>

                        <div class="flex flex-wrap items-center justify-between gap-3 border-t b-line pt-5">
                            <Link v-if="previousItem" :href="route('user.courses.items.show', [runtime.assignment.id, previousItem.item_id])" class="btn btn-secondary transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2">Materi sebelumnya</Link>
                            <span v-else />
                            <Link v-if="nextItem" :href="route('user.courses.items.show', [runtime.assignment.id, nextItem.item_id])" class="btn btn-primary transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2">Materi berikutnya</Link>
                        </div>
                    </div>
                </article>
                <article v-else-if="runtime.requested_item?.type === 'quiz'" class="card overflow-hidden fade-in">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b b-line p-6 sm:px-8">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide t-muted">Quiz {{ quiz.purpose.replaceAll('_', ' ') }}</p>
                            <h2 class="font-display mt-1 text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h2>
                            <p v-if="quiz.instructions" class="mt-2 text-sm leading-6 t-muted">{{ quiz.instructions }}</p>
                        </div>
                        <BaseBadge :variant="quiz.status === 'passed' ? 'success' : quiz.status === 'needs_attention' ? 'warning' : 'neutral'">
                            {{ quiz.status === 'passed' ? 'Lulus' : quiz.status === 'needs_attention' ? 'Perlu perhatian' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}
                        </BaseBadge>
                    </div>

                    <div class="space-y-6 p-6 sm:p-8">
                        <div class="grid gap-3 text-sm sm:grid-cols-3">
                            <div class="quiz-stat"><span class="t-muted">Nilai lulus</span><strong class="tabular-nums t-ink">{{ quiz.passing_score }}</strong></div>
                            <div class="quiz-stat"><span class="t-muted">Pertanyaan</span><strong class="tabular-nums t-ink">{{ quiz.question_count }}</strong></div>
                            <div class="quiz-stat"><span class="t-muted">Attempt tersisa</span><strong class="tabular-nums t-ink">{{ quizResult?.attempts_remaining ?? quiz.attempts_remaining }} / {{ quizResult?.attempt_limit ?? quiz.attempt_limit }}</strong></div>
                        </div>

                        <div v-if="quizError" class="rounded-xl border p-4 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ quizError }}</div>
                        <div v-if="quiz.status === 'needs_attention' && !quizResult" class="rounded-2xl border p-5" style="border-color: var(--warn); background: var(--warn-bg)">
                            <h3 class="font-display font-semibold t-ink">Quiz memerlukan perhatian</h3>
                            <p class="mt-2 text-sm leading-6 t-muted">Batas attempt telah habis. Hubungi Admin Organisasi untuk evaluasi dan satu attempt tambahan.</p>
                        </div>

                        <div v-if="quizAttempt" class="space-y-5">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-sm font-semibold t-ink">Pertanyaan {{ currentQuestion + 1 }} dari {{ quizAttempt.questions.length }}</p>
                                <span class="rounded-full border px-3 py-1 text-sm font-semibold tabular-nums b-line t-ink" aria-live="polite">{{ timerLabel }}</span>
                            </div>
                            <fieldset v-if="quizAttempt.questions[currentQuestion]" class="space-y-3">
                                <legend class="font-display text-lg font-semibold leading-7 t-ink">{{ quizAttempt.questions[currentQuestion].question }}</legend>
                                <label v-for="(option, optionIndex) in quizAttempt.questions[currentQuestion].options" :key="optionIndex" class="quiz-option">
                                    <input v-model="answers[quizAttempt.questions[currentQuestion].id]" type="radio" :name="`question-${quizAttempt.questions[currentQuestion].id}`" :value="optionIndex" class="h-4 w-4" style="accent-color: var(--brand)">
                                    <span>{{ option }}</span>
                                </label>
                            </fieldset>
                            <div class="flex flex-wrap justify-between gap-3 border-t b-line pt-5">
                                <button type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="currentQuestion === 0" @click="currentQuestion--">Sebelumnya</button>
                                <button v-if="currentQuestion < quizAttempt.questions.length - 1" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" @click="currentQuestion++">Berikutnya</button>
                                <button v-else type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="submitQuiz">{{ quizBusy ? 'Mengirim jawaban…' : 'Kirim Quiz' }}</button>
                            </div>
                        </div>

                        <div v-else-if="quizResult" class="rounded-2xl border p-5 b-line" aria-live="polite">
                            <h3 class="font-display text-lg font-semibold t-ink">{{ quizResult.passed ? 'Quiz lulus' : 'Quiz belum lulus' }}</h3>
                            <p class="mt-2 text-sm t-muted">Nilai Anda <strong class="tabular-nums t-ink">{{ quizResult.score ?? '—' }}</strong>. {{ quizResult.message }}</p>
                            <div class="mt-5 flex flex-wrap gap-3">
                                <button v-if="quizResult.passed" type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="loadQuizReview()">{{ quizBusy ? 'Membuka review…' : 'Tinjau jawaban' }}</button>
                                <button v-else-if="quizResult.attempts_remaining > 0" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="startQuiz">{{ quizBusy ? 'Menyiapkan attempt…' : 'Coba lagi' }}</button>
                            </div>
                        </div>

                        <div v-else-if="quizReview" class="space-y-4">
                            <div v-for="(question, index) in quizReview.questions" :key="index" class="rounded-2xl border p-5 b-line">
                                <h3 class="font-semibold t-ink">{{ index + 1 }}. {{ question.question }}</h3>
                                <p class="mt-2 text-sm" :style="{ color: question.correct ? 'var(--ok)' : 'var(--danger)' }">{{ question.correct ? 'Jawaban Anda benar.' : 'Jawaban Anda belum tepat.' }}</p>
                                <p class="mt-2 text-sm t-muted">Jawaban benar: <strong class="t-ink">{{ question.options[question.correct_index] }}</strong></p>
                                <p v-if="question.explanation" class="mt-2 text-sm leading-6 t-muted">{{ question.explanation }}</p>
                            </div>
                        </div>

                        <div v-else class="flex flex-wrap gap-3">
                            <button v-if="quiz.status !== 'passed' && quiz.status !== 'needs_attention' && quiz.attempts_remaining > 0" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="startQuiz">
                                {{ quizBusy ? 'Menyiapkan attempt…' : quiz.active_attempt_id ? 'Lanjutkan attempt' : 'Mulai Quiz' }}
                            </button>
                            <button v-if="quiz.status === 'passed'" type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="loadQuizReview()">{{ quizBusy ? 'Membuka review…' : 'Tinjau jawaban lulus' }}</button>
                        </div>
                    </div>
                </article>
                <div v-else-if="runtime.requested_item" class="card p-8 text-center fade-in">
                    <h2 class="font-display text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h2>
                    <p class="mt-2 text-sm t-muted">Runtime {{ runtime.requested_item.type }} akan tersedia pada fase berikutnya.</p>
                </div>
                <div v-else-if="runtime.assignment.status === 'completed'" class="card p-8 text-center fade-in">
                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl" style="background: var(--brand-soft); color: var(--brand)"><svg class="h-7 w-7" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg></div>
                    <p class="mt-6 text-xs font-semibold uppercase tracking-[0.18em]" style="color: var(--brand-contrast)">Course selesai</p>
                    <h2 class="font-display mt-2 text-2xl font-semibold t-ink">Selamat, {{ runtime.learner_name }}</h2>
                    <p class="mx-auto mt-3 max-w-xl text-sm leading-6 t-muted">Anda telah menyelesaikan seluruh materi wajib {{ runtime.course.title }} pada {{ formatDate(runtime.assignment.completed_at) }}. Materi tetap dapat ditinjau melalui kurikulum.</p>
                    <Link v-if="runtime.certificate_available" :href="route('user.courses.certificate', runtime.assignment.id)" class="btn btn-primary mt-6">Lihat sertifikat</Link>
                </div>
                <div v-else class="card p-8 fade-in">
                    <h2 class="font-display text-xl font-semibold t-ink">Tentang Course ini</h2>
                    <p class="mt-2 text-sm leading-6 t-muted">Pilih materi melalui kurikulum atau gunakan tombol Lanjutkan Learning untuk membuka item berikutnya.</p>
                    <div v-if="runtime.course.learning_objectives?.length" class="mt-6"><h3 class="font-display font-semibold t-ink">Tujuan pembelajaran</h3><ul class="mt-3 space-y-2 text-sm t-muted"><li v-for="objective in runtime.course.learning_objectives" :key="objective" class="flex gap-2"><svg class="mt-0.5 h-4 w-4 shrink-0" style="color: var(--brand)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" /></svg><span>{{ objective }}</span></li></ul></div>
                </div>
            </main>
        </div>
    </AppLayout>
</template>

<style scoped>
.course-hero { border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
.course-item-link { display: flex; align-items: center; gap: .65rem; border-radius: .85rem; padding: .7rem .75rem; color: var(--muted); transition: background-color 160ms ease, color 160ms ease, transform 160ms ease; }
a.course-item-link:hover { background: var(--surface-2); color: var(--ink); } a.course-item-link:active { transform: scale(.99); } a.course-item-link:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.course-item-current { background: var(--brand-soft); color: var(--brand-chip-text); }
.video-stage { background: var(--ink); }
.quiz-stat { display: flex; align-items: center; justify-content: space-between; gap: 1rem; border: 1px solid var(--line); border-radius: 1rem; padding: .85rem 1rem; background: var(--surface-2); }
.quiz-option { display: flex; min-height: 44px; cursor: pointer; align-items: center; gap: .75rem; border: 1px solid var(--line); border-radius: 1rem; padding: .8rem 1rem; color: var(--ink); transition: border-color 160ms ease, background-color 160ms ease, transform 160ms ease; }
.quiz-option:hover { border-color: var(--brand); background: var(--brand-soft); }
.quiz-option:active { transform: scale(.995); }
.quiz-option:focus-within { outline: 2px solid var(--brand); outline-offset: 2px; }
@media (prefers-reduced-motion: reduce) { .course-item-link, .video-stage * { transition: none !important; } }
</style>
