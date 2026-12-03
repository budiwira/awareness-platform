<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseBadge } from '@/Components';
import CourseArticleContent from '@/Components/CourseArticleContent.vue';
import CourseContentHeader from '@/Components/CourseContentHeader.vue';
import CourseDetailView from '@/Components/CourseDetailView.vue';
import CoursePreviewBanner from '@/Components/CoursePreviewBanner.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import LearningPlayerShell from '@/Components/LearningPlayerShell.vue';

const props = defineProps({
    runtime: { type: Object, required: true },
    previewMode: { type: Boolean, default: false },
    previewState: { type: String, default: '' },
});
const runtime = ref(props.runtime);
const ephemeralState = ref(props.previewState);
const form = useForm({});
const actionBusy = ref(false);
const previewError = ref('');
const decision = ref(null);
const formatDuration = (seconds) => seconds ? `${Math.max(1, Math.ceil(seconds / 60))} menit` : '';
const previewRouteArgs = () => [runtime.value.preview.course_id, runtime.value.preview.course_version_id];
const previewStorageKey = () => `course-preview:${runtime.value.preview.course_id}:${runtime.value.preview.course_version_id}`;
const previewItemStorageKey = () => `${previewStorageKey()}:item`;
const applyPreviewResponse = (data) => {
    if (data.runtime) runtime.value = data.runtime;
    if (data.preview_state) {
        ephemeralState.value = data.preview_state;
        if (props.previewMode) window.sessionStorage.setItem(previewStorageKey(), data.preview_state);
    }
    if (props.previewMode && data.runtime) {
        if (data.runtime.requested_item?.id) window.sessionStorage.setItem(previewItemStorageKey(), String(data.runtime.requested_item.id));
        else window.sessionStorage.removeItem(previewItemStorageKey());
    }
};
const previewPost = async (name, args = [], payload = {}) => {
    previewError.value = '';
    try {
        const { data } = await axios.post(route(name, [...previewRouteArgs(), ...args]), { preview_state: ephemeralState.value, ...payload });
        applyPreviewResponse(data);
        return data;
    } catch (error) {
        previewError.value = error.response?.data?.errors?.preview_state?.[0]
            ?? error.response?.data?.message
            ?? 'Preview tidak dapat dilanjutkan. Muat ulang untuk memulai sesi baru.';
        throw error;
    }
};
const openItem = async (itemId) => {
    if (!props.previewMode) return;
    actionBusy.value = true;
    try {
        await previewPost('platform.courses.preview.view', [], { item_id: itemId });
    } finally {
        actionBusy.value = false;
    }
};
const completeArticle = async () => {
    if (!props.previewMode) {
        form.post(route('user.courses.items.complete', [runtime.value.assignment.id, runtime.value.requested_item.id]), { preserveScroll: true });
        return;
    }
    actionBusy.value = true;
    try {
        await previewPost('platform.courses.preview.article.complete', [runtime.value.requested_item.id]);
    } finally {
        actionBusy.value = false;
    }
};
const resetPreview = () => {
    if (!actionBusy.value) decision.value = 'reset';
};
const confirmResetPreview = async () => {
    if (actionBusy.value) return;
    actionBusy.value = true;
    try {
        await previewPost('platform.courses.preview.reset');
        decision.value = null;
    } finally {
        actionBusy.value = false;
    }
};
const restartPreview = () => {
    window.sessionStorage.removeItem(previewStorageKey());
    window.sessionStorage.removeItem(previewItemStorageKey());
    window.location.reload();
};
const exitPreview = () => {
    window.sessionStorage.removeItem(previewStorageKey());
    window.sessionStorage.removeItem(previewItemStorageKey());
};
const videoElement = ref(null);
const sessionId = ref(null);
const sessionError = ref('');
const sessionStarting = ref(false);
const progress = ref(runtime.value.requested_item?.video?.progress ?? null);
const mediaLoading = ref(runtime.value.requested_item?.video?.source_type === 'private');
const mediaBuffering = ref(false);
const mediaPlaying = ref(false);
const mediaError = ref(false);
const playbackRate = ref(1);
const completionAnnouncement = ref('');
const video = computed(() => runtime.value.requested_item?.type === 'video' ? runtime.value.requested_item.video : null);
const externalUrl = computed(() => {
    if (video.value?.source_type === 'youtube') return `https://www.youtube-nocookie.com/embed/${video.value.external_video_id}`;
    if (video.value?.source_type === 'vimeo') return `https://player.vimeo.com/video/${video.value.external_video_id}`;
    return null;
});
const quiz = computed(() => runtime.value.requested_item?.type === 'quiz' ? runtime.value.requested_item.quiz : null);
const assessment = computed(() => quizResult.value?.assessment ?? quiz.value?.assessment ?? runtime.value.awareness_assessment ?? {});
const isAwarenessAssessment = computed(() => ['pretest', 'posttest'].includes(quiz.value?.purpose));
const quizResultHeading = computed(() => {
    if (quiz.value?.purpose === 'pretest') return 'Baseline Pretest ditetapkan';

    const label = quiz.value?.purpose === 'posttest' ? 'Posttest' : 'Quiz';

    return `${label} ${quizResult.value?.passed ? 'lulus' : 'belum lulus'}`;
});
const formatAssessmentScore = (score) => score === null || score === undefined ? '—' : `${score}%`;
const formatLearningGain = (gain) => gain === null || gain === undefined ? '—' : `${gain > 0 ? '+' : ''}${gain} pp`;
const formatAssessmentTime = (value) => value ? new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium', timeStyle: 'short',
}).format(new Date(value)) : '';
const quizStateLabel = computed(() => {
    if (quiz.value?.status === 'baseline_established') return 'Baseline ditetapkan';
    if (quiz.value?.status === 'cooldown') return 'Masa tunggu';
    if (quiz.value?.status === 'passed') return 'Lulus';
    if (quiz.value?.status === 'needs_attention') return 'Percobaan habis';
    if (quiz.value?.status === 'in_progress') return 'Sedang dikerjakan';
    return runtime.value.requested_item?.required ? 'Wajib' : 'Opsional';
});
const attemptRestored = computed(() => runtime.value.recovery?.kind === 'attempt_restored' && quiz.value?.attempts_remaining > 0);
const caseStudy = computed(() => runtime.value.requested_item?.type === 'case_study' ? runtime.value.requested_item.case_study : null);
const runtimeStatus = computed(() => props.previewMode
    ? (runtime.value.preview.needs_attention ? 'needs_attention' : (runtime.value.required_complete ? 'completed' : 'in_progress'))
    : runtime.value.assignment.status);
