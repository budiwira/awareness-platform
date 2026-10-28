<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

const props = defineProps({
    runtime: { type: Object, required: true },
    runtimeStatus: { type: String, required: true },
    previewMode: { type: Boolean, default: false },
    actionBusy: { type: Boolean, default: false },
});

const emit = defineEmits(['open-item']);

const status = computed(() => {
    if (props.runtime.required_complete || props.runtimeStatus === 'completed') return { label: 'Course selesai', variant: 'completed' };
    if (props.runtimeStatus === 'needs_attention') return { label: 'Tindakan diperlukan', variant: 'warning' };
    if (props.runtimeStatus === 'assigned') return { label: 'Siap dimulai', variant: 'draft' };
    return { label: 'Sedang dipelajari', variant: 'active' };
});
const actionLabel = computed(() => {
    if (props.previewMode) return 'Lanjutkan Preview';
    if (props.runtime.recovery?.kind === 'attempt_restored') return 'Lanjutkan assessment';
    if (props.runtime.assignment?.status === 'assigned') return 'Mulai Course';
    return 'Lanjutkan belajar';
});
const itemTypeLabel = type => ({ article: 'Artikel', video: 'Video', quiz: 'Quiz', case_study: 'Studi Kasus' }[type] ?? type);
const itemStateLabel = item => item.completed
    ? 'Selesai'
    : item.locked
        ? 'Terkunci'
        : item.current
            ? 'Berikutnya'
            : 'Tersedia';
const formatDate = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value))
    : '-';
</script>

