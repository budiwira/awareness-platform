<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseBadge } from '@/Components';

const props = defineProps({ runtime: { type: Object, required: true } });
const form = useForm({});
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
const orderedItems = computed(() => props.runtime.modules.flatMap((module) => module.items));
const currentIndex = computed(() => orderedItems.value.findIndex((item) => item.id === props.runtime.requested_item?.id));
const previousItem = computed(() => orderedItems.value.slice(0, currentIndex.value).reverse().find((item) => item.accessible) ?? null);
const nextItem = computed(() => orderedItems.value.slice(currentIndex.value + 1).find((item) => item.accessible) ?? null);

let sequence = 0;
let lastPosition = 0;
let sessionStartedAt = 0;
let heartbeatTimer = null;
let sessionPromise = null;
let eventQueue = Promise.resolve();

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

onMounted(() => document.addEventListener('visibilitychange', handleVisibility));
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
});
onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibility);
    stopHeartbeat();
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
                <BaseBadge :variant="runtime.required_complete ? 'success' : 'info'">{{ runtime.required_complete ? 'Materi wajib selesai' : 'Sedang dipelajari' }}</BaseBadge>
            </div>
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
                    <div class="prose prose-slate mt-7 max-w-none dark:prose-invert" v-html="runtime.requested_item.content_html" />
                    <form v-if="!runtime.requested_item.completed && runtime.assignment.status !== 'completed'" class="mt-8 border-t b-line pt-6" @submit.prevent="completeArticle">
                        <button class="btn btn-primary w-full justify-center transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 sm:w-auto" type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Menyimpan progres…' : 'Tandai Article selesai' }}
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
                                <span class="font-medium t-ink">Cakupan tonton unik</span>
                                <span class="tabular-nums t-muted">{{ Number(progress?.coverage_percent ?? 0).toFixed(2) }}%</span>
                            </div>
                            <div class="mt-2 h-2 overflow-hidden rounded-full" style="background: var(--surface-2)" role="progressbar" aria-label="Cakupan tonton unik" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress?.coverage_percent ?? 0">
                                <div class="h-full rounded-full transition-[width] duration-200" style="background: var(--brand)" :style="{ width: `${Math.min(100, progress?.coverage_percent ?? 0)}%` }" />
                            </div>
                            <p class="mt-2 text-xs leading-5 t-muted">Video selesai setelah server menerima sedikitnya 90% rentang pemutaran unik. Data ini tidak membuktikan perhatian penonton.</p>
                            <p v-if="sessionStarting" class="mt-3 text-sm t-muted">Menyiapkan sesi progres…</p>
                            <p v-if="sessionError" class="mt-3 rounded-xl border p-3 text-sm" style="border-color: var(--danger); color: var(--danger)" role="alert">{{ sessionError }}</p>
                        </div>
                        <p v-else class="text-sm leading-6 t-muted">Video eksternal opsional dapat ditonton, tetapi tidak menghasilkan completion otoritatif.</p>

                        <div class="flex flex-wrap items-center justify-between gap-3 border-t b-line pt-5">
                            <Link v-if="previousItem" :href="route('user.courses.items.show', [runtime.assignment.id, previousItem.id])" class="btn btn-secondary transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2">Materi sebelumnya</Link>
                            <span v-else />
                            <Link v-if="nextItem" :href="route('user.courses.items.show', [runtime.assignment.id, nextItem.id])" class="btn btn-primary transition duration-150 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2">Materi berikutnya</Link>
                        </div>
                    </div>
                </article>
                <div v-else-if="runtime.requested_item" class="card p-8 text-center fade-in">
                    <h2 class="font-display text-xl font-semibold t-ink">{{ runtime.requested_item.title }}</h2>
                    <p class="mt-2 text-sm t-muted">Runtime {{ runtime.requested_item.type }} akan tersedia pada fase berikutnya.</p>
                </div>
                <div v-else class="card p-8 fade-in">
                    <h2 class="font-display text-xl font-semibold t-ink">Pilih materi untuk mulai belajar</h2>
                    <p class="mt-2 text-sm t-muted">Gunakan navigasi Course atau tombol Lanjutkan untuk membuka item berikutnya.</p>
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
@media (prefers-reduced-motion: reduce) { .course-item-link, .video-stage * { transition: none !important; } }
</style>
