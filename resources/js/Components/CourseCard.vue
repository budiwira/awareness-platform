<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

const props = defineProps({
    assignment: { type: Object, required: true },
    mode: { type: String, required: true },
});

const paused = computed(() => props.mode === 'active' && !props.assignment.runtime_available);
const attention = computed(() => props.assignment.status === 'needs_attention');
const canOpenCourse = computed(() => props.assignment.runtime_available && (props.mode === 'completed' || !paused.value));
const status = computed(() => {
    if (props.mode === 'completed') return { label: 'Selesai', variant: 'completed' };
    if (paused.value) return { label: 'Dijeda', variant: 'paused' };
    if (attention.value) return { label: 'Perlu perhatian', variant: 'warning' };
    if (props.assignment.status === 'in_progress') return { label: 'Sedang dipelajari', variant: 'active' };
    return { label: 'Siap dimulai', variant: 'draft' };
});
const actionLabel = computed(() => {
    if (props.mode === 'completed') return 'Tinjau Course';
    if (attention.value) return 'Lihat tindakan diperlukan';
    return props.assignment.status === 'in_progress' ? 'Lanjutkan belajar' : 'Mulai belajar';
});
const actionRoute = computed(() => props.mode === 'completed' || attention.value
    ? route('user.courses.show', props.assignment.id)
    : route('user.courses.continue', props.assignment.id));
const formatDate = value => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '-';
</script>

<template>
    <article class="course-card" :data-state="paused ? 'paused' : assignment.status">
        <div class="course-artwork" :data-variant="assignment.artwork_variant" aria-hidden="true">
            <span class="course-artwork__ring course-artwork__ring--one" />
            <span class="course-artwork__ring course-artwork__ring--two" />
            <svg class="course-artwork__mark" viewBox="0 0 48 48" fill="none">
                <path d="M24 5 39 11v11c0 10-6.3 17.2-15 21-8.7-3.8-15-11-15-21V11L24 5Z" stroke="currentColor" stroke-width="2.4" />
                <path d="m17 24 4.5 4.5L31.5 18" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span class="course-artwork__label">Course v{{ assignment.version_number ?? '-' }}</span>
        </div>

        <div class="flex flex-1 flex-col p-5">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p v-if="assignment.topic" class="text-xs font-bold uppercase tracking-[0.12em]" style="color: var(--brand-contrast)">{{ assignment.topic }}</p>
                    <p v-else class="text-xs font-bold uppercase tracking-[0.12em] t-muted">Course v{{ assignment.version_number ?? '-' }}</p>
                    <h3 class="font-display mt-2 text-lg font-bold leading-snug t-ink">{{ assignment.title }}</h3>
                </div>
                <BaseBadge :variant="status.variant">{{ status.label }}</BaseBadge>
            </div>

            <div v-if="assignment.contexts.length" class="mt-3 flex flex-wrap gap-2" aria-label="Konteks penugasan">
                <span v-for="context in assignment.contexts" :key="`${context.type}-${context.label}`" class="context-chip">
                    {{ context.type }}: {{ context.label }}
                </span>
            </div>

            <p class="mt-4 text-sm t-muted">
                {{ mode === 'completed' ? `Diselesaikan ${formatDate(assignment.completed_at)}` : `Ditugaskan ${formatDate(assignment.assigned_at)}` }}
            </p>

            <template v-if="mode === 'active'">
                <div v-if="!paused || assignment.progress.required_total > 0" class="mt-5">
                    <ProgressBar :value="assignment.progress.percentage" :label="`Progres ${assignment.title}`" :quiet="paused" />
                    <p class="mt-2 text-xs leading-5 t-muted">
                        {{ assignment.progress.required_completed }} dari {{ assignment.progress.required_total }} materi wajib selesai
                        <span v-if="assignment.progress.optional_total"> Â· {{ assignment.progress.optional_completed }}/{{ assignment.progress.optional_total }} opsional</span>
                    </p>
                </div>

                <div v-if="attention" class="attention-note mt-4" role="status">
                    Course memerlukan tindakan sebelum dapat dilanjutkan. Progres Anda tetap tersimpan.
                </div>
                <div v-else-if="paused" class="paused-note mt-4" role="status">
                    Akses belajar sedang dijeda. Progres Anda tetap tersimpan.
                    <span v-if="assignment.saved_progress"> {{ assignment.saved_progress.completed_items }} materi selesai dan tersimpan.</span>
                </div>
            </template>

            <div class="mt-auto pt-5">
                <p v-if="mode === 'completed' && !assignment.runtime_available" class="paused-note mb-3" role="status">Tinjauan Course sedang dijeda. Catatan penyelesaian Anda tetap tersimpan.</p>
                <Link v-if="canOpenCourse" :href="actionRoute" class="course-action btn w-full justify-center" :class="mode === 'completed' ? 'btn-secondary' : 'btn-primary'">
                    {{ actionLabel }}
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                </Link>
                <Link v-if="mode === 'completed' && assignment.certificate_available" :href="route('user.courses.certificate', assignment.id)" class="certificate-action mt-2 inline-flex min-h-[44px] w-full items-center justify-center rounded-xl px-4 py-2 text-sm font-bold">
                    Lihat sertifikat
                </Link>
            </div>
        </div>
    </article>