<template>
    <div class="course-detail fade-in" data-testid="course-detail">
        <Link v-if="!previewMode" :href="route('user.courses.index')" class="course-detail__back">
            <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
            Kembali ke Pembelajaran Saya
        </Link>

        <section class="course-detail__hero" aria-labelledby="course-detail-title">
            <div class="course-detail__identity">
                <div class="flex flex-wrap items-center gap-3">
                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Course v{{ runtime.course.version_number }}</p>
                    <BaseBadge :variant="status.variant">{{ status.label }}</BaseBadge>
                </div>
                <h1 id="course-detail-title" class="font-display mt-4 text-3xl font-bold leading-tight t-ink sm:text-4xl">{{ runtime.course.title }}</h1>
                <p v-if="runtime.course.description" class="mt-4 max-w-3xl text-sm leading-6 t-muted sm:text-base">{{ runtime.course.description }}</p>
                <p v-if="!previewMode" class="mt-4 text-xs t-muted">Ditugaskan {{ formatDate(runtime.assignment.assigned_at) }}</p>
                <button
                    v-if="previewMode && runtime.continue_learning"
                    type="button"
                    class="btn btn-primary mt-6 min-h-11"
                    :disabled="actionBusy"
                    @click="emit('open-item', runtime.continue_learning.item_id)"
                >
                    {{ actionBusy ? 'Membuka materi...' : actionLabel }}
                </button>
                <Link
                    v-else-if="runtime.continue_learning && runtimeStatus !== 'needs_attention' && runtime.recovery?.kind !== 'attempt_restored'"
                    :href="route('user.courses.items.show', [runtime.assignment.id, runtime.continue_learning.item_id])"
                    class="btn btn-primary mt-6 min-h-11"
                >
                    {{ actionLabel }}
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                </Link>
                <Link
                    v-if="!previewMode && runtime.certificate_available"
                    :href="route('user.courses.certificate', runtime.assignment.id)"
                    class="btn btn-secondary mt-3 min-h-11"
                >Lihat sertifikat</Link>
            </div>

            <div class="course-detail__progress">
                <div class="course-detail__progress-ring" :style="{ '--course-progress': `${runtime.progress.percentage * 3.6}deg` }" aria-hidden="true">
                    <span>{{ runtime.progress.percentage }}%</span>
                </div>
                <ProgressBar class="mt-5 w-full" :value="runtime.progress.percentage" :label="`Progres ${runtime.course.title}`" />
                <p class="mt-2 text-center text-xs leading-5 t-muted">
                    {{ runtime.progress.required_completed }} dari {{ runtime.progress.required_total }} materi wajib selesai
                    <span v-if="runtime.progress.optional_total"> Â· {{ runtime.progress.optional_completed }}/{{ runtime.progress.optional_total }} opsional</span>
                </p>
            </div>
        </section>

        <section
            v-if="!previewMode && runtime.recovery"
            class="course-detail__recovery"
            :class="{ 'course-detail__recovery--complete': runtime.recovery.state === 'completed' || runtime.recovery.state === 'additional_learning_completed' }"
            role="status"
            aria-labelledby="course-recovery-title"
            data-testid="course-recovery-panel"
        >
            <div class="course-detail__attention-icon" aria-hidden="true">
                <svg v-if="runtime.recovery.state === 'completed' || runtime.recovery.state === 'additional_learning_completed'" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" /></svg>
                <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.6 17a2 2 0 0 0 1.73 3h15.34a2 2 0 0 0 1.73-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-xs font-bold uppercase tracking-[0.14em]" :style="{ color: runtime.recovery.state === 'completed' || runtime.recovery.state === 'additional_learning_completed' ? 'var(--ok)' : 'var(--warn)' }">
                    {{ runtime.recovery.kind === 'additional_learning' ? 'Additional Learning' : runtime.recovery.kind === 'attempt_restored' ? 'Assessment tersedia' : 'Perlu perhatian' }}
                </p>
                <h2 id="course-recovery-title" class="font-display mt-1 text-lg font-semibold t-ink">{{ runtime.recovery.title }}</h2>
                <p class="mt-1 text-sm leading-6 t-muted">{{ runtime.recovery.message }}</p>
                <p v-if="runtime.recovery.context" class="mt-2 text-sm font-semibold t-ink">{{ runtime.recovery.context }}</p>
                <Link v-if="runtime.recovery.action_url" :href="runtime.recovery.action_url" class="btn btn-primary mt-4 min-h-11">
                    {{ runtime.recovery.action_label }}
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                </Link>
            </div>
        </section>

        <section v-if="runtime.required_complete" class="course-detail__complete" aria-labelledby="course-complete-title">
            <div class="course-detail__complete-icon" aria-hidden="true">
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
            </div>
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color:var(--brand-contrast)">Course selesai</p>
                <h2 id="course-complete-title" class="font-display mt-1 text-xl font-bold t-ink">Selamat, {{ runtime.learner_name }}</h2>
                <p v-if="previewMode" class="mt-2 text-sm leading-6 t-muted">Seluruh materi wajib selesai dalam simulasi ini. Tidak ada assignment, audit lifecycle, atau sertifikat yang dibuat.</p>
                <p v-else class="mt-2 text-sm leading-6 t-muted">Penyelesaian Course ini tersimpan sebagai bukti historis. Anda tetap dapat meninjau materi yang diizinkan.</p>
            </div>
        </section>

        <div class="course-detail__grid">
            <section class="course-detail__curriculum" aria-labelledby="course-curriculum-title">
                <div class="course-detail__section-heading">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color: var(--brand-contrast)">Kurikulum</p>
                        <h2 id="course-curriculum-title" class="font-display mt-2 text-2xl font-bold t-ink">Isi Course</h2>
                    </div>
                    <p class="text-sm t-muted">{{ runtime.modules.length }} modul Â· {{ runtime.modules.reduce((total, module) => total + module.items.length, 0) }} materi</p>
                </div>

                <ol class="mt-6 space-y-5">
                    <li v-for="module in runtime.modules" :key="module.id" class="course-module">
                        <div class="flex items-start gap-3">
                            <span class="course-module__number" aria-hidden="true">{{ module.position }}</span>
                            <div>
                                <h3 class="font-display font-semibold t-ink">{{ module.title }}</h3>
                                <p v-if="module.description" class="mt-1 text-sm leading-5 t-muted">{{ module.description }}</p>
                            </div>
                        </div>
                        <ol class="mt-4 space-y-2">
                            <li v-for="item in module.items" :key="item.id">
                                <button
                                    v-if="previewMode && item.accessible"
                                    type="button"
                                    class="course-curriculum-item w-full text-left"
                                    :aria-label="`${item.title}, ${itemStateLabel(item)}`"
                                    :disabled="actionBusy"
                                    @click="emit('open-item', item.id)"
                                >
                                    <span class="course-curriculum-item__icon" :data-state="item.completed ? 'completed' : item.current ? 'current' : 'available'" aria-hidden="true">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="item.completed ? 'M5 13l4 4L19 7' : 'M9 5l7 7-7 7'" /></svg>
                                    </span>
                                    <span class="min-w-0 flex-1"><strong class="block truncate t-ink">{{ item.title }}</strong><small class="mt-1 block t-muted">{{ itemTypeLabel(item.type) }} Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                                    <span class="course-curriculum-item__state">{{ itemStateLabel(item) }}</span>
                                </button>
                                <Link
                                    v-else-if="item.accessible"
                                    :href="route('user.courses.items.show', [runtime.assignment.id, item.id])"
                                    class="course-curriculum-item"
                                    :aria-label="`${item.title}, ${itemStateLabel(item)}`"
                                >
                                    <span class="course-curriculum-item__icon" :data-state="item.completed ? 'completed' : item.current ? 'current' : 'available'" aria-hidden="true">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="item.completed ? 'M5 13l4 4L19 7' : 'M9 5l7 7-7 7'" /></svg>
                                    </span>
                                    <span class="min-w-0 flex-1"><strong class="block truncate t-ink">{{ item.title }}</strong><small class="mt-1 block t-muted">{{ itemTypeLabel(item.type) }} Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                                    <span class="course-curriculum-item__state">{{ itemStateLabel(item) }}</span>
                                </Link>
                                <div v-else class="course-curriculum-item course-curriculum-item--locked" aria-disabled="true">
                                    <span class="course-curriculum-item__icon" data-state="locked" aria-hidden="true">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 11V7a4 4 0 1 1 8 0v4m-9 0h10v9H7z" /></svg>
                                    </span>
                                    <span class="min-w-0 flex-1"><strong class="block truncate t-ink">{{ item.title }}</strong><small class="mt-1 block t-muted">{{ itemTypeLabel(item.type) }} Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                                    <span class="course-curriculum-item__state">Terkunci</span>
                                </div>
                            </li>
                        </ol>
                    </li>
                </ol>
            </section>

            <aside class="course-detail__about" aria-labelledby="course-about-title">
                <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color: var(--brand-contrast)">Tentang Course</p>
                <h2 id="course-about-title" class="font-display mt-2 text-xl font-bold t-ink">Tujuan pembelajaran</h2>
                <ul v-if="runtime.course.learning_objectives?.length" class="mt-5 space-y-4">
                    <li v-for="objective in runtime.course.learning_objectives" :key="objective" class="flex gap-3 text-sm leading-6 t-muted">
                        <svg class="mt-1 h-4 w-4 shrink-0" style="color: var(--brand)" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                        <span>{{ objective }}</span>
                    </li>
                </ul>
                <p v-else class="mt-4 text-sm leading-6 t-muted">Ikuti materi sesuai urutan untuk menyelesaikan Course ini.</p>
            </aside>
        </div>
    </div>
