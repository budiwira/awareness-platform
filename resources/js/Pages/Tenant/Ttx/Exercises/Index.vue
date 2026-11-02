<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import EmptyState from '@/Components/EmptyState.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

const props = defineProps({ exercises: Array, phases: Object });
const loading = ref(false);
const loadError = ref('');

const phaseBadge = (p) => ({
    planning: 'bg-surface2 t-ink',
    preparation: 'status-ready',
    execution: 'status-active',
    evaluation: 'status-debrief',
    completed: 'status-completed',
}[p] ?? 'bg-surface2 t-ink');

function refresh() {
    router.reload({
        only: ['exercises', 'phases'],
        onStart: () => { loading.value = true; loadError.value = ''; },
        onFinish: () => { loading.value = false; },
        onError: () => { loadError.value = 'Daftar Exercise tidak dapat dimuat. Coba lagi.'; },
    });
}
</script>

<template>
    <Head title="Simulasi TTX" />

    <AppLayout title="Simulasi Tabletop Exercise">
        <TabletopNav />
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <p class="max-w-2xl text-sm t-muted">Exercise adalah konteks persiapan organisasi yang dibuat dari skenario terbit. Gunakan Exercise bersama Playbook saat menyiapkan Session.</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn btn-secondary min-h-[44px]" :disabled="loading" @click="refresh">{{ loading ? 'Memuat...' : 'Muat ulang' }}</button>
                <Link :href="route('tenant.ttx.scenarios.index')" class="btn btn-primary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Pilih dari Katalog Skenario</Link>
            </div>
        </div>

        <BaseAlert v-if="loadError" variant="danger" title="Gagal Memuat" class="mb-6">
            <p>{{ loadError }}</p>
            <button type="button" class="btn btn-secondary mt-3 min-h-[44px]" :disabled="loading" @click="refresh">Coba Lagi</button>
        </BaseAlert>

        <div v-if="loading" class="grid grid-cols-1 gap-4 md:grid-cols-2" role="status" aria-live="polite" aria-label="Memuat daftar Exercise">
            <div v-for="n in 4" :key="n" class="card skeleton h-40" />
        </div>
        <div v-else-if="props.exercises.length" class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <Link v-for="ex in props.exercises" :key="ex.id" :href="route('tenant.ttx.exercises.show', ex.id)"
                class="card p-6 hover:shadow-md transition block">
                <div class="flex items-center justify-between mb-2">
                    <h3 class="font-semibold t-ink">{{ ex.title }}</h3>
                    <span class="px-2 py-0.5 rounded-full text-xs font-medium" :class="phaseBadge(ex.phase)">
                        {{ phases[ex.phase] }}
                    </span>
                </div>
                <p class="text-sm t-muted mb-3">{{ ex.scope }}</p>
                <div class="text-xs t-muted space-y-1">
                    <div>Playbook: {{ ex.playbook?.title ?? '—' }}</div>
                    <div v-if="ex.runbook">Arsip Runbook legacy: {{ ex.runbook.title }}</div>
                    <div>Tim: {{ ex.teams?.length ?? 0 }}</div>
                </div>
            </Link>
        </div>
        <div v-else class="card">
            <EmptyState title="Belum ada Exercise" message="Pilih skenario terbit dari Katalog Skenario untuk membuat Exercise organisasi yang siap digunakan saat membuat Session.">
                <template #action><Link :href="route('tenant.ttx.scenarios.index')" class="btn btn-primary min-h-[44px]">Lihat Katalog Skenario</Link></template>
            </EmptyState>
        </div>
    </AppLayout>
</template>
