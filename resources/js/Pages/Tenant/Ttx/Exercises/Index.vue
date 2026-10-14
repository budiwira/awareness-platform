<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

defineProps({ exercises: Array, playbooks: Array, runbooks: Array, phases: Object });

const errors = computed(() => usePage().props.errors ?? {});

const showForm = ref(false);
const form = ref({ title: '', scenario: '', objectives: '', scope: '', playbook_id: '', runbook_id: '', scheduled_at: '' });

const submit = () => {
    router.post(route('tenant.ttx.exercises.store'), form.value, {
        onSuccess: () => (showForm.value = false),
    });
};

const phaseBadge = (p) => ({
    planning: 'bg-surface2 t-ink',
    preparation: 'status-ready',
    execution: 'status-active',
    evaluation: 'status-debrief',
    completed: 'status-completed',
}[p] ?? 'bg-surface2 t-ink');
</script>

<template>
    <Head title="Simulasi TTX" />

    <AppLayout title="Simulasi Tabletop Exercise">
        <TabletopNav />
        <div class="flex items-center justify-between mb-6">
            <p class="text-sm t-muted">Rencanakan dan kelola simulasi tabletop dengan Playbook sebagai panduan respons utama.</p>
            <div class="flex flex-wrap gap-2">
                <Link :href="route('tenant.ttx.scenarios.index')" class="btn btn-secondary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Pilih dari Katalog</Link>
                <button @click="showForm = !showForm" class="btn btn-primary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Buat Exercise Kustom</button>
            </div>
        </div>

        <div v-if="showForm" class="card p-6 mb-6">
            <form @submit.prevent="submit" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="md:col-span-2">
                    <label class="text-sm t-muted">Judul Exercise</label>
                    <input v-model="form.title" type="text" required class="input mt-1 w-full" />
                </div>
                <div class="md:col-span-2">
                    <label class="text-sm t-muted">Narasi Skenario</label>
                    <textarea v-model="form.scenario" rows="3" class="input mt-1 w-full"></textarea>
                </div>
                <div class="md:col-span-2">
                    <label class="text-sm t-muted">Tujuan Latihan</label>
                    <textarea v-model="form.objectives" rows="2" class="input mt-1 w-full"></textarea>
                </div>
                <div>
                    <label class="text-sm t-muted">Playbook (direkomendasikan)</label>
                    <select v-model="form.playbook_id" class="input mt-1 w-full">
                        <option value="">-- Tanpa playbook --</option>
                        <option v-for="pb in playbooks" :key="pb.id" :value="pb.id">{{ pb.title }}</option>
                    </select>
                </div>
                <div>
                    <label class="text-sm t-muted">Runbook legacy (opsional)</label>
                    <select v-model="form.runbook_id" class="input mt-1 w-full">
                        <option value="">-- Tanpa runbook --</option>
                        <option v-for="rb in runbooks" :key="rb.id" :value="rb.id">{{ rb.title }}</option>
                    </select>
                </div>
                <div>
                    <label class="text-sm t-muted">Ruang Lingkup</label>
                    <input v-model="form.scope" type="text" class="input mt-1 w-full" />
                </div>
                <div>
                    <label class="text-sm t-muted">Jadwal</label>
                    <input v-model="form.scheduled_at" type="datetime-local" class="input mt-1 w-full" />
                </div>
                <div class="md:col-span-2 flex justify-end">
                    <button class="btn btn-primary min-h-[44px]">Simpan</button>
                </div>
            </form>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <Link v-for="ex in exercises" :key="ex.id" :href="route('tenant.ttx.exercises.show', ex.id)"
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
                    <div>Runbook legacy: {{ ex.runbook?.title ?? '—' }}</div>
                    <div>Tim: {{ ex.teams?.length ?? 0 }}</div>
                </div>
            </Link>
            <div v-if="exercises.length === 0" class="col-span-2 card">
                <EmptyState title="Belum ada Exercise" message="Pilih skenario terbit dari Katalog Skenario untuk membuat Exercise organisasi yang siap digunakan saat membuat Session.">
                    <template #action>
                        <Link :href="route('tenant.ttx.scenarios.index')" class="btn btn-primary min-h-[44px]">Lihat Katalog Skenario</Link>
                    </template>
                </EmptyState>
            </div>
        </div>
    </AppLayout>
</template>