</template>

<style scoped>
.course-detail { display:flex; flex-direction:column; gap:1.5rem; }
.course-detail__back { display:inline-flex; min-height:44px; width:max-content; align-items:center; gap:.5rem; border-radius:.75rem; padding:.55rem .75rem; color:var(--muted); font-size:.875rem; font-weight:700; transition:background-color 160ms ease,color 160ms ease,transform 160ms ease; }
.course-detail__back:hover { background:var(--surface-2); color:var(--ink); }
.course-detail__back:active { transform:translateY(1px); }
.course-detail__back:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.course-detail__hero { display:grid; gap:2rem; border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.5rem,4vw,2.75rem); background:linear-gradient(135deg,var(--surface) 55%,var(--brand-soft)); box-shadow:var(--shadow-sm); }
.course-detail__progress { display:flex; flex-direction:column; align-items:center; justify-content:center; }
.course-detail__progress-ring { display:grid; width:8.5rem; aspect-ratio:1; place-items:center; border-radius:999px; background:conic-gradient(var(--brand) var(--course-progress),var(--surface-2) 0); position:relative; }
.course-detail__progress-ring::after { content:""; position:absolute; inset:.65rem; border-radius:inherit; background:var(--surface); }
.course-detail__progress-ring span { position:relative; z-index:1; color:var(--ink); font-family:var(--font-display,"Inter",sans-serif); font-size:1.75rem; font-weight:800; }
.course-detail__recovery { display:flex; gap:1rem; border:1px solid var(--warn); border-radius:1.25rem; padding:1rem 1.125rem; background:var(--warn-bg); }
.course-detail__recovery--complete { border-color:var(--ok); background:var(--ok-bg); }
.course-detail__recovery--complete .course-detail__attention-icon { color:var(--ok); }
.course-detail__attention-icon { display:grid; width:2.5rem; height:2.5rem; flex:0 0 auto; place-items:center; border-radius:.75rem; color:var(--warn); background:var(--surface); }
.course-detail__complete { display:flex; gap:1rem; border:1px solid var(--ok); border-radius:1.25rem; padding:1rem 1.125rem; background:var(--ok-bg); }
.course-detail__complete-icon { display:grid; width:2.75rem; height:2.75rem; flex:0 0 auto; place-items:center; border-radius:.85rem; color:var(--ok); background:var(--surface); }
.course-detail__grid { display:grid; gap:1.5rem; }
.course-detail__curriculum,.course-detail__about { border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.25rem,3vw,2rem); background:var(--surface); box-shadow:var(--shadow-sm); }
.course-detail__section-heading { display:flex; flex-wrap:wrap; align-items:end; justify-content:space-between; gap:1rem; border-bottom:1px solid var(--line); padding-bottom:1.25rem; }
.course-module { border:1px solid var(--line); border-radius:1.125rem; padding:1rem; }
.course-module__number { display:grid; width:2.25rem; height:2.25rem; flex:0 0 auto; place-items:center; border-radius:.75rem; background:var(--brand-soft); color:var(--brand-contrast); font-weight:800; }
.course-curriculum-item { display:flex; min-height:56px; width:100%; align-items:center; gap:.75rem; border:1px solid transparent; border-radius:.9rem; padding:.7rem .75rem; color:var(--muted); transition:background-color 160ms ease,border-color 160ms ease,transform 160ms ease; }
.course-curriculum-item:hover:not(.course-curriculum-item--locked) { border-color:var(--brand); background:var(--brand-soft); }
.course-curriculum-item:active:not(.course-curriculum-item--locked) { transform:translateY(1px); }
.course-curriculum-item:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.course-curriculum-item--locked { cursor:not-allowed; opacity:.68; background:var(--surface-2); }
.course-curriculum-item__icon { display:grid; width:2rem; height:2rem; flex:0 0 auto; place-items:center; border-radius:.65rem; background:var(--surface-2); color:var(--muted); }
.course-curriculum-item__icon[data-state="completed"] { color:var(--ok); background:var(--ok-bg); }
.course-curriculum-item__icon[data-state="current"] { color:var(--brand-contrast); background:var(--brand-soft); }
.course-curriculum-item__state { flex:0 0 auto; border:1px solid var(--line); border-radius:999px; padding:.25rem .55rem; color:var(--ink); font-size:.6875rem; font-weight:700; }
@media (min-width:768px) { .course-detail__hero { grid-template-columns:minmax(0,1fr) 17rem; align-items:center; } }
@media (min-width:1024px) { .course-detail__grid { grid-template-columns:minmax(0,1fr) 22rem; align-items:start; } .course-detail__about { position:sticky; top:5.5rem; } }
@media (max-width:639px) { .course-detail__hero { border-radius:1.25rem; } .course-detail__progress-ring { width:7rem; } .course-curriculum-item { align-items:flex-start; } .course-curriculum-item__state { display:none; } }
@media (prefers-reduced-motion:reduce) { .course-detail__back,.course-curriculum-item { transition:none; } }
</style>

