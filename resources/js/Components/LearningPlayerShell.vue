<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import CourseContentsDrawer from '@/Components/CourseContentsDrawer.vue';

const props = defineProps({
    runtime: { type: Object, required: true },
    previewMode: { type: Boolean, default: false },
    actionBusy: { type: Boolean, default: false },
});

const emit = defineEmits(['open-item']);
const showContents = ref(false);
const theme = ref('light');
const previousItem = computed(() => props.runtime.navigation?.previous ?? null);
const nextItem = computed(() => props.runtime.navigation?.next ?? null);
const flattenedItems = computed(() => props.runtime.modules.flatMap(module => module.items));
const nextProjectedItem = computed(() => {
    const index = flattenedItems.value.findIndex(item => item.id === props.runtime.requested_item?.id);
    return index >= 0 ? (flattenedItems.value[index + 1] ?? null) : null;
});
const nextLocked = computed(() => !nextItem.value && Boolean(nextProjectedItem.value?.locked));
const itemTypeLabel = computed(() => ({ article: 'Artikel', video: 'Video', quiz: 'Quiz', case_study: 'Studi Kasus' }[props.runtime.requested_item?.type] ?? 'Materi'));
const currentModule = computed(() => props.runtime.modules.find(module => module.items.some(item => item.id === props.runtime.requested_item?.id)));

const openPreviewItem = (itemId) => {
    showContents.value = false;
    emit('open-item', itemId);
};
const toggleTheme = () => {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme.value;
    window.localStorage.setItem('theme', theme.value);
};
onMounted(() => {
    theme.value = document.documentElement.dataset.theme
        ?? window.localStorage.getItem('theme')
        ?? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    document.documentElement.dataset.theme = theme.value;
});
</script>

<template>
    <div class="learning-player min-h-screen" data-testid="learning-player">
        <a href="#learning-player-content" class="player-skip-link">Lewati ke materi</a>
        <header class="learning-player__header">
            <div class="learning-player__header-inner">
                <button v-if="previewMode" type="button" class="player-exit" :disabled="actionBusy" @click="emit('open-item', null)">
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                    Keluar Course
                </button>
                <Link v-else :href="route('user.courses.show', runtime.assignment.id)" class="player-exit">
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                    Keluar Course
                </Link>

                <div class="learning-player__course min-w-0">
                    <p class="truncate font-display text-sm font-bold t-ink">{{ runtime.course.title }}</p>
                    <div class="mt-2 flex items-center gap-3">
                        <div class="h-1.5 min-w-20 flex-1 overflow-hidden rounded-full" style="background:var(--surface-2)" role="progressbar" :aria-label="`Progres ${runtime.course.title}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="runtime.progress.percentage">
                            <div class="h-full rounded-full player-progress" :style="{ width: `${runtime.progress.percentage}%` }" />
                        </div>
                        <span class="shrink-0 text-xs font-bold tabular-nums t-muted">{{ runtime.progress.percentage }}%</span>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <button type="button" class="player-theme" aria-label="Ganti tema" :aria-pressed="theme === 'dark'" @click="toggleTheme">
                        <svg v-if="theme === 'dark'" class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2m0 14v2M3 12h2m14 0h2M5.64 5.64l1.42 1.42m9.88 9.88 1.42 1.42m0-12.72-1.42 1.42M7.06 16.94l-1.42 1.42M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" /></svg>
                        <svg v-else class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z" /></svg>
                    </button>
                    <button type="button" class="player-contents" aria-haspopup="dialog" :aria-expanded="showContents" aria-controls="navigation-drawer" @click="showContents = true">
                        <svg class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" /></svg>
                        <span>Daftar materi</span>
                    </button>
                </div>
            </div>
        </header>

        <slot name="banner" />

        <main id="learning-player-content" class="learning-player__main" tabindex="-1">
            <div class="learning-player__context fade-in">
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color:var(--brand-contrast)">{{ itemTypeLabel }} Â· {{ runtime.requested_item.required ? 'Wajib' : 'Opsional' }}</p>
                    <p class="mt-1 truncate text-sm t-muted">{{ currentModule?.position }}. {{ currentModule?.title }}</p>
                </div>
                <span v-if="runtime.requested_item.completed" class="player-state">Selesai</span>
                <span v-else class="player-state">Sedang dipelajari</span>
            </div>

            <div class="learning-player__content fade-in">
                <slot />
            </div>

            <nav class="learning-player__navigation fade-in" aria-label="Navigasi materi Course">
                <button v-if="previewMode && previousItem" type="button" class="btn btn-secondary min-h-11" :disabled="actionBusy" @click="emit('open-item', previousItem.item_id)">
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                    Sebelumnya
                </button>
                <Link v-else-if="previousItem" :href="route('user.courses.items.show', [runtime.assignment.id, previousItem.item_id])" class="btn btn-secondary min-h-11">
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
                    Sebelumnya
                </Link>
                <span v-else />

                <button v-if="previewMode && nextItem" type="button" class="btn btn-primary min-h-11" :disabled="actionBusy" @click="emit('open-item', nextItem.item_id)">
                    Lanjutkan
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg>
                </button>
                <Link v-else-if="nextItem" :href="route('user.courses.items.show', [runtime.assignment.id, nextItem.item_id])" class="btn btn-primary min-h-11">
                    Lanjutkan
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg>
                </Link>
                <button v-else-if="nextLocked" type="button" class="btn btn-secondary min-h-11" disabled aria-label="Materi berikutnya terkunci">
                    Berikutnya terkunci
                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 11V7a4 4 0 1 1 8 0v4m-9 0h10v9H7z" /></svg>
                </button>
                <Link v-else-if="runtime.required_complete && !previewMode" :href="route('user.courses.show', runtime.assignment.id)" class="btn btn-primary min-h-11">Lihat ringkasan</Link>
                <button v-else-if="runtime.required_complete && previewMode" type="button" class="btn btn-primary min-h-11" @click="emit('open-item', null)">Lihat ringkasan</button>
                <span v-else />
            </nav>
        </main>

        <CourseContentsDrawer
            :show="showContents"
            :runtime="runtime"
            :preview-mode="previewMode"
            :action-busy="actionBusy"
            @close="showContents = false"
            @open-item="openPreviewItem"
        />
    </div>
