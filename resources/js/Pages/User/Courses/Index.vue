<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import CourseCard from '@/Components/CourseCard.vue';
import EmptyState from '@/Components/EmptyState.vue';
import LearningTabs from '@/Components/LearningTabs.vue';
import PathCard from '@/Components/PathCard.vue';
import ProgressBar from '@/Components/ProgressBar.vue';

const props = defineProps({
    current_learning: { type: Array, required: true },
    completed_history: { type: Array, required: true },
    active_paths: { type: Array, default: () => [] },
    completed_paths: { type: Array, default: () => [] },
    active_remediations: { type: Array, default: () => [] },
    completed_remediations: { type: Array, default: () => [] },
    error: { type: String, default: null },
});

const selectedTab = ref('active');
const selectedType = ref('all');
const loading = ref(false);
const stopStart = router.on('start', () => { loading.value = true; });
const stopFinish = router.on('finish', () => { loading.value = false; });
onBeforeUnmount(() => { stopStart(); stopFinish(); });

const courses = computed(() => selectedTab.value === 'active' ? props.current_learning : props.completed_history);
const paths = computed(() => selectedTab.value === 'active' ? props.active_paths : props.completed_paths);
const remediations = computed(() => selectedTab.value === 'active' ? props.active_remediations : props.completed_remediations);
const showAdditional = computed(() => selectedType.value === 'all' && (paths.value.length || remediations.value.length));
const formatDate = value => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '-';
</script>

<template>
    <Head title="Pembelajaran Saya" />
    <AppLayout title="Pembelajaran Saya">
        <main class="learning-page fade-in">
            <header class="learning-hero">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Pusat pembelajaran</p>
                    <h1 class="font-display mt-2 text-3xl font-bold t-ink">Pembelajaran Saya</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Semua Course yang ditugaskan kepada Anda, dengan progres aktif dan penyelesaian yang tersimpan terpisah.</p>
                </div>
            </header>

            <section class="mt-6" aria-label="Kontrol pembelajaran">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <LearningTabs v-model="selectedTab" :active-count="current_learning.length" :completed-count="completed_history.length" />
                    <label class="type-filter">
                        <span class="text-xs font-bold t-muted">Jenis pembelajaran</span>
                        <select v-model="selectedType" class="mt-1 min-h-[44px] rounded-xl border px-3 text-sm font-semibold t-ink">
                            <option value="all">Semua</option>
                            <option value="courses">Course</option>
                        </select>
                    </label>
                </div>
            </section>

            <section :id="`learning-panel-${selectedTab}`" class="mt-6" role="tabpanel" :aria-labelledby="`learning-tab-${selectedTab}`" tabindex="0">
                <div v-if="loading" class="course-grid" aria-label="Memuat pembelajaran" aria-live="polite">
                    <div v-for="index in 6" :key="index" class="skeleton-card" aria-hidden="true">
                        <div class="skeleton aspect-video w-full" />
                        <div class="p-5"><div class="skeleton h-4 w-1/3" /><div class="skeleton mt-3 h-6 w-3/4" /><div class="skeleton mt-6 h-2 w-full" /><div class="skeleton mt-6 h-11 w-full" /></div>
                    </div>
                </div>

                <BaseAlert v-else-if="error" variant="danger" title="Pembelajaran belum dapat dimuat">
                    <p>{{ error }}</p>
                    <button type="button" class="btn btn-secondary mt-4" @click="router.reload()">Coba lagi</button>
                </BaseAlert>

                <template v-else>
                    <div v-if="courses.length" class="course-grid">
                        <CourseCard v-for="assignment in courses" :key="assignment.id" :assignment="assignment" :mode="selectedTab" />
                    </div>
                    <div v-else class="empty-card">
                        <EmptyState
                            :title="selectedTab === 'active' ? 'Anda sudah menyelesaikan semuanya' : 'Belum ada Course selesai'"
                            :message="selectedTab === 'active' ? 'Saat ini tidak ada Course aktif. Course baru akan muncul di sini setelah ditugaskan.' : 'Course yang telah Anda selesaikan akan tersimpan di bagian ini.'"
                        />
                    </div>

                    <div v-if="showAdditional" class="mt-10 space-y-8" aria-label="Pembelajaran terkait">
                        <section v-if="paths.length" aria-labelledby="path-learning-title">
                            <div class="section-heading">
                                <div><h2 id="path-learning-title" class="font-display text-xl font-bold t-ink">Path Pembelajaran</h2><p class="mt-1 text-sm t-muted">Rangkaian Course terarah yang tetap dapat Anda akses.</p></div>
                            </div>
                            <div class="support-grid mt-4">
                                <PathCard v-for="path in paths" :key="path.id" :path="path" />
                            </div>
                        </section>

                        <section v-if="remediations.length" aria-labelledby="additional-learning-title" data-testid="additional-learning-section">
                            <div class="section-heading">
                                <div><p class="text-xs font-bold uppercase tracking-[0.14em]" style="color:var(--brand-contrast)">Dukungan pembelajaran</p><h2 id="additional-learning-title" class="font-display mt-1 text-xl font-bold t-ink">Additional Learning</h2><p class="mt-1 text-sm t-muted">Pembelajaran tambahan yang ditugaskan untuk membantu Anda melanjutkan pelatihan.</p></div>
                            </div>
                            <div class="support-grid mt-4">
                                <article v-for="item in remediations" :key="`${item.course_url}-${item.assigned_at}`" class="support-card">
                                    <div class="flex items-start justify-between gap-3">
                                        <div><p class="text-xs font-bold uppercase tracking-wide t-muted">Course v{{ item.version_number }}</p><h3 class="font-display mt-2 text-lg font-bold t-ink">{{ item.course_title }}</h3></div>
                                        <BaseBadge :variant="item.display_state === 'completed' ? 'completed' : item.display_state === 'available' ? 'active' : 'warning'">{{ item.status_label }}</BaseBadge>
                                    </div>
                                    <p class="mt-4 text-sm leading-6 t-muted">{{ item.message }}</p>
                                    <div v-if="item.display_state !== 'completed'" class="mt-5">
                                        <ProgressBar :value="item.progress.percentage" :label="`Progres ${item.course_title}`" :quiet="item.display_state === 'unavailable'" />
                                        <p class="mt-2 text-xs t-muted">{{ item.progress.required_completed }} dari {{ item.progress.required_total }} materi wajib selesai</p>
                                    </div>
                                    <p class="mt-4 text-xs t-muted">{{ selectedTab === 'completed' ? `Diselesaikan ${formatDate(item.completed_at)}` : `Ditugaskan ${formatDate(item.assigned_at)}` }}</p>
                                    <Link v-if="item.action_url" :href="item.action_url" class="btn mt-5 w-full justify-center" :class="selectedTab === 'completed' ? 'btn-secondary' : 'btn-primary'">{{ item.action_label }}</Link>
                                    <p v-else class="support-note mt-5">Tidak ada tindakan belajar yang tersedia saat ini.</p>
                                </article>
                            </div>
                        </section>
                    </div>
                </template>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.learning-page { padding-bottom: 2rem; }
