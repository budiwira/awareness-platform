<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

const props = defineProps({ path: { type: Object, required: true }, error: { type: String, default: null } });

const loading = ref(false);
const stopStart = router.on('start', () => { loading.value = true; });
const stopFinish = router.on('finish', () => { loading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const requiredCourses = computed(() => props.path.courses.filter(course => course.is_required));
const optionalCourses = computed(() => props.path.courses.filter(course => !course.is_required));
const labels = { completed: 'Selesai', available: 'Tersedia', needs_attention: 'Tinjau pembelajaran', cancelled: 'Tidak tersedia' };
const variants = { completed: 'completed', available: 'active', needs_attention: 'warning', cancelled: 'neutral' };
const pathLabels = { active: 'Aktif', completed: 'Selesai', cancelled: 'Tidak aktif' };
const pathVariants = { active: 'active', completed: 'completed', cancelled: 'neutral' };
</script>

<template>
    <Head :title="path.name" />
    <AppLayout title="Path Pembelajaran">
        <main class="path-page fade-in">
            <Link :href="route('user.courses.index')" class="back-link">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m12.5 15-5-5 5-5" /></svg>
                Kembali ke Pembelajaran Saya
            </Link>

            <header class="path-hero mt-4">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <BaseBadge :variant="pathVariants[path.status] || 'neutral'">{{ pathLabels[path.status] || path.status }}</BaseBadge>
                        <span class="text-xs font-bold uppercase tracking-[0.14em] t-muted">{{ path.progress.required_total }} wajib Â· {{ optionalCourses.length }} opsional</span>
                    </div>
                    <p class="mt-5 text-xs font-bold uppercase tracking-[0.16em]" style="color:var(--brand-contrast)">Perjalanan belajar terarah</p>
                    <h1 class="font-display mt-2 text-3xl font-bold t-ink">{{ path.name }}</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 t-muted">{{ path.description || 'Ikuti Course wajib secara terarah dan jelajahi Course opsional untuk memperluas pembelajaran.' }}</p>
                </div>
                <Link v-if="path.continue_url" :href="path.continue_url" class="btn btn-primary justify-center">Lanjutkan Path</Link>
            </header>

            <div v-if="loading" class="skeleton-panel mt-6" aria-label="Memuat Learning Path" aria-live="polite">
                <div class="skeleton h-5 w-1/3" /><div class="skeleton mt-4 h-2 w-full" /><div class="skeleton mt-7 h-24 w-full" />
            </div>

            <BaseAlert v-else-if="error" class="mt-6" variant="danger" title="Learning Path belum dapat dimuat">
                <p>{{ error }}</p>
                <button type="button" class="btn btn-secondary mt-4" @click="router.reload()">Coba lagi</button>
            </BaseAlert>

            <template v-else>
                <section class="path-summary mt-6" aria-labelledby="path-progress-title">
                    <div>
                        <h2 id="path-progress-title" class="font-display text-xl font-bold t-ink">Progres perjalanan</h2>
                        <p class="mt-2 text-sm t-muted"><strong class="tabular-nums t-ink">{{ path.progress.required_completed }}/{{ path.progress.required_total }}</strong> Course wajib selesai</p>
                    </div>
                    <ProgressBar :value="path.progress.percentage" :label="`Progres wajib ${path.name}`" />
                </section>

                <BaseAlert v-if="path.blocked" class="mt-5" variant="warning" title="Sebagian perjalanan belum tersedia">
                    Course wajib pada Path ini belum dapat dilanjutkan. Pembelajaran yang telah selesai tetap tersimpan; hubungi administrator organisasi Anda bila memerlukan bantuan.
                </BaseAlert>
                <BaseAlert v-else-if="path.status === 'cancelled'" class="mt-5" variant="info" title="Path tidak lagi aktif">
                    Path ini tidak dapat dilanjutkan. Course yang telah selesai tetap tercatat pada riwayat pembelajaran Anda.
                </BaseAlert>

                <section class="journey-section mt-8" aria-labelledby="required-course-title">
                    <div class="section-heading">
                        <div><p class="section-kicker">Langkah utama</p><h2 id="required-course-title" class="font-display mt-1 text-xl font-bold t-ink">Course Wajib</h2><p class="mt-1 text-sm t-muted">Selesaikan langkah berikut untuk menuntaskan Learning Path.</p></div>
                        <BaseBadge variant="brand">{{ path.progress.required_completed }}/{{ path.progress.required_total }} selesai</BaseBadge>
                    </div>
                    <ol class="journey-list mt-4">
                        <li v-for="course in requiredCourses" :key="course.position" class="journey-row">
                            <span :class="['journey-marker', `journey-marker--${course.state}`]" aria-hidden="true">{{ course.position }}</span>
                            <div class="min-w-0 flex-1"><p class="text-xs font-bold uppercase tracking-wide t-ink">Langkah {{ course.position }} Â· Wajib</p><h3 class="font-display mt-1 font-bold t-ink">{{ course.title }}</h3><p class="mt-1 text-xs t-ink">Course v{{ course.version_number }}</p><p v-if="['needs_attention','cancelled'].includes(course.state)" class="mt-2 text-sm t-ink">Course ini belum dapat dilanjutkan. Progres sebelumnya tetap tersimpan.</p></div>
                            <BaseBadge :variant="variants[course.state] || 'neutral'">{{ labels[course.state] }}</BaseBadge>
                            <Link v-if="course.action_url" :href="course.action_url" class="btn btn-secondary justify-center">Buka Course</Link>
                        </li>
                    </ol>
                </section>

                <section v-if="optionalCourses.length" class="journey-section journey-section--optional mt-8" aria-labelledby="optional-course-title">
                    <div class="section-heading">
                        <div><p class="section-kicker">Eksplorasi tambahan</p><h2 id="optional-course-title" class="font-display mt-1 text-xl font-bold t-ink">Course Opsional</h2><p class="mt-1 text-sm t-muted">Course ini memperkaya perjalanan dan tidak menentukan penyelesaian Path.</p></div>
                        <BaseBadge variant="neutral">{{ optionalCourses.length }} Course</BaseBadge>
                    </div>
                    <ol class="journey-list mt-4">
                        <li v-for="course in optionalCourses" :key="course.position" class="journey-row journey-row--optional">
                            <span :class="['journey-marker', 'journey-marker--optional', `journey-marker--${course.state}`]" aria-hidden="true">{{ course.position }}</span>
                            <div class="min-w-0 flex-1"><p class="text-xs font-bold uppercase tracking-wide t-muted">Pilihan Â· Opsional</p><h3 class="font-display mt-1 font-bold t-ink">{{ course.title }}</h3><p class="mt-1 text-xs t-muted">Course v{{ course.version_number }}</p></div>
                            <BaseBadge :variant="variants[course.state] || 'neutral'">{{ labels[course.state] }}</BaseBadge>
                            <Link v-if="course.action_url" :href="course.action_url" class="btn btn-secondary justify-center">Buka Course</Link>
                        </li>
                    </ol>
                </section>

            </template>
        </main>
    </AppLayout>
</template>

<style scoped>
.path-page { max-width:72rem; margin-inline:auto; padding-bottom:2rem; }
.back-link { display:inline-flex; min-height:2.75rem; align-items:center; gap:.4rem; border-radius:.75rem; padding:.5rem .75rem; color:var(--muted); font-size:.875rem; font-weight:700; transition:background 160ms ease,color 160ms ease,transform 160ms ease; }
.back-link svg { width:1.1rem; height:1.1rem; }
.back-link:hover { background:var(--surface-2); color:var(--ink); }
.back-link:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.back-link:active { transform:translateX(-2px); }
.path-hero { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:1.5rem; border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.5rem,4vw,2.5rem); background:linear-gradient(145deg,var(--surface),var(--brand-soft)); box-shadow:var(--shadow-sm); }
.skeleton-panel,.path-summary,.journey-section { border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.25rem,3vw,2rem); background:var(--surface); box-shadow:var(--shadow-sm); }
.path-summary { display:grid; gap:1.25rem; }
.journey-section--optional { border-style:dashed; }
.section-heading { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:1rem; border-bottom:1px solid var(--line); padding-bottom:1rem; }
.section-kicker { color:var(--brand-contrast); font-size:.6875rem; font-weight:800; text-transform:uppercase; letter-spacing:.12em; }
.journey-list { position:relative; display:grid; gap:.75rem; }
.journey-row { position:relative; display:flex; flex-direction:column; gap:1rem; border:1px solid var(--line); border-radius:1.25rem; padding:1rem; background:var(--surface-2); }
.journey-row--optional { background:var(--surface); }
.journey-marker { display:grid; width:2.5rem; height:2.5rem; flex:0 0 auto; place-items:center; border:2px solid var(--brand); border-radius:999px; background:var(--surface); color:var(--ink); font-weight:800; }
.journey-marker--completed { background:var(--brand); color:var(--surface); }
.journey-marker--needs_attention,.journey-marker--cancelled { border-color:var(--warn); background:var(--warn-bg); color:var(--ink); }
.journey-marker--optional { border-style:dashed; }
@media (min-width:640px) { .path-summary { grid-template-columns:minmax(0,1fr) minmax(20rem,1fr); align-items:center; } .journey-row { flex-direction:row; align-items:center; padding:1.25rem; } }
@media (prefers-reduced-motion:reduce) { .back-link { transition:none; } .back-link:active { transform:none; } }
</style>

