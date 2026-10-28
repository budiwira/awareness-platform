<script setup>
import { Link } from '@inertiajs/vue3';
import NavigationDrawer from '@/Components/NavigationDrawer.vue';

defineProps({
    show: { type: Boolean, default: false },
    runtime: { type: Object, required: true },
    previewMode: { type: Boolean, default: false },
    actionBusy: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'open-item']);
const itemTypeLabel = type => ({ article: 'Artikel', video: 'Video', quiz: 'Quiz', case_study: 'Studi Kasus' }[type] ?? type);
</script>

<template>
    <NavigationDrawer :show="show" labelledby="course-contents-title" @close="emit('close')">
        <template #header="{ close }">
            <div class="flex min-h-20 items-center justify-between gap-3 border-b b-line px-5">
                <div class="min-w-0">
                    <p class="text-xs font-bold uppercase tracking-[0.14em]" style="color:var(--brand-contrast)">Course</p>
                    <h2 id="course-contents-title" class="font-display mt-1 truncate text-lg font-bold t-ink">Daftar materi</h2>
                </div>
                <button type="button" data-navigation-close class="contents-close" aria-label="Tutup daftar materi" @click="close">
                    <svg class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                </button>
            </div>
        </template>

        <nav class="flex-1 overflow-y-auto px-4 py-5" aria-label="Daftar materi Course">
            <section v-for="module in runtime.modules" :key="module.id" class="not-last:mb-6" :aria-labelledby="`drawer-module-${module.id}`">
                <h3 :id="`drawer-module-${module.id}`" class="px-2 font-display text-sm font-bold t-ink">{{ module.position }}. {{ module.title }}</h3>
                <ol class="mt-2 space-y-1">
                    <li v-for="item in module.items" :key="item.id">
                        <button
                            v-if="previewMode && item.accessible"
                            type="button"
                            class="contents-item w-full text-left"
                            :class="{ 'contents-item--current': runtime.requested_item?.id === item.id }"
                            :aria-current="runtime.requested_item?.id === item.id ? 'step' : undefined"
                            :disabled="actionBusy"
                            @click="emit('open-item', item.id)"
                        >
                            <span class="contents-item__icon" :data-state="item.completed ? 'completed' : item.current ? 'current' : 'available'" aria-hidden="true">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="item.completed ? 'M5 13l4 4L19 7' : 'M9 5l7 7-7 7'" /></svg>
                            </span>
                            <span class="min-w-0 flex-1"><strong class="block truncate">{{ item.title }}</strong><small class="mt-1 block">{{ itemTypeLabel(item.type) }} Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                        </button>
                        <Link
                            v-else-if="item.accessible"
                            :href="route('user.courses.items.show', [runtime.assignment.id, item.id])"
                            class="contents-item"
                            :class="{ 'contents-item--current': runtime.requested_item?.id === item.id }"
                            :aria-current="runtime.requested_item?.id === item.id ? 'step' : undefined"
                            @click="emit('close')"
                        >
                            <span class="contents-item__icon" :data-state="item.completed ? 'completed' : item.current ? 'current' : 'available'" aria-hidden="true">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="item.completed ? 'M5 13l4 4L19 7' : 'M9 5l7 7-7 7'" /></svg>
                            </span>
                            <span class="min-w-0 flex-1"><strong class="block truncate">{{ item.title }}</strong><small class="mt-1 block">{{ itemTypeLabel(item.type) }} Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                        </Link>
                        <div v-else class="contents-item contents-item--locked" aria-disabled="true">
                            <span class="contents-item__icon" data-state="locked" aria-hidden="true">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 11V7a4 4 0 1 1 8 0v4m-9 0h10v9H7z" /></svg>
                            </span>
                            <span class="min-w-0 flex-1"><strong class="block truncate">{{ item.title }}</strong><small class="mt-1 block">Terkunci Â· {{ item.required ? 'Wajib' : 'Opsional' }}</small></span>
                        </div>
                    </li>
                </ol>
            </section>
        </nav>

        <div class="border-t b-line p-4">
            <button v-if="previewMode" type="button" class="btn btn-secondary w-full justify-center" :disabled="actionBusy" @click="emit('open-item', null)">Kembali ke ringkasan Course</button>
            <Link v-else :href="route('user.courses.show', runtime.assignment.id)" class="btn btn-secondary w-full justify-center">Kembali ke ringkasan Course</Link>
        </div>
    </NavigationDrawer>
</template>

<style scoped>
.contents-close { display:grid; min-width:44px; min-height:44px; place-items:center; border-radius:.75rem; color:var(--muted); transition:background-color 160ms ease,color 160ms ease,transform 160ms ease; }
.contents-close:hover { background:var(--surface-2); color:var(--ink); }
.contents-close:active { transform:translateY(1px); }
.contents-close:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.contents-item { display:flex; min-height:56px; align-items:center; gap:.7rem; border:1px solid transparent; border-radius:.85rem; padding:.65rem .7rem; color:var(--muted); transition:background-color 160ms ease,border-color 160ms ease,transform 160ms ease; }
.contents-item strong { color:var(--ink); font-size:.8125rem; }
.contents-item small { color:var(--muted); font-size:.6875rem; }
.contents-item:hover:not(.contents-item--locked) { border-color:var(--brand); background:var(--surface-2); }
.contents-item:active:not(.contents-item--locked) { transform:translateY(1px); }
.contents-item:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
.contents-item--current { border-color:var(--brand); background:var(--brand-soft); color:var(--brand-contrast); }
.contents-item--locked { cursor:not-allowed; opacity:.6; }
.contents-item__icon { display:grid; width:1.8rem; height:1.8rem; flex:0 0 auto; place-items:center; border-radius:.6rem; background:var(--surface-2); }
.contents-item__icon[data-state="completed"] { color:var(--ok); background:var(--ok-bg); }
.contents-item__icon[data-state="current"] { color:var(--brand-contrast); background:var(--brand-soft); }
@media (prefers-reduced-motion:reduce) { .contents-close,.contents-item { transition:none; } }
</style>