</template>

<style scoped>
.learning-player { background:linear-gradient(180deg,var(--brand-soft),var(--bg) 18rem); color:var(--ink); }
.learning-player__header { position:sticky; top:0; z-index:30; border-bottom:1px solid var(--line); background:color-mix(in srgb,var(--surface) 94%,transparent); backdrop-filter:blur(14px); }
.learning-player__header-inner { display:grid; min-height:4.75rem; max-width:90rem; margin:0 auto; grid-template-columns:auto minmax(0,1fr) auto; align-items:center; gap:clamp(.75rem,2vw,2rem); padding:.65rem clamp(1rem,3vw,2rem); }
.player-exit,.player-contents,.player-theme { display:inline-flex; min-height:44px; min-width:44px; align-items:center; justify-content:center; gap:.5rem; border-radius:.8rem; padding:.55rem .75rem; color:var(--muted); font-size:.8125rem; font-weight:800; transition:background-color 160ms ease,color 160ms ease,transform 160ms ease; }
.player-contents { border:1px solid var(--line); background:var(--surface); color:var(--ink); }
.player-theme { border:1px solid var(--line); background:var(--surface); }
.player-exit:hover,.player-contents:hover,.player-theme:hover { background:var(--surface-2); color:var(--ink); }
.player-exit:active,.player-contents:active,.player-theme:active { transform:translateY(1px); }
.player-exit:focus-visible,.player-contents:focus-visible,.player-theme:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.player-progress { background:var(--brand); transition:width 180ms ease; }
.player-skip-link { position:fixed; left:1rem; top:-5rem; z-index:60; border-radius:.75rem; padding:.75rem 1rem; background:var(--surface); color:var(--ink); box-shadow:var(--shadow-md); }
.player-skip-link:focus { top:1rem; outline:2px solid var(--brand); }
.learning-player__main { width:min(100% - 2rem,80rem); margin:0 auto; padding:clamp(1rem,3vw,2rem) 0 3rem; }
.learning-player__context { display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:1rem; padding:0 .25rem; }
.player-state { flex:0 0 auto; border:1px solid var(--line); border-radius:999px; padding:.35rem .7rem; background:var(--surface); color:var(--ink); font-size:.6875rem; font-weight:800; }
.learning-player__content { min-width:0; }
.learning-player__navigation { display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-top:1.25rem; border:1px solid var(--line); border-radius:1.25rem; padding:1rem; background:var(--surface); box-shadow:var(--shadow-sm); }
@media (max-width:639px) {
    .learning-player__header-inner { grid-template-columns:auto 1fr auto; }
    .learning-player__course { display:none; }
    .player-exit,.player-contents { padding:.55rem .65rem; }
    .player-contents span { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
    .learning-player__main { width:min(100% - 1.25rem,80rem); }
    .learning-player__navigation { align-items:stretch; }
    .learning-player__navigation .btn { flex:1; justify-content:center; }
}
@media (prefers-reduced-motion:reduce) { .player-exit,.player-contents,.player-theme,.player-progress { transition:none; } }
</style>

