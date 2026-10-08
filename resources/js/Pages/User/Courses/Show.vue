<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BaseBadge } from '@/Components';

const props = defineProps({ runtime: { type: Object, required: true } });
const form = useForm({});
const completeArticle = () => form.post(route('user.courses.items.complete', [props.runtime.assignment.id, props.runtime.requested_item.id]), { preserveScroll: true });
const iconPath = (item) => item.completed ? 'M5 13l4 4L19 7' : (item.locked ? 'M8 11V7a4 4 0 118 0v4m-9 0h10v9H7z' : 'M9 5l7 7-7 7');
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
</style>