.learning-hero { display: flex; min-height: 10rem; align-items: center; border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
.type-filter { display: flex; min-width: 10rem; flex-direction: column; }
.type-filter select { border-color: var(--line); background: var(--surface); transition: border-color 160ms ease, box-shadow 160ms ease; }
.type-filter select:hover { border-color: var(--brand); }
.type-filter select:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.type-filter select:active { border-color: var(--brand-strong); }
.course-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; }
.skeleton-card, .empty-card { overflow: hidden; border: 1px solid var(--line); border-radius: 1.25rem; background: var(--surface); }
.support-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; }
.support-card { display: flex; min-width: 0; flex-direction: column; border: 1px solid var(--line); border-radius: 1.25rem; padding: 1.25rem; background: var(--surface); box-shadow: var(--shadow-sm); transition: border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease; }
.support-card:hover { border-color: var(--brand); box-shadow: var(--shadow-md); transform: translateY(-1px); }
.support-card:focus-within { border-color: var(--brand); box-shadow: var(--glow); }
.support-card:active { transform: translateY(0); }
.support-note { border: 1px solid var(--warn); border-radius: .875rem; padding: .75rem .875rem; background: var(--warn-bg); color: var(--ink); font-size: .8125rem; }
.section-heading { display: flex; align-items: end; justify-content: space-between; gap: 1rem; border-bottom: 1px solid var(--line); padding-bottom: 1rem; }
@media (min-width: 768px) { .course-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .support-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (min-width: 1280px) { .course-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (prefers-reduced-motion: reduce) { .support-card, .type-filter select { transition: none; } .support-card:hover { transform: none; } }
</style>