const videoStatusLabel = computed(() => {
    if (mediaError.value) return 'Video tidak dapat diputar';
    if (progress.value?.completed && runtimeStatus.value === 'completed') return 'Tinjauan historis';
    if (progress.value?.completed) return 'Video selesai';
    if (mediaLoading.value) return 'Menyiapkan video';
    if (mediaBuffering.value) return 'Video sedang dimuat';
    if (mediaPlaying.value) return 'Sedang diputar';
    return Number(progress.value?.coverage_percent ?? 0) > 0 ? 'Sebagian ditonton' : 'Belum dimulai';
});
const quizAttempt = ref(null);
const quizResult = ref(null);
const quizReview = ref(null);
const quizError = ref('');
const quizBusy = ref(false);
const currentQuestion = ref(0);
const answers = ref({});
const remainingSeconds = ref(null);
const caseDecisions = ref({});
const caseBusy = ref(false);
const caseError = ref('');
const caseUnknown = ref(false);

const caseDecisionPayload = () => (caseStudy.value?.scenes ?? []).map((scene) => ({
    scene_id: scene.id,
    selected_option_id: Number(caseDecisions.value[scene.id]),
}));
const caseComplete = computed(() => (caseStudy.value?.scenes ?? []).every((scene) => Number(caseDecisions.value[scene.id]) > 0));
const submitCaseStudy = () => {
    if (!caseBusy.value && caseComplete.value) decision.value = 'case-study';
};
const applyCaseStudyProjection = (projection) => {
    runtime.value.requested_item.case_study = projection;
    runtime.value.requested_item.completed = projection.state === 'completed';
    if (projection.state === 'completed') {
        caseDecisions.value = Object.fromEntries(projection.scenes.map((scene) => [scene.id, scene.selected_option_id]));
    }
};
const confirmSubmitCaseStudy = async () => {
    if (caseBusy.value) return;
    caseBusy.value = true;
    caseError.value = '';
    caseUnknown.value = false;
    try {
        if (props.previewMode) {
            await previewPost('platform.courses.preview.case-study.submit', [runtime.value.requested_item.id], { decisions: caseDecisionPayload() });
        } else {
            const { data } = await axios.post(route('user.courses.items.case-study.submit', [runtime.value.assignment.id, runtime.value.requested_item.id]), { decisions: caseDecisionPayload() });
            applyCaseStudyProjection(data);
            router.reload({ only: ['runtime'], preserveScroll: true });
        }
        decision.value = null;
    } catch (error) {
        decision.value = null;
        if (!error.response) {
            caseUnknown.value = true;
            caseError.value = 'Status pengiriman belum dapat dipastikan. Periksa status terbaru sebelum mencoba lagi.';
        } else {
            caseError.value = error.response?.data?.errors?.decisions?.[0] ?? error.response?.data?.message ?? 'Keputusan Case Study tidak dapat dikirim.';
        }
    } finally {
        caseBusy.value = false;
    }
};
const reconcileCaseStudy = async () => {
    if (caseBusy.value) return;
    caseBusy.value = true;
    caseError.value = '';
    try {
        if (props.previewMode) {
            await previewPost('platform.courses.preview.view', [], { item_id: runtime.value.requested_item.id });
        } else {
            const { data } = await axios.get(route('user.courses.items.case-study.show', [runtime.value.assignment.id, runtime.value.requested_item.id]));
            applyCaseStudyProjection(data);
        }
        caseUnknown.value = false;
        if (caseStudy.value?.state !== 'completed') caseError.value = 'Submission belum tercatat. Tinjau pilihan Anda sebelum mengirim kembali.';
    } catch (error) {
        caseError.value = error.response?.data?.message ?? 'Status Case Study belum dapat diperiksa. Coba lagi.';
    } finally {
        caseBusy.value = false;
    }
};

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
        const data = props.previewMode
            ? await previewPost('platform.courses.preview.quiz.start', [runtime.value.requested_item.id])
            : (await axios.post(route('user.courses.items.quiz.start', [runtime.value.assignment.id, runtime.value.requested_item.id]))).data;
        quizAttempt.value = data;
        answers.value = Object.fromEntries(data.questions.filter((question) => question.answer !== null).map((question) => [question.id, question.answer]));
        currentQuestion.value = 0;
        syncQuizTimer();
    } catch (error) {
        quizError.value = error.response?.data?.message ?? 'Percobaan Quiz tidak dapat dimulai.';
    } finally {
        quizBusy.value = false;
    }
};
const submitQuiz = () => {
    if (!quizBusy.value) decision.value = 'quiz';
};
const confirmSubmitQuiz = async () => {
    if (quizBusy.value) return;
    quizBusy.value = true;
    quizError.value = '';
    try {
        const data = props.previewMode
            ? await previewPost('platform.courses.preview.quiz.submit', [runtime.value.requested_item.id], { answers: answers.value })
            : (await axios.post(route('user.courses.items.quiz.submit', [runtime.value.assignment.id, runtime.value.requested_item.id, quizAttempt.value.attempt_id]), { answers: answers.value })).data;
        quizResult.value = data;
        quizAttempt.value = null;
        if (props.previewMode) await previewPost('platform.courses.preview.view', [], { item_id: runtime.value.requested_item.id });
        else router.reload({ only: ['runtime'], preserveScroll: true });
        decision.value = null;
    } catch (error) {
        quizError.value = error.response?.data?.message ?? 'Jawaban Quiz tidak dapat dikirim.';
    } finally {
        quizBusy.value = false;
    }
};
const confirmDecision = () => {
    if (decision.value === 'reset') return confirmResetPreview();
    if (decision.value === 'case-study') return confirmSubmitCaseStudy();
    return confirmSubmitQuiz();
};
const loadQuizReview = async (attemptId = quizResult.value?.attempt_id ?? quiz.value?.passed_attempt_id) => {
    quizBusy.value = true;
    quizError.value = '';
    try {
        const data = props.previewMode
            ? await previewPost('platform.courses.preview.quiz.review', [runtime.value.requested_item.id])
            : (await axios.get(route('user.courses.items.quiz.review', [runtime.value.assignment.id, runtime.value.requested_item.id, attemptId]))).data;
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
let restoringResume = false;
let bufferingTimer = null;
let retryResumePosition = null;

const videoRouteArgs = () => [runtime.value.assignment.id, runtime.value.requested_item.id];
const stopHeartbeat = () => {
    if (heartbeatTimer !== null) window.clearInterval(heartbeatTimer);
    heartbeatTimer = null;
};
const clearBuffering = () => {
    if (bufferingTimer !== null) window.clearTimeout(bufferingTimer);
    bufferingTimer = null;
    mediaBuffering.value = false;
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
    const request = props.previewMode
        ? previewPost('platform.courses.preview.video.session', [runtime.value.requested_item.id])
        : axios.post(route('user.courses.items.video.session', videoRouteArgs())).then(({ data }) => data);
    sessionPromise = request
        .then((data) => {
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
    const payload = {
        session_id: activeSession,
        sequence: ++sequence,
        from_seconds: resetAnchor ? currentPosition : lastPosition,
        to_seconds: currentPosition,
        client_elapsed_ms: Math.max(0, Math.round(performance.now() - sessionStartedAt)),
        player_state: playerState,
    };
    const data = props.previewMode
        ? await previewPost('platform.courses.preview.video.events', [runtime.value.requested_item.id], payload)
        : (await axios.post(route('user.courses.items.video.events', videoRouteArgs()), payload)).data;
    lastPosition = currentPosition;
    const wasCompleted = Boolean(progress.value?.completed);
    progress.value = data;
    if (data.completed) {
        if (!wasCompleted) completionAnnouncement.value = 'Video selesai. Penyelesaian telah dicatat dan Anda dapat melanjutkan ke materi berikutnya.';
        stopHeartbeat();
        if (props.previewMode) await previewPost('platform.courses.preview.view', [], { item_id: runtime.value.requested_item.id });
        else window.setTimeout(() => router.reload({ only: ['runtime'], preserveScroll: true }), 700);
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
const handlePlaying = () => {
    clearBuffering();
    mediaLoading.value = false;
    mediaPlaying.value = true;
};
const handlePause = () => {
    mediaPlaying.value = false;
    if (videoElement.value?.ended) {
        stopHeartbeat();
        return;
    }
    queueEvent('playing');
    queueEvent('paused', true);
    stopHeartbeat();
};
const handleLoadedMetadata = () => {
    if (!videoElement.value) return;
    const resumePosition = retryResumePosition ?? Number(video.value?.resume_position_seconds ?? 0);
    retryResumePosition = null;
    if (props.previewMode || video.value?.progress?.completed || !Number.isFinite(resumePosition) || resumePosition <= 0 || resumePosition >= videoElement.value.duration) {
        mediaLoading.value = false;
        return;
    }

    try {
        restoringResume = true;
        videoElement.value.currentTime = resumePosition;
        lastPosition = resumePosition;
    } catch {
        restoringResume = false;
        videoElement.value.currentTime = 0;
        lastPosition = 0;
        mediaLoading.value = false;
    }
};
const handleSeeked = () => {
    if (restoringResume) {
        restoringResume = false;
        lastPosition = videoElement.value?.currentTime ?? 0;
        mediaLoading.value = false;
        return;
    }
    queueEvent('seeking', true);
};
const handleEnded = () => {
    mediaPlaying.value = false;
    clearBuffering();
    queueEvent('ended');
    stopHeartbeat();
};
const handleCanPlay = () => {
    clearBuffering();
    if (!restoringResume) mediaLoading.value = false;
};
const handleLoadStart = () => {
    if (!mediaError.value) mediaLoading.value = true;
};
const handleWaiting = () => {
    if (mediaLoading.value || mediaError.value || bufferingTimer !== null) return;
    bufferingTimer = window.setTimeout(() => {
        bufferingTimer = null;
        if (!mediaError.value && videoElement.value && !videoElement.value.paused && !videoElement.value.ended) {
            mediaBuffering.value = true;
        }
    }, 300);
};
const handleMediaError = () => {
    clearBuffering();
    stopHeartbeat();
    mediaLoading.value = false;
    mediaPlaying.value = false;
    mediaError.value = true;
};
const retryVideo = () => {
    if (!videoElement.value) return;
    retryResumePosition = progress.value?.completed ? 0 : Number(videoElement.value.currentTime || video.value?.resume_position_seconds || 0);
    mediaError.value = false;
    mediaLoading.value = true;
    mediaPlaying.value = false;
    videoElement.value.load();
};
const changePlaybackRate = () => {
    if (videoElement.value) videoElement.value.playbackRate = Number(playbackRate.value);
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
    if (props.previewMode) {
        const retained = window.sessionStorage.getItem(previewStorageKey());
        if (retained) {
            ephemeralState.value = retained;
            const retainedItem = Number(window.sessionStorage.getItem(previewItemStorageKey()));
            previewPost('platform.courses.preview.view', [], { item_id: retainedItem > 0 ? retainedItem : null }).catch(() => {});
        } else {
            window.sessionStorage.setItem(previewStorageKey(), ephemeralState.value);
        }
    }
});
watch(() => props.runtime, (next) => { runtime.value = next; });
watch(() => runtime.value.requested_item?.id, () => {
    stopHeartbeat();
    sessionId.value = null;
    sessionError.value = '';
    progress.value = runtime.value.requested_item?.video?.progress ?? null;
    clearBuffering();
    mediaLoading.value = runtime.value.requested_item?.video?.source_type === 'private';
    mediaPlaying.value = false;
    mediaError.value = false;
    playbackRate.value = 1;
    completionAnnouncement.value = '';
    sequence = 0;
    lastPosition = 0;
    sessionStartedAt = 0;
    sessionPromise = null;
    eventQueue = Promise.resolve();
    restoringResume = false;
    retryResumePosition = null;
    quizAttempt.value = null;
    quizResult.value = null;
    quizReview.value = null;
    quizError.value = '';
    answers.value = {};
    caseDecisions.value = {};
    caseError.value = '';
    caseUnknown.value = false;
});
onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibility);
    stopHeartbeat();
    clearBuffering();
    if (quizTimer !== null) window.clearInterval(quizTimer);
});
</script>

<template>
    <Head :title="runtime.course.title" />
    <AppLayout v-if="!runtime.requested_item" :title="runtime.course.title">
        <CoursePreviewBanner
            v-if="previewMode"
            :runtime="runtime"
            :action-busy="actionBusy"
            :error="previewError"
            @reset="resetPreview"
            @restart="restartPreview"
            @exit="exitPreview"
        />
        <CourseDetailView
            :runtime="runtime"
            :runtime-status="runtimeStatus"
            :preview-mode="previewMode"
            :action-busy="actionBusy"
            @open-item="openItem"
        />
    </AppLayout>

    <LearningPlayerShell
        v-else
        :runtime="runtime"
        :preview-mode="previewMode"
        :action-busy="actionBusy"
        @open-item="openItem"
    >
        <template v-if="previewMode" #banner>
            <CoursePreviewBanner
                :runtime="runtime"
                :action-busy="actionBusy"
                :error="previewError"
                @reset="resetPreview"
                @restart="restartPreview"
                @exit="exitPreview"
            />
        </template>
                <article v-if="runtime.requested_item?.type === 'article'" class="content-experience player-article fade-in" data-testid="article-experience" :aria-busy="form.processing || actionBusy">
                    <CourseContentHeader type="article" :title="runtime.requested_item.title">
                        <template #label>Artikel</template>
                        <template #meta><p v-if="runtime.requested_item.estimated_duration_seconds" class="mt-3 text-sm t-muted">Estimasi baca {{ formatDuration(runtime.requested_item.estimated_duration_seconds) }}</p></template>
                        <template #state><BaseBadge :variant="runtime.requested_item.completed ? 'completed' : 'neutral'">{{ runtime.requested_item.completed ? 'Selesai' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}</BaseBadge></template>
                    </CourseContentHeader>
                    <div class="article-reading-surface">
                        <CourseArticleContent :html="runtime.requested_item.content_html" />
                    </div>
                    <div class="article-completion-zone">
                        <form v-if="!runtime.requested_item.completed && runtimeStatus !== 'completed'" @submit.prevent="completeArticle">
                            <p class="text-sm leading-6 t-muted">Selesaikan bacaan ini sebelum melanjutkan materi berikutnya.</p>
                            <button class="btn btn-primary mt-4 w-full justify-center transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 sm:w-auto" type="submit" :disabled="form.processing || actionBusy">
                                {{ form.processing || actionBusy ? (previewMode ? 'Memproses Preview...' : 'Menyimpan progres...') : 'Tandai sebagai selesai' }}
                            </button>
                        </form>
                        <div v-else class="completion-confirmation" role="status">
                            <svg class="h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                            <div><strong class="t-ink">Artikel selesai</strong><p class="mt-1 text-sm leading-6 t-muted">Progres bacaan ini telah dicatat oleh server.</p></div>
                        </div>
                    </div>
                </article>
                <article v-else-if="runtime.requested_item?.type === 'video'" class="content-experience player-video fade-in" data-testid="video-experience" :aria-busy="mediaLoading || sessionStarting">
                    <CourseContentHeader type="video" :title="runtime.requested_item.title" description="Tonton materi dan ikuti progres penyelesaian yang dicatat oleh server.">
                        <template #label>Video</template>
                        <template #state><BaseBadge :variant="progress?.completed ? 'completed' : 'neutral'">{{ progress?.completed ? 'Selesai' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}</BaseBadge></template>
                    </CourseContentHeader>

                    <div class="video-stage relative">
                        <video
                            v-if="video.source_type === 'private'"
                            ref="videoElement"
                            class="aspect-video w-full bg-black"
                            :src="video.media_url"
                            :poster="video.poster_url || undefined"
                            :aria-label="`Video: ${runtime.requested_item.title}`"
                            aria-describedby="course-video-progress course-video-status"
                            controls
                            preload="metadata"
                            playsinline
                            @loadstart="handleLoadStart"
                            @play="handlePlay"
                            @playing="handlePlaying"
                            @pause="handlePause"
                            @loadedmetadata="handleLoadedMetadata"
                            @canplay="handleCanPlay"
                            @waiting="handleWaiting"
                            @stalled="handleWaiting"
                            @error="handleMediaError"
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
                        <div v-if="video.source_type === 'private' && mediaLoading && !mediaError" class="video-state-overlay" role="status" aria-live="polite">
                            <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v3m0 12v3M3 12h3m12 0h3M5.64 5.64l2.12 2.12m8.48 8.48 2.12 2.12m0-12.72-2.12 2.12M7.76 16.24l-2.12 2.12" /></svg>
                            <span>Menyiapkan video...</span>
                        </div>
                        <div v-else-if="video.source_type === 'private' && mediaBuffering" class="video-state-overlay" role="status" aria-live="polite">
                            <svg class="h-5 w-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 5v14l11-7z" /></svg>
                            <span>Video sedang dimuat...</span>
                        </div>
                    </div>

                    <div class="video-support-panel space-y-5 p-5 sm:p-6">
                        <div v-if="video.source_type === 'private'">
                            <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                                <div>
                                    <p class="text-xs font-semibold uppercase tracking-wide t-muted">Status pemutaran</p>
                                    <p id="course-video-status" class="mt-1 font-medium t-ink" role="status" aria-live="polite">{{ videoStatusLabel }}</p>
                                </div>
                                <label class="min-w-36 text-sm font-medium t-ink" for="course-video-rate">Kecepatan putar
                                    <select id="course-video-rate" v-model.number="playbackRate" class="video-rate-select mt-1 block min-h-11 w-full rounded-xl border bg-[var(--surface)] px-3 py-2 text-sm t-ink" :disabled="mediaError" @change="changePlaybackRate">
                                        <option :value="0.75">0.75x</option>
                                        <option :value="1">1x</option>
                                        <option :value="1.25">1.25x</option>
                                        <option :value="1.5">1.5x</option>
                                        <option :value="2">2x</option>
                                    </select>
                                </label>
                            </div>
                            <div v-if="mediaError" class="rounded-2xl border p-4" style="border-color: var(--danger); background: var(--danger-bg)" role="alert">
                                <div class="flex items-start gap-3">
                                    <svg class="mt-0.5 h-5 w-5 shrink-0" style="color: var(--danger)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.6 17a2 2 0 0 0 1.73 3h15.34a2 2 0 0 0 1.73-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                                    <div class="min-w-0"><h3 class="font-display font-semibold t-ink">Video tidak dapat diputar</h3><p class="mt-1 text-sm leading-6 t-ink">Periksa koneksi Anda, lalu coba muat ulang video. Akses media tetap diperiksa kembali oleh server.</p><button type="button" class="btn btn-secondary mt-3 min-h-11 transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2" @click="retryVideo">Coba lagi</button></div>
                                </div>
                            </div>
                            <div v-if="progress?.completed" class="mt-4 rounded-2xl border p-4" style="border-color: var(--ok); background: var(--ok-bg)">
                                <div class="flex items-start gap-3"><svg class="mt-0.5 h-5 w-5 shrink-0" style="color: var(--ok)" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg><div><h3 class="font-display font-semibold t-ink">Video selesai</h3><p class="mt-1 text-sm leading-6 t-muted">Penyelesaian telah dicatat oleh server. Anda dapat melanjutkan ke materi berikutnya atau meninjau video ini kembali.</p></div></div>
                            </div>
                            <div class="flex items-center justify-between gap-4 text-sm">
                                <span class="font-medium t-ink">Ditonton</span>
                                <span class="tabular-nums t-muted">{{ Number(progress?.coverage_percent ?? 0).toFixed(2) }}%</span>
                            </div>
                            <div id="course-video-progress" class="mt-2 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" aria-label="Cakupan tonton unik" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress?.coverage_percent ?? 0">
                                <div class="h-full rounded-full transition-[width] duration-200" style="background: var(--brand)" :style="{ width: `${Math.min(100, progress?.coverage_percent ?? 0)}%` }" />
                            </div>
                            <p class="mt-2 text-xs leading-5 t-muted">Tonton setidaknya 90% video ini untuk menyelesaikan materi. Progres dihitung dari rentang pemutaran unik yang diterima server.</p>
                            <p v-if="sessionStarting" class="mt-3 text-sm t-muted">Menyiapkan sesi progres…</p>
                            <p v-if="sessionError" class="mt-3 rounded-xl border p-3 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ sessionError }}</p>
                            <p class="sr-only" aria-live="polite">{{ completionAnnouncement }}</p>
                        </div>
                        <p v-else class="text-sm leading-6 t-muted">Video eksternal opsional dapat ditonton, tetapi tidak menghasilkan completion otoritatif.</p>

                    </div>
                </article>
                <article v-else-if="runtime.requested_item?.type === 'quiz'" class="content-experience player-quiz fade-in" data-testid="quiz-experience" :aria-busy="quizBusy">
                    <CourseContentHeader type="quiz" :title="runtime.requested_item.title" :description="quiz.instructions">
                        <template #label>Assessment · {{ quiz.purpose === 'pretest' ? 'Pretest' : quiz.purpose === 'posttest' ? 'Posttest' : quiz.purpose.replaceAll('_', ' ') }}</template>
                        <template #state><BaseBadge :variant="quiz.status === 'passed' || quiz.status === 'baseline_established' ? 'success' : ['needs_attention', 'cooldown'].includes(quiz.status) ? 'warning' : 'neutral'">{{ quizStateLabel }}</BaseBadge></template>
                    </CourseContentHeader>

                    <div class="quiz-workspace space-y-6 p-5 sm:p-8">
                        <div class="grid gap-3 text-sm sm:grid-cols-3">
                            <div class="quiz-stat"><span class="t-ink">{{ quiz.purpose === 'pretest' ? 'Fungsi' : 'Nilai lulus' }}</span><strong class="tabular-nums t-ink">{{ quiz.purpose === 'pretest' ? 'Baseline' : quiz.passing_score }}</strong></div>
                            <div class="quiz-stat"><span class="t-ink">Pertanyaan</span><strong class="tabular-nums t-ink">{{ quiz.question_count }}</strong></div>
                            <div class="quiz-stat"><span class="t-ink">{{ quiz.purpose === 'pretest' ? 'Baseline tersisa' : 'Percobaan tersisa' }}</span><strong class="tabular-nums t-ink">{{ quizResult?.attempts_remaining ?? quiz.attempts_remaining }} / {{ quizResult?.attempt_limit ?? quiz.attempt_limit }}</strong></div>
                        </div>

                        <section v-if="isAwarenessAssessment" class="assessment-summary" aria-label="Ringkasan assessment awareness">
                            <div><span>Pretest</span><strong>{{ formatAssessmentScore(assessment.baseline_pretest_score) }}</strong></div>
                            <div><span>Best Posttest</span><strong>{{ formatAssessmentScore(assessment.best_posttest_score) }}</strong></div>
                            <div><span>Learning Gain</span><strong :class="assessment.learning_gain < 0 ? 'assessment-negative' : ''">{{ formatLearningGain(assessment.learning_gain) }}</strong></div>
                            <div><span>Percobaan Posttest</span><strong>{{ assessment.posttest_attempts_used ?? 0 }} / 3</strong></div>
                        </section>

                        <div v-if="quizError" class="rounded-xl border p-4 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ quizError }}</div>
                        <div v-if="quiz.status === 'needs_attention' && !quizResult" class="rounded-2xl border p-5" style="border-color: var(--warn); background: var(--warn-bg)" role="status" data-testid="quiz-recovery-exhausted">
                            <h3 class="font-display font-semibold t-ink">Assessment memerlukan perhatian</h3>
                            <p class="mt-2 text-sm leading-6 t-muted">{{ previewMode ? 'Batas percobaan sementara telah habis. Reset Preview untuk mengulang simulasi tanpa membuat grant.' : 'Anda telah menggunakan percobaan yang tersedia untuk assessment ini. Progres Anda telah tersimpan.' }}</p>
                        </div>

                        <div v-else-if="quiz.status === 'cooldown' && !quizResult" class="rounded-2xl border p-5" style="border-color: var(--warn); background: var(--warn-bg)" role="status" data-testid="posttest-cooldown">
                            <h3 class="font-display font-semibold t-ink">Posttest sedang dalam masa tunggu</h3>
                            <p class="mt-2 text-sm leading-6 t-muted">Percobaan berikutnya tersedia {{ formatAssessmentTime(quiz.cooldown_until) }}. Nilai dan progres sebelumnya tetap tersimpan.</p>
                        </div>

                        <div v-else-if="attemptRestored && !quizAttempt && !quizResult" class="rounded-2xl border p-5" style="border-color: var(--brand); background: var(--brand-soft)" role="status" data-testid="quiz-attempt-restored">
                            <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color:var(--brand-contrast)">Assessment tersedia</p>
                            <h3 class="font-display mt-1 font-semibold t-ink">Assessment tersedia kembali</h3>
                            <p class="mt-2 text-sm leading-6 t-muted">Anda dapat melanjutkan assessment ini. Progres Course sebelumnya tetap tersimpan.</p>
                        </div>

                        <div v-if="quizAttempt" class="quiz-question-stage space-y-5">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-sm font-semibold t-ink">Pertanyaan {{ currentQuestion + 1 }} dari {{ quizAttempt.questions.length }}</p>
                                <span class="quiz-timer tabular-nums t-ink" aria-label="Waktu tersisa" aria-live="polite">
                                    <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7v5l3 2"/></svg>{{ timerLabel }}
                                </span>
                            </div>
                            <div class="question-progress" role="progressbar" aria-label="Progres pertanyaan" aria-valuemin="1" :aria-valuemax="quizAttempt.questions.length" :aria-valuenow="currentQuestion + 1"><span :style="{ width: `${((currentQuestion + 1) / quizAttempt.questions.length) * 100}%` }" /></div>
                            <fieldset v-if="quizAttempt.questions[currentQuestion]" class="space-y-3">
                                <legend class="font-display text-lg font-semibold leading-7 t-ink">{{ quizAttempt.questions[currentQuestion].question }}</legend>
                                <label v-for="(option, optionIndex) in quizAttempt.questions[currentQuestion].options" :key="optionIndex" class="quiz-option" :class="{ 'quiz-option-selected': answers[quizAttempt.questions[currentQuestion].id] === optionIndex }">
                                    <input v-model="answers[quizAttempt.questions[currentQuestion].id]" type="radio" :name="`question-${quizAttempt.questions[currentQuestion].id}`" :value="optionIndex" class="h-4 w-4" style="accent-color: var(--brand)">
                                    <span class="quiz-option-letter" aria-hidden="true">{{ String.fromCharCode(65 + optionIndex) }}</span><span>{{ option }}</span>
                                </label>
                            </fieldset>
                            <div class="flex flex-wrap justify-between gap-3 border-t b-line pt-5">
                                <button type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="currentQuestion === 0" @click="currentQuestion--">Sebelumnya</button>
                                <button v-if="currentQuestion < quizAttempt.questions.length - 1" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" @click="currentQuestion++">Berikutnya</button>
                                <button v-else type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="submitQuiz">{{ quizBusy ? 'Mengirim jawaban…' : 'Kirim Quiz' }}</button>
                            </div>
                        </div>

                        <div v-else-if="quizResult" class="rounded-2xl border p-5 b-line" aria-live="polite">
                            <h3 class="font-display text-lg font-semibold t-ink">{{ quizResultHeading }}</h3>
                            <p class="mt-2 text-sm t-muted">Nilai Anda <strong class="tabular-nums t-ink">{{ quizResult.score ?? '—' }}</strong>. {{ quizResult.message }}</p>
                            <p v-if="quizResult.cooldown_until" class="mt-2 text-sm font-semibold t-ink">Percobaan berikutnya tersedia {{ formatAssessmentTime(quizResult.cooldown_until) }}.</p>
                            <div class="mt-5 flex flex-wrap gap-3">
                                <button v-if="quizResult.passed && quiz.purpose !== 'pretest'" type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="loadQuizReview()">{{ quizBusy ? 'Membuka review…' : 'Tinjau jawaban' }}</button>
                                <button v-else-if="quiz.purpose !== 'pretest' && quizResult.attempts_remaining > 0 && !quizResult.cooldown_until" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="startQuiz">{{ quizBusy ? 'Menyiapkan percobaan…' : 'Coba lagi' }}</button>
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
                            <button v-if="!['passed', 'baseline_established', 'needs_attention', 'cooldown'].includes(quiz.status) && quiz.attempts_remaining > 0" type="button" class="btn btn-primary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="startQuiz">
                                {{ quizBusy ? 'Menyiapkan percobaan…' : quiz.active_attempt_id ? 'Lanjutkan assessment' : attemptRestored ? 'Lanjutkan assessment' : 'Mulai Quiz' }}
                            </button>
                            <button v-if="quiz.status === 'passed'" type="button" class="btn btn-secondary focus-visible:outline-none focus-visible:ring-2" :disabled="quizBusy" @click="loadQuizReview()">{{ quizBusy ? 'Membuka review…' : 'Tinjau jawaban lulus' }}</button>
                        </div>
                    </div>
                </article>
                <article v-else-if="runtime.requested_item?.type === 'case_study'" class="content-experience player-case-study fade-in" data-testid="case-study-experience" :aria-busy="caseBusy">
                    <CourseContentHeader type="case-study" :title="runtime.requested_item.title" :description="caseStudy.item.instructions">
                        <template #label>Case Study</template>
                        <template #state><BaseBadge :variant="caseStudy.state === 'completed' ? 'completed' : 'neutral'">{{ caseStudy.state === 'completed' ? 'Selesai' : (runtime.requested_item.required ? 'Wajib' : 'Opsional') }}</BaseBadge></template>
                    </CourseContentHeader>

                    <div class="case-workspace space-y-6 p-5 sm:p-8">
                        <div v-if="caseError" class="rounded-xl border p-4 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">
                            <p>{{ caseError }}</p>
                            <button v-if="caseUnknown" type="button" class="btn btn-secondary mt-3" :disabled="caseBusy" @click="reconcileCaseStudy">{{ caseBusy ? 'Memeriksa…' : 'Periksa status terbaru' }}</button>
                        </div>

                        <template v-if="caseStudy.state === 'ready'">
                            <div class="scenario-brief"><p class="text-xs font-bold uppercase tracking-wider">Konteks skenario</p><p class="mt-2 text-sm leading-6 t-ink">Baca setiap situasi, lalu pilih keputusan yang akan Anda ambil. Kualitas respons dan feedback edukatif baru ditampilkan setelah submission berhasil.</p></div>
                            <fieldset v-for="(scene, sceneIndex) in caseStudy.scenes" :key="scene.id" class="case-runtime-scene">
                                <legend class="w-full"><span class="scene-kicker">Skenario {{ sceneIndex + 1 }}</span><span class="mt-2 block font-display text-lg font-semibold leading-7 t-ink">{{ scene.situation }}</span></legend>
                                <p class="mt-4 text-xs font-bold uppercase tracking-wider t-muted">Keputusan Anda</p>
                                <div class="mt-4 space-y-3">
                                    <label v-for="option in scene.options" :key="option.id" class="case-runtime-option" :class="{ 'case-runtime-option-selected': Number(caseDecisions[scene.id]) === Number(option.id) }">
                                        <input v-model="caseDecisions[scene.id]" type="radio" :name="`case-scene-${scene.id}`" :value="option.id" class="h-5 w-5 shrink-0" style="accent-color: var(--brand)">
                                        <span>{{ option.option_text }}</span>
                                    </label>
                                </div>
                            </fieldset>
                            <div class="flex flex-wrap items-center justify-between gap-3 border-t b-line pt-5">
                                <div class="min-w-48 flex-1"><div class="flex items-center justify-between gap-3 text-sm"><span class="t-muted">Progres keputusan</span><strong class="tabular-nums t-ink">{{ Object.keys(caseDecisions).length }} / {{ caseStudy.scenes.length }}</strong></div><div class="case-progress mt-2" role="progressbar" aria-label="Progres keputusan" aria-valuemin="0" :aria-valuemax="caseStudy.scenes.length" :aria-valuenow="Object.keys(caseDecisions).length"><span :style="{ width: `${(Object.keys(caseDecisions).length / caseStudy.scenes.length) * 100}%` }" /></div></div>
                                <button type="button" class="btn btn-primary" :disabled="caseBusy || !caseComplete" @click="submitCaseStudy">{{ caseBusy ? 'Mengirim keputusan…' : 'Kirim keputusan' }}</button>
                            </div>
                        </template>

                        <template v-else>
                            <section class="rounded-2xl border p-5 b-line" aria-live="polite">
                                <p class="text-xs font-semibold uppercase tracking-wide t-muted">Hasil pembelajaran</p>
                                <div class="mt-2 flex flex-wrap items-end justify-between gap-3"><h3 class="font-display text-xl font-semibold t-ink">Review keputusan</h3><p class="text-sm t-muted">Skor pembelajaran <strong class="tabular-nums t-ink">{{ caseStudy.score }}</strong> / 100</p></div>
                                <p class="mt-2 text-sm leading-6 t-muted">Skor ini bersifat edukatif. Case Study selesai setelah semua keputusan berhasil dikirim; tidak ada status lulus atau gagal.</p>
                            </section>
                            <section v-for="(scene, sceneIndex) in caseStudy.scenes" :key="scene.id" class="case-runtime-scene" :aria-labelledby="`case-review-${scene.id}`">
                                <h3 :id="`case-review-${scene.id}`" class="font-display text-lg font-semibold leading-7 t-ink"><span class="mr-2 text-sm t-muted">{{ sceneIndex + 1 }}.</span>{{ scene.situation }}</h3>
                                <div class="mt-4 space-y-3">
                                    <article v-for="option in scene.options" :key="option.id" class="case-review-option" :class="{ 'case-review-selected': option.selected }">
                                        <div class="flex flex-wrap items-center gap-2"><strong class="t-ink">{{ option.option_text }}</strong><BaseBadge v-if="option.selected" variant="brand" size="sm">Pilihan Anda</BaseBadge><BaseBadge v-if="option.best" variant="success" size="sm">Best response</BaseBadge></div>
                                        <p class="mt-2 text-xs font-semibold uppercase tracking-wide t-muted">Kualitas: {{ option.quality === 'best' ? 'Best' : option.quality === 'acceptable' ? 'Acceptable' : 'Poor' }}</p>
                                        <p class="mt-2 text-sm leading-6 t-muted">{{ option.feedback }}</p>
                                    </article>
                                </div>
                            </section>
                        </template>
                    </div>
                </article>
                <div v-else-if="runtime.requested_item" class="card p-8 text-center fade-in">
                    <h1 class="font-display text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h1>
                    <p class="mt-2 text-sm t-muted">Runtime {{ runtime.requested_item.type }} akan tersedia pada fase berikutnya.</p>
                </div>
    </LearningPlayerShell>
        <ConfirmationDialog
            :show="decision !== null"
            :title="decision === 'reset' ? 'Reset progres Preview?' : decision === 'case-study' ? 'Kirim keputusan Case Study?' : 'Kirim jawaban Quiz?'"
            :description="decision === 'reset'
                ? 'Seluruh progres sementara Preview akan dihapus. Course dan data learner tidak akan berubah.'
                : decision === 'case-study'
                    ? 'Keputusan akan dikirim sekali dan tidak dapat diubah setelah submission berhasil. Review edukatif akan terbuka setelah server mengonfirmasi hasil.'
                    : 'Jawaban akan dikirim untuk dinilai dan tidak dapat diubah setelah pengiriman berhasil.'"
            :confirm-label="decision === 'reset' ? 'Reset progres Preview' : decision === 'case-study' ? 'Kirim keputusan' : 'Kirim jawaban Quiz'"
            :processing-label="decision === 'reset' ? 'Mereset…' : decision === 'case-study' ? 'Mengirim keputusan…' : 'Mengirim jawaban…'"
            :processing="decision === 'reset' ? actionBusy : decision === 'case-study' ? caseBusy : quizBusy"
            :destructive="decision === 'reset'"
            @cancel="decision = null"
            @confirm="confirmDecision"
        />
</template>

<style scoped>
.content-experience { margin-inline:auto; overflow:hidden; border:1px solid var(--line); border-radius:1.5rem; background:var(--surface); box-shadow:var(--shadow-sm); }
.content-experience :deep(.content-header) { border-bottom:1px solid var(--line); }
.content-experience :deep(.content-header .content-kicker),.content-experience :deep(.content-header .t-muted){color:var(--ink)}
.player-article { max-width: 52rem; }
.article-reading-surface { padding:clamp(1.5rem,4vw,3rem) clamp(1.25rem,5vw,3.5rem); background:linear-gradient(180deg,var(--surface),color-mix(in srgb,var(--surface) 96%,var(--brand-soft))); }
.article-completion-zone { border-top:1px solid var(--line); padding:1.25rem clamp(1.25rem,5vw,3.5rem) 1.5rem; background:var(--surface-2); }
.article-completion-zone .t-muted{color:var(--ink)}
.completion-confirmation { display:flex;align-items:flex-start;gap:.75rem;color:var(--ok); }
.player-video { max-width:72rem; background:color-mix(in srgb,var(--surface) 94%,var(--ink)); }
.video-stage { position:relative; margin-inline:clamp(.75rem,2vw,1.5rem); overflow:hidden; border:1px solid color-mix(in srgb,var(--line) 35%,transparent); border-radius:1.15rem; background:#05070b; box-shadow:0 1.25rem 3rem color-mix(in srgb,var(--ink) 20%,transparent); }
.video-support-panel { margin:1rem clamp(.75rem,2vw,1.5rem) 1.5rem; border:1px solid var(--line); border-radius:1.15rem; background:var(--surface); }
.video-state-overlay { position: absolute; inset: auto 1rem 1rem; display: flex; min-height: 44px; align-items: center; gap: .65rem; border: 1px solid var(--line); border-radius: .85rem; padding: .7rem .9rem; background: var(--surface); color: var(--ink); box-shadow: var(--shadow-sm); pointer-events: none; }
.video-rate-select { border-color: var(--line); transition: border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.video-rate-select:hover:not(:disabled) { border-color: var(--brand); }
.video-rate-select:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.video-rate-select:active:not(:disabled) { transform: scale(.99); }
.video-rate-select:disabled { cursor: not-allowed; opacity: .6; }
.player-quiz { max-width:58rem; }
.quiz-workspace { background:linear-gradient(180deg,var(--surface),color-mix(in srgb,var(--surface-2) 55%,var(--surface))); }
.quiz-stat { display: flex; min-height:4.65rem; flex-direction:column; align-items:flex-start; justify-content:center; gap:.25rem; border: 1px solid var(--line); border-radius: 1rem; padding: .8rem 1rem; background: var(--surface-2); }
.quiz-stat span { color:var(--ink);font-size:.68rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase; }.quiz-stat strong{font-size:1.05rem}
.assessment-summary { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.75rem;border:1px solid var(--line);border-radius:1rem;padding:1rem;background:var(--surface); }
.assessment-summary div { display:flex;min-width:0;flex-direction:column;gap:.25rem; }
.assessment-summary span { color:var(--ink);font-size:.68rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase; }
.assessment-summary strong { color:var(--ink);font-variant-numeric:tabular-nums;font-size:1.05rem; }
.assessment-summary .assessment-negative { color:var(--danger); }
.quiz-question-stage { border-top:1px solid var(--line);padding-top:1.5rem; }
.quiz-timer { display:inline-flex;min-height:2.25rem;align-items:center;gap:.45rem;border:1px solid var(--line);border-radius:999px;padding:.35rem .75rem;font-size:.875rem;font-weight:700;background:var(--surface); }
.question-progress,.case-progress { height:.35rem;overflow:hidden;border-radius:999px;background:var(--surface-2); }.question-progress span,.case-progress span{display:block;height:100%;border-radius:inherit;background:var(--brand);transition:width 180ms ease}
.quiz-option { display: flex; min-height: 52px; cursor: pointer; align-items: center; gap: .75rem; border: 1px solid var(--line); border-radius: 1rem; padding: .8rem 1rem; color: var(--ink); background:var(--surface); transition: border-color 160ms ease, transform 160ms ease, box-shadow 160ms ease; }
.quiz-option:hover { border-color: var(--brand); background: var(--brand-soft); }
.quiz-option-selected { border-color:var(--brand);background:var(--brand-soft);box-shadow:inset 3px 0 0 var(--brand); }
.quiz-option-letter { display:grid;width:1.8rem;height:1.8rem;flex:none;place-items:center;border:1px solid var(--line);border-radius:.55rem;color:var(--muted);font-size:.75rem;font-weight:800;background:var(--surface-2); }.quiz-option-selected .quiz-option-letter{border-color:var(--brand);color:var(--brand);background:var(--surface)}
.quiz-option:active { transform: scale(.995); }
.quiz-option:focus-within { outline: 2px solid var(--brand); outline-offset: 2px; }
.player-case-study { max-width:62rem; }
.case-workspace { background:color-mix(in srgb,var(--warn-bg) 20%,var(--surface)); }
.scenario-brief { border-inline-start:4px solid var(--warn);border-radius:0 1rem 1rem 0;padding:1rem 1.1rem;background:var(--warn-bg); }.scenario-brief>p:first-child{color:var(--warn)}
.case-runtime-scene { border: 1px solid var(--line); border-radius: 1.25rem; padding: 1rem; background: var(--surface); box-shadow:var(--shadow-sm); }
.scene-kicker { display:inline-flex;border-radius:999px;padding:.3rem .65rem;color:var(--warn);background:var(--warn-bg);font-size:.7rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase; }
.case-runtime-option { display: flex; min-height: 52px; cursor: pointer; align-items: center; gap: .75rem; border: 1px solid var(--line); border-radius: 1rem; padding: .85rem 1rem; color: var(--ink); background: var(--surface-2); transition: border-color 160ms ease, background-color 160ms ease, transform 160ms ease, box-shadow 160ms ease; }
.case-runtime-option:hover { border-color: var(--brand); background: var(--brand-soft); }
.case-runtime-option-selected { border-color:var(--brand);background:var(--brand-soft);box-shadow:inset 3px 0 0 var(--brand); }
.case-runtime-option:active { transform: scale(.995); }
.case-runtime-option:focus-within { outline: 2px solid var(--brand); outline-offset: 2px; }
.case-review-option { border: 1px solid var(--line); border-radius: 1rem; padding: 1rem; background: var(--surface-2); }
.case-review-option .t-muted { color:var(--ink); }
.case-review-selected { border-color: var(--brand); background: var(--brand-soft); }
@media (min-width: 640px) { .case-runtime-scene { padding: 1.5rem; }.assessment-summary{grid-template-columns:repeat(4,minmax(0,1fr));} }
@media (max-width: 480px) { .content-experience{border-radius:1.15rem}.video-stage,.video-support-panel{margin-inline:.5rem}.video-support-panel{margin-bottom:.75rem}.quiz-option,.case-runtime-option{padding:.85rem}.quiz-option input{width:1.15rem;height:1.15rem} }
@media (prefers-reduced-motion: reduce) { .video-stage *, .video-rate-select, .case-runtime-option, .quiz-option, .question-progress span, .case-progress span { transition: none !important; } }
</style>
