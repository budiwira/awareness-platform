<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

defineProps({ program: { type: Object, required: true }, error: { type: String, default: null } });

const loading = ref(false);
const stopStart = router.on('start', () => { loading.value = true; });
const stopFinish = router.on('finish', () => { loading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const programLabels = { scheduled: 'Akan datang', active: 'Aktif', completed: 'Ditutup' };
const programVariants = { scheduled: 'neutral', active: 'active', completed: 'completed' };
const courseVariants = { upcoming: 'neutral', current: 'active', completed: 'completed', needs_attention: 'warning', blocked: 'warning' };
const formatDate = value => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : 'Belum diatur';
</script>

<template>
    <Head :title="program.name" />
    <AppLayout title="Program Saya">
        <main class="program-detail fade-in">
            <Link :href="route('user.programs.index')" class="back-link">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m12.5 15-5-5 5-5" /></svg>
                Kembali ke Program Saya
            </Link>

            <header class="program-hero mt-4">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <BaseBadge :variant="programVariants[program.status] || 'neutral'">{{ programLabels[program.status] || program.status }}</BaseBadge>
                        <BaseBadge v-if="program.is_overdue" variant="warning">Melewati jatuh tempo</BaseBadge>
                        <BaseBadge v-if="program.learning_complete" variant="completed">Pembelajaran selesai</BaseBadge>
                    </div>
                    <p class="mt-5 text-xs font-bold uppercase tracking-[0.16em] t-muted">Program organisasi</p>
                    <h1 class="font-display mt-2 text-3xl font-bold t-ink">{{ program.name }}</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 t-muted">{{ program.description || 'Kampanye pembelajaran yang disiapkan oleh organisasi Anda.' }}</p>
                </div>
                <Link v-if="program.continue_action" :href="program.continue_action.url" class="btn btn-primary justify-center">{{ program.continue_action.label }}</Link>
            </header>

            <div v-if="loading" class="skeleton-panel mt-6" aria-label="Memuat detail Program" aria-live="polite">
                <div class="skeleton h-5 w-1/3" /><div class="skeleton mt-4 h-2 w-full" /><div class="skeleton mt-7 h-24 w-full" />
            </div>

            <BaseAlert v-else-if="error" class="mt-6" variant="danger" title="Detail Program belum dapat dimuat">
                <p>{{ error }}</p>
                <button type="button" class="btn btn-secondary mt-4" @click="router.reload()">Coba lagi</button>
            </BaseAlert>

            <template v-else>
                <section class="summary-card mt-6" aria-labelledby="program-summary-title">
                    <div class="summary-copy">
                        <h2 id="program-summary-title" class="font-display text-xl font-bold t-ink">Ringkasan Program</h2>
                        <p class="mt-2 text-sm t-muted">{{ program.completed_course_count }} dari {{ program.course_count }} Course selesai</p>
                    </div>
                    <dl class="summary-metrics">
                        <div><dt>Jatuh tempo</dt><dd>{{ formatDate(program.due_at) }}</dd></div>
                        <div><dt>Belum tersedia</dt><dd class="tabular-nums">{{ program.blocked_course_count }}</dd></div>
                    </dl>
                    <ProgressBar class="summary-progress" :value="program.progress_percentage" :label="`Progres Program ${program.name}`" caption="Progres Program" />
                    <BaseAlert v-if="program.is_overdue" class="summary-alert" variant="warning" title="Program melewati jatuh tempo">Course yang tersedia tetap dapat dilanjutkan. Penyelesaian setelah tanggal tersebut tetap tersimpan.</BaseAlert>
                    <BaseAlert v-else-if="program.learning_complete" class="summary-alert" variant="success" title="Semua pembelajaran selesai">Seluruh Course dalam Program ini telah Anda selesaikan.</BaseAlert>
                </section>

                <section class="mt-8" aria-labelledby="program-course-title">
                    <div class="section-heading">
                        <div><h2 id="program-course-title" class="font-display text-xl font-bold t-ink">Course dalam Program</h2><p class="mt-1 text-sm t-muted">Program adalah kampanye organisasi; setiap Course mengikuti status penugasan Anda.</p></div>
                    </div>
                    <ol class="mt-4 space-y-3">
                        <li v-for="course in program.courses" :key="course.position" class="course-row">
                            <span class="course-position" aria-hidden="true">{{ course.position }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="text-xs font-bold uppercase tracking-wide t-muted">Course<span v-if="course.version_number"> v{{ course.version_number }}</span></p>
                                <h3 class="font-display mt-1 font-bold t-ink">{{ course.title }}</h3>
                                <p v-if="course.state === 'blocked'" class="mt-2 text-sm t-muted">Course ini belum dapat dimulai. Pembelajaran yang selesai tetap tersimpan.</p>
                                <p v-else-if="course.state === 'needs_attention'" class="mt-2 text-sm t-muted">Tinjau halaman Course untuk melihat langkah yang tersedia.</p>
                            </div>
                            <BaseBadge :variant="courseVariants[course.state] || 'neutral'">{{ course.state_label }}</BaseBadge>
                            <Link v-if="course.action_url" :href="course.action_url" :class="['btn justify-center', course.state === 'current' ? 'btn-primary' : 'btn-secondary']">{{ course.action_label }}</Link>
                            <Link v-else-if="course.certificate_url" :href="course.certificate_url" class="btn btn-secondary justify-center">Lihat sertifikat</Link>
                        </li>
                    </ol>
                </section>
            </template>
        </main>
    </AppLayout>
</template>

<style scoped>
.program-detail { max-width:72rem; margin-inline:auto; padding-bottom:2rem; }
.back-link { display:inline-flex; min-height:2.75rem; align-items:center; gap:.4rem; border-radius:.75rem; padding:.5rem .75rem; color:var(--muted); font-size:.875rem; font-weight:700; transition:background 160ms ease,color 160ms ease,transform 160ms ease; }
.back-link svg { width:1.1rem; height:1.1rem; }
.back-link:hover { background:var(--surface-2); color:var(--ink); }
.back-link:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.back-link:active { transform:translateX(-2px); }
.program-hero { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:1.5rem; border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.5rem,4vw,2.5rem); background:linear-gradient(135deg,var(--surface),var(--brand-soft)); box-shadow:var(--shadow-sm); }
.skeleton-panel,.summary-card { border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.25rem,3vw,2rem); background:var(--surface); box-shadow:var(--shadow-sm); }
.summary-card { display:grid; gap:1.25rem; }
.summary-metrics { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.75rem; }
.summary-metrics div { border-radius:1rem; padding:1rem; background:var(--surface-2); }
.summary-metrics dt { font-size:.6875rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--ink); }
.summary-metrics dd { margin-top:.35rem; font-weight:700; color:var(--ink); }
.summary-progress,.summary-alert { grid-column:1/-1; }
.section-heading { border-bottom:1px solid var(--line); padding-bottom:1rem; }
.course-row { display:flex; flex-direction:column; gap:1rem; border:1px solid var(--line); border-radius:1.25rem; padding:1.25rem; background:var(--surface); box-shadow:var(--shadow-sm); }
.course-position { display:grid; width:2.5rem; height:2.5rem; flex:0 0 auto; place-items:center; border-radius:.875rem; background:var(--brand-soft); color:var(--brand-contrast); font-weight:800; }
@media (min-width:640px) { .summary-card { grid-template-columns:minmax(0,1fr) minmax(20rem,1fr); align-items:start; } .course-row { flex-direction:row; align-items:center; } }
@media (prefers-reduced-motion:reduce) { .back-link { transition:none; } .back-link:active { transform:none; } }
</style>

