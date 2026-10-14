<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

const props = defineProps({ playbooks: { type: Array, default: () => [] }, runbooks: { type: Array, default: () => [] } });

const showPlaybookForm = ref(false);
const showRunbookForm = ref(false);
const activePlaybooks = computed(() => props.playbooks.filter((playbook) => playbook.is_active));
const inactivePlaybooks = computed(() => props.playbooks.filter((playbook) => !playbook.is_active));
const requestId = () => crypto.randomUUID();
const playbookForm = useForm({ request_id: requestId(), title: '', description: '', content: '' });
const runbookForm = useForm({ title: '', description: '', steps: '' });

const submitPlaybook = () => {
    if (playbookForm.processing) return;

    playbookForm.post(route('tenant.ttx.playbooks.store'), {
        preserveScroll: true,
        onSuccess: () => {
            playbookForm.reset('title', 'description', 'content');
            playbookForm.request_id = requestId();
            showPlaybookForm.value = false;
        },
    });
};

const submitRunbook = () => {
    if (runbookForm.processing) return;

    runbookForm.post(route('tenant.ttx.runbooks.store'), {
        preserveScroll: true,
        onSuccess: () => {
            runbookForm.reset();
            showRunbookForm.value = false;
        },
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

            <form v-if="showPlaybookForm" id="create-playbook-form" class="card space-y-5 p-6" :aria-busy="playbookForm.processing" @submit.prevent="submitPlaybook">
                <div>
                    <label for="playbook-title" class="text-sm font-medium t-ink">Judul Playbook</label>
                    <p id="playbook-title-help" class="mt-1 text-xs t-muted">Gunakan nama yang mudah dikenali saat membuat Session.</p>
                    <input id="playbook-title" v-model="playbookForm.title" type="text" required maxlength="255" autocomplete="off" placeholder="Contoh: Respons Ransomware" class="input mt-2 min-h-[44px] w-full" :disabled="playbookForm.processing" :aria-invalid="playbookForm.errors.title ? 'true' : undefined" :aria-describedby="playbookForm.errors.title ? 'playbook-title-help playbook-title-error' : 'playbook-title-help'" />
                    <p v-if="playbookForm.errors.title" id="playbook-title-error" class="mt-2 text-sm text-danger" role="alert">{{ playbookForm.errors.title }}</p>
                </div>
                <div>
                    <label for="playbook-description" class="text-sm font-medium t-ink">Deskripsi singkat</label>
                    <textarea id="playbook-description" v-model="playbookForm.description" rows="2" maxlength="2000" class="input mt-2 w-full" :disabled="playbookForm.processing" :aria-invalid="playbookForm.errors.description ? 'true' : undefined" :aria-describedby="playbookForm.errors.description ? 'playbook-description-error' : undefined"></textarea>
                    <p v-if="playbookForm.errors.description" id="playbook-description-error" class="mt-2 text-sm text-danger" role="alert">{{ playbookForm.errors.description }}</p>
                </div>
                <div>
                    <label for="playbook-content" class="text-sm font-medium t-ink">Prosedur</label>
                    <p id="playbook-content-help" class="mt-1 text-xs t-muted">Tuliskan panduan respons generik. Struktur phase terkelola yang sudah ada tetap dipertahankan.</p>
                    <textarea id="playbook-content" v-model="playbookForm.content" rows="5" maxlength="20000" placeholder="Contoh: Validasi insiden, lakukan containment, dan koordinasikan pemulihan." class="input mt-2 w-full font-mono" :disabled="playbookForm.processing" :aria-invalid="playbookForm.errors.content ? 'true' : undefined" :aria-describedby="playbookForm.errors.content ? 'playbook-content-help playbook-content-error' : 'playbook-content-help'"></textarea>
                    <p v-if="playbookForm.errors.content" id="playbook-content-error" class="mt-2 text-sm text-danger" role="alert">{{ playbookForm.errors.content }}</p>
                </div>
                <div class="flex flex-wrap gap-3">
                    <button class="btn btn-primary min-h-[44px]" :disabled="playbookForm.processing">{{ playbookForm.processing ? 'Menyimpan...' : 'Simpan Playbook' }}</button>
                    <button type="button" class="btn btn-secondary min-h-[44px]" :disabled="playbookForm.processing" @click="showPlaybookForm = false">Batal</button>
                </div>
            </form>

            <section aria-labelledby="playbook-list-heading">
                <h2 id="playbook-list-heading" class="font-display mb-4 text-lg font-semibold t-ink">Playbook organisasi</h2>
                <div v-if="playbooks.length" class="space-y-6">
                    <div v-if="activePlaybooks.length">
                        <h3 class="mb-3 text-sm font-semibold t-ink">Aktif</h3>
                        <div class="grid gap-4 md:grid-cols-2">
                            <Link v-for="playbook in activePlaybooks" :key="playbook.id" :href="route('tenant.ttx.playbooks.show', playbook.id)" class="card block min-h-[44px] border-l-4 border-[var(--brand)] p-5 transition duration-150 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                                <div class="flex items-center justify-between gap-3"><h4 class="font-medium t-ink">{{ playbook.title }}</h4><span class="badge chip-brand border">Aktif</span></div>
                                <p class="mt-2 text-sm t-muted">{{ playbook.description || 'Tidak ada deskripsi.' }}</p>
                            </Link>
                        </div>
                    </div>
                    <div v-if="inactivePlaybooks.length">
                        <h3 class="mb-3 text-sm font-semibold t-muted">Nonaktif</h3>
                        <div class="grid gap-4 md:grid-cols-2">
                            <Link v-for="playbook in inactivePlaybooks" :key="playbook.id" :href="route('tenant.ttx.playbooks.show', playbook.id)" class="card block min-h-[44px] border-l-4 b-line p-5 opacity-90 transition duration-150 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                                <div class="flex items-center justify-between gap-3"><h4 class="font-medium t-ink">{{ playbook.title }}</h4><span class="badge border b-line t-muted">Nonaktif</span></div>
                                <p class="mt-2 text-sm t-muted">{{ playbook.description || 'Tidak ada deskripsi.' }}</p>
                            </Link>
                        </div>
                    </div>
                </div>
                <div v-else class="card">
                    <EmptyState title="Belum ada Playbook" message="Buat panduan respons organisasi agar dapat dipilih saat membuat Session.">
                        <template #action><button type="button" class="btn btn-primary min-h-[44px]" @click="showPlaybookForm = true">Buat Playbook</button></template>
                    </EmptyState>
                </div>
            </section>

            <section class="card p-6" aria-labelledby="legacy-runbook-heading">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide t-muted">Kompatibilitas Runbook lama</p>
                        <h2 id="legacy-runbook-heading" class="font-display mt-1 text-lg font-semibold t-ink">Arsip Runbook legacy</h2>
                        <p class="mt-1 text-sm t-muted">Runbook lama tetap dapat dibuka untuk kebutuhan kompatibilitas. Playbook adalah jalur current dan prasyarat Session baru.</p>
                    </div>
                    <button type="button" class="btn btn-secondary min-h-[44px]" :aria-expanded="showRunbookForm" aria-controls="create-runbook-form" @click="showRunbookForm = !showRunbookForm">{{ showRunbookForm ? 'Tutup Form' : 'Tambah Runbook legacy' }}</button>
                </div>

                <form v-if="showRunbookForm" id="create-runbook-form" class="mt-5 space-y-3 border-t b-line pt-5" :aria-busy="runbookForm.processing" @submit.prevent="submitRunbook">
                    <label for="runbook-title" class="text-sm font-medium t-ink">Judul Runbook legacy</label>
                    <input id="runbook-title" v-model="runbookForm.title" type="text" required maxlength="255" class="input min-h-[44px] w-full" :disabled="runbookForm.processing" />
                    <label for="runbook-description" class="text-sm font-medium t-ink">Deskripsi Runbook</label>
                    <textarea id="runbook-description" v-model="runbookForm.description" rows="2" class="input w-full" :disabled="runbookForm.processing"></textarea>
                    <label for="runbook-steps" class="text-sm font-medium t-ink">Langkah Runbook</label>
                    <textarea id="runbook-steps" v-model="runbookForm.steps" rows="4" class="input w-full font-mono" :disabled="runbookForm.processing"></textarea>
                    <button class="btn btn-secondary min-h-[44px]" :disabled="runbookForm.processing">{{ runbookForm.processing ? 'Menyimpan...' : 'Simpan Runbook legacy' }}</button>
                </form>

                <div v-if="runbooks.length" class="mt-5 grid gap-3 md:grid-cols-2">
                    <Link v-for="runbook in runbooks" :key="runbook.id" :href="route('tenant.ttx.runbooks.show', runbook.id)" class="rounded-xl border b-line p-4 transition duration-150 hover:bg-surface2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                        <h3 class="font-medium t-ink">{{ runbook.title }}</h3>
                        <p class="mt-1 text-sm t-muted">{{ runbook.description || 'Tidak ada deskripsi.' }}</p>
                    </Link>
                </div>
                <p v-else class="mt-5 text-sm t-muted">Tidak ada arsip Runbook legacy.</p>
            </section>
        </main>
    </AppLayout>
</template>
