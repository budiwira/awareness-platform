<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import EmptyState from '@/Components/EmptyState.vue';

defineProps({ paths: { type: Array, default: () => [] } });
const loading = ref(false);
const loadError = ref('');
const reload = () => router.reload({ onStart: () => { loading.value = true; loadError.value = ''; }, onError: () => { loadError.value = 'Katalog aktif tidak dapat dimuat.'; }, onFinish: () => { loading.value = false; } });
</script>

<template>
    <Head title="Katalog Learning Path" /><AppLayout title="Katalog Learning Path"><main class="fade-in space-y-6"><header class="card p-6 sm:p-8"><p class="text-sm font-semibold uppercase tracking-wide t-muted">Pratinjau untuk penugasan mendatang</p><h1 class="font-display mt-2 text-3xl t-ink">Learning Path aktif</h1><p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Tinjau rangkaian Course yang disiapkan Platform Admin. Gunakan Penugasan Learning Path untuk menetapkan snapshot kepada learner.</p></header><BaseAlert v-if="loadError" variant="danger" title="Terjadi kesalahan"><span>{{ loadError }}</span><BaseButton class="mt-3" variant="secondary" @click="reload">Coba lagi</BaseButton></BaseAlert><div v-if="loading" class="grid gap-4 md:grid-cols-2" aria-label="Memuat katalog aktif" aria-live="polite"><div v-for="n in 4" :key="n" class="skeleton h-52 rounded-2xl" /></div><div v-else-if="paths.length" class="grid gap-5 lg:grid-cols-2"><article v-for="path in paths" :key="path.id" class="card p-6"><div class="flex items-start justify-between gap-3"><div><h2 class="font-display text-xl t-ink">{{ path.name }}</h2><p class="mt-1 font-mono text-xs t-muted">{{ path.code }}</p></div><BaseBadge variant="success">Aktif</BaseBadge></div><p v-if="path.description" class="mt-4 text-sm leading-6 t-muted">{{ path.description }}</p><ol class="mt-5 space-y-3"><li v-for="course in path.courses" :key="course.course_id" class="flex items-start gap-3 rounded-2xl bg-[var(--surface-2)] p-4"><span class="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-[var(--surface)] text-sm font-semibold tabular-nums t-ink">{{ course.position }}</span><div class="min-w-0"><strong class="block text-sm t-ink">{{ course.title }}</strong><span class="mt-1 block text-xs t-muted">{{ course.is_required ? 'Wajib' : 'Opsional' }}</span></div></li></ol></article></div><section v-else class="card"><EmptyState title="Belum ada Learning Path aktif" message="Platform Admin belum mengaktifkan katalog Path untuk penugasan mendatang." /></section></main></AppLayout>
</template>