</template>

<style scoped>
.course-card { display: flex; min-width: 0; flex-direction: column; overflow: hidden; border: 1px solid var(--line); border-radius: 1.25rem; background: var(--surface); box-shadow: var(--shadow-sm); transition: border-color 170ms ease, box-shadow 170ms ease, transform 170ms ease; }
.course-card:hover { border-color: var(--brand); box-shadow: var(--shadow-md); transform: translateY(-2px); }
.course-card:focus-within { border-color: var(--brand); box-shadow: var(--glow); }
.course-card:active { transform: translateY(0); }
.course-card[data-state="completed"], .course-card[data-state="paused"] { box-shadow: none; }
.course-artwork { --art-a: var(--brand-strong); --art-b: var(--brand); position: relative; aspect-ratio: 16 / 9; min-height: 9rem; overflow: hidden; background: linear-gradient(135deg, var(--art-a), var(--art-b)); color: var(--on-hero); }
.course-artwork[data-variant="1"] { --art-a: var(--brand); --art-b: var(--status-active-fg); }
.course-artwork[data-variant="2"] { --art-a: var(--brand-strong); --art-b: var(--status-ready-fg); }
.course-artwork[data-variant="3"] { --art-a: var(--status-active-fg); --art-b: var(--brand-strong); }
.course-artwork[data-variant="4"] { --art-a: var(--brand-mid); --art-b: var(--brand-strong); }
.course-artwork[data-variant="5"] { --art-a: var(--status-ready-fg); --art-b: var(--brand); }
.course-artwork__ring { position: absolute; border: 1px solid var(--hero-overlay-3); border-radius: 999px; }
.course-artwork__ring--one { right: -2rem; top: -3.5rem; width: 12rem; height: 12rem; }
.course-artwork__ring--two { left: -3rem; bottom: -6rem; width: 14rem; height: 14rem; }
.course-artwork__mark { position: absolute; left: 1.25rem; top: 1.25rem; width: 3rem; height: 3rem; }
.course-artwork__label { position: absolute; right: 1rem; bottom: 1rem; border: 1px solid var(--hero-overlay-3); border-radius: 999px; padding: .3rem .65rem; background: var(--hero-overlay-1); font-size: .75rem; font-weight: 800; letter-spacing: .06em; }
.context-chip { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border: 1px solid var(--line); border-radius: 999px; padding: .2rem .55rem; background: var(--surface-2); color: var(--ink); font-size: .6875rem; font-weight: 700; }
.attention-note, .paused-note { border-radius: .875rem; padding: .75rem .875rem; font-size: .8125rem; line-height: 1.4; }
.attention-note { border: 1px solid var(--warn); background: var(--warn-bg); color: var(--ink); }
.paused-note { border: 1px solid var(--status-paused-fg); background: var(--status-paused-bg); color: var(--ink); }
.course-action { min-height: 44px; gap: .5rem; transition: background-color 160ms ease, border-color 160ms ease, transform 160ms ease, box-shadow 160ms ease; }
.course-action:active, .certificate-action:active { transform: translateY(1px); }
.course-action:focus-visible, .certificate-action:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.certificate-action { border: 1px solid var(--line); color: var(--brand-contrast); transition: background-color 160ms ease, border-color 160ms ease, transform 160ms ease; }
.certificate-action:hover { border-color: var(--brand); background: var(--brand-soft); }
@media (prefers-reduced-motion: reduce) { .course-card, .course-action, .certificate-action { transition: none; } .course-card:hover { transform: none; } }
</style>

