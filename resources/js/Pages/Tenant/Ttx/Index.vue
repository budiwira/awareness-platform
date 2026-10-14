<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

defineProps({ playbooks: { type: Array, default: () => [] }, runbooks: { type: Array, default: () => [] } });

const errors = computed(() => usePage().props.errors ?? {});
const showPlaybookForm = ref(false);
const showRunbookForm = ref(false);
const savingPlaybook = ref(false);
const savingRunbook = ref(false);
const playbookForm = ref({ title: '', description: '', content: '' });
const runbookForm = ref({ title: '', description: '', steps: '' });

const submitPlaybook = () => {
    router.post(route('tenant.ttx.playbooks.store'), playbookForm.value, {
        onStart: () => { savingPlaybook.value = true; },
        onSuccess: () => {
            playbookForm.value = { title: '', description: '', content: '' };
            showPlaybookForm.value = false;
        },
        onFinish: () => { savingPlaybook.value = false; },
    });
};

const submitRunbook = () => {
    router.post(route('tenant.ttx.runbooks.store'), runbookForm.value, {
        onStart: () => { savingRunbook.value = true; },
        onSuccess: () => {
            runbookForm.value = { title: '', description: '', steps: '' };
            showRunbookForm.value = false;
        },
        onFinish: () => { savingRunbook.value = false; },
    });
};
</script>

<template>
    <Head title="Playbook Tabletop" />

    <AppLayout title="Playbook Tabletop">
        <main class="fade-in space-y-6">
            <TabletopNav />

            <header class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-wide" style="color: var(--brand-contrast)">Kesiapan respons</p>
                    <h1 class="font-display mt-2 text-2xl font-bold t-ink">Playbook</h1>
                    <p class="mt-2 max-w-2xl text-sm t-muted">Playbook aktif adalah panduan respons organisasi dan prasyarat untuk membuat Session.</p>
                </div>
                <button type="button" class="btn btn-primary min-h-[44px]" :aria-expanded="showPlaybookForm" aria-controls="create-playbook-form" @click="showPlaybookForm = !showPlaybookForm">
                    {{ showPlaybookForm ? 'Tutup Form' : 'Buat Playbook' }}
                </button>
            </header>

            <p v-if="Object.keys(errors).length" class="card badge-danger p-4 text-sm" role="alert">{{ Object.values(errors)[0] }}</p>

            <form v-if="showPlaybookForm" id="create-playbook-form" class="card space-y-4 p-6" :aria-busy="savingPlaybook" @submit.prevent="submitPlaybook">
                <div>
                    <label for="playbook-title" class="text-sm font-medium t-ink">Judul Playbook</label>
                    <input id="playbook-title" v-model="playbookForm.title" type="text" required maxlength="255" placeholder="Contoh: Respons Ransomware" class="input mt-2 min-h-[44px] w-full" :disabled="savingPlaybook" />
                </div>
                <div>
                    <label for="playbook-description" class="text-sm font-medium t-ink">Deskripsi singkat</label>
                    <textarea id="playbook-description" v-model="playbookForm.description" rows="2" class="input mt-2 w-full" :disabled="savingPlaybook"></textarea>
                </div>
                <div>
                    <label for="playbook-content" class="text-sm font-medium t-ink">Prosedur</label>
                    <textarea id="playbook-content" v-model="playbookForm.content" rows="4" placeholder="Satu langkah per baris" class="input mt-2 w-full font-mono" :disabled="savingPlaybook"></textarea>
                </div>
                <button class="btn btn-primary min-h-[44px]" :disabled="savingPlaybook">{{ savingPlaybook ? 'Menyimpan...' : 'Simpan Playbook' }}</button>
            </form>

            <section aria-labelledby="playbook-list-heading">
                <h2 id="playbook-list-heading" class="font-display mb-4 text-lg font-semibold t-ink">Playbook organisasi</h2>
                <div v-if="playbooks.length" class="grid gap-4 md:grid-cols-2">
                    <Link v-for="pb in playbooks" :key="pb.id" :href="route('tenant.ttx.playbooks.show', pb.id)" class="card block min-h-[44px] border-l-4 border-[var(--brand)] p-5 transition duration-150 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-medium t-ink">{{ pb.title }}</h3>
                            <span class="status-active rounded-full px-2 py-0.5 text-xs">Aktif</span>
                        </div>
                        <p class="mt-1 text-sm t-muted">{{ pb.description || 'Tidak ada deskripsi.' }}</p>
                    </Link>
                </div>
                <div v-else class="card">
                    <EmptyState title="Belum ada Playbook aktif" message="Buat Playbook agar organisasi dapat memilih panduan respons saat membuat Session.">
                        <template #action>
                            <button type="button" class="btn btn-primary min-h-[44px]" @click="showPlaybookForm = true">Buat Playbook</button>
                        </template>
                    </EmptyState>
                </div>
            </section>

            <section class="card p-6" aria-labelledby="legacy-runbook-heading">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide t-muted">Kompatibilitas legacy</p>
                        <h2 id="legacy-runbook-heading" class="font-display mt-1 text-lg font-semibold t-ink">Runbook</h2>
                        <p class="mt-1 text-sm t-muted">Data Runbook lama tetap tersedia, tetapi Playbook adalah prasyarat canonical untuk Session baru.</p>
                    </div>
                    <button type="button" class="btn btn-secondary min-h-[44px]" :aria-expanded="showRunbookForm" aria-controls="create-runbook-form" @click="showRunbookForm = !showRunbookForm">{{ showRunbookForm ? 'Tutup Form' : 'Tambah Runbook legacy' }}</button>
                </div>

                <form v-if="showRunbookForm" id="create-runbook-form" class="mt-5 space-y-3 border-t b-line pt-5" :aria-busy="savingRunbook" @submit.prevent="submitRunbook">
                    <input v-model="runbookForm.title" aria-label="Judul Runbook" type="text" required maxlength="255" placeholder="Judul Runbook" class="input min-h-[44px] w-full" :disabled="savingRunbook" />
                    <textarea v-model="runbookForm.description" aria-label="Deskripsi Runbook" rows="2" placeholder="Deskripsi singkat" class="input w-full" :disabled="savingRunbook"></textarea>
                    <textarea v-model="runbookForm.steps" aria-label="Langkah Runbook" rows="4" placeholder="Langkah teknis, satu per baris" class="input w-full font-mono" :disabled="savingRunbook"></textarea>
                    <button class="btn btn-secondary min-h-[44px]" :disabled="savingRunbook">{{ savingRunbook ? 'Menyimpan...' : 'Simpan Runbook' }}</button>
                </form>

                <div v-if="runbooks.length" class="mt-5 grid gap-3 md:grid-cols-2">
                    <Link v-for="rb in runbooks" :key="rb.id" :href="route('tenant.ttx.runbooks.show', rb.id)" class="rounded-xl border b-line p-4 transition duration-150 hover:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                        <h3 class="font-medium t-ink">{{ rb.title }}</h3>
                        <p class="mt-1 text-sm t-muted">{{ rb.description || 'Tidak ada deskripsi.' }}</p>
                    </Link>
                </div>
                <p v-else class="mt-5 text-sm t-muted">Belum ada Runbook legacy.</p>
            </section>
        </main>
    </AppLayout>
</template>
