<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import EmptyState from '@/Components/EmptyState.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

const props = defineProps({
    sessions: { type: Array, default: () => [] },
    scenarios: { type: Array, default: () => [] },
    playbooks: { type: Array, default: () => [] },
    ttx_available: { type: Boolean, default: true },
    access_message: { type: String, default: null },
});

const showCreate = ref(false);
const loading = ref(false);
const loadError = ref('');
const search = ref('');
const statusFilter = ref('');
const facilitatorFilter = ref('');
const form = useForm({ exercise_id: '', playbook_id: '', title: '', scheduled_at: '' });
const isEmpty = computed(() => props.sessions.length === 0);
const hasExercises = computed(() => props.scenarios.length > 0);
const hasPlaybooks = computed(() => props.playbooks.length > 0);
const prerequisitesReady = computed(() => hasExercises.value && hasPlaybooks.value);
const statuses = {
    draft: { label: 'Draft', variant: 'draft' },
    ready: { label: 'Siap', variant: 'ready' },
    in_progress: { label: 'Berlangsung', variant: 'active' },
    paused: { label: 'Dijeda', variant: 'paused' },
    debrief: { label: 'Debrief', variant: 'debrief' },
    completed: { label: 'Selesai', variant: 'completed' },
    cancelled: { label: 'Dibatalkan', variant: 'danger' },
};
const facilitators = computed(() => [...new Set(props.sessions.map((session) => session.facilitator_name).filter(Boolean))]
    .sort((left, right) => left.localeCompare(right, 'id')));
const hasFilters = computed(() => search.value.trim() !== '' || statusFilter.value !== '' || facilitatorFilter.value !== '');
const filteredSessions = computed(() => {
    const query = search.value.trim().toLocaleLowerCase('id');
    return props.sessions.filter((session) => {
        const matchesSearch = query === '' || [session.title, session.scenario].some((value) => String(value ?? '').toLocaleLowerCase('id').includes(query));
        return matchesSearch
            && (statusFilter.value === '' || session.status === statusFilter.value)
            && (facilitatorFilter.value === '' || session.facilitator_name === facilitatorFilter.value);
    });
});

const formatDate = (value) => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : 'Belum dijadwalkan';

const createSession = () => form.post(route('tenant.ttx.sessions.store', form.exercise_id));
const clearFilters = () => {
    search.value = '';
    statusFilter.value = '';
    facilitatorFilter.value = '';
};
const refresh = () => router.reload({
    only: ['sessions', 'scenarios', 'playbooks', 'ttx_available', 'access_message'],
    onStart: () => { loading.value = true; loadError.value = ''; },
    onFinish: () => { loading.value = false; },
    onError: () => { loadError.value = 'Daftar Session tidak dapat dimuat. Coba lagi.'; },
});
watch(() => form.exercise_id, (exerciseId) => {
    const scenario = props.scenarios.find((item) => String(item.id) === String(exerciseId));
    form.playbook_id = scenario?.recommended_playbook_id ?? '';
});
</script>

<template>
    <Head title="Sessions Tabletop" />
    <AppLayout title="Sessions Tabletop">
        <div class="runtime-index fade-in space-y-6">
            <TabletopNav />
            <header class="runtime-hero card flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8">
                <div>
                    <p class="runtime-eyebrow">Tabletop Operations</p>
                    <h1 class="font-display mt-2 text-2xl font-bold t-ink sm:text-3xl">Sessions</h1>
                    <p class="mt-2 max-w-2xl text-sm t-muted">Buat Session, siapkan tim dan peserta, lalu fasilitasi Exercise hingga hasil akhir.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-secondary min-h-[44px]" :disabled="loading" @click="refresh">{{ loading ? 'Memuat...' : 'Muat ulang' }}</button>
                    <button v-if="ttx_available" class="btn btn-primary min-h-[44px]" type="button" :aria-expanded="showCreate" aria-controls="create-session-form" @click="showCreate = !showCreate">{{ showCreate ? 'Tutup Form' : 'Buat Session' }}</button>
                </div>
            </header>

            <section v-if="!ttx_available" class="access-notice card p-5" role="status">
                <h2 class="font-display text-lg font-semibold t-ink">Akses Tabletop dijeda</h2>
                <p class="mt-2 text-sm leading-6 t-muted">{{ access_message }}</p>
            </section>

            <BaseAlert v-if="loadError" variant="danger" title="Gagal Memuat">
                <p>{{ loadError }}</p>
                <button type="button" class="btn btn-secondary mt-3 min-h-[44px]" :disabled="loading" @click="refresh">Coba Lagi</button>
            </BaseAlert>

            <form v-if="showCreate" id="create-session-form" class="create-session card grid gap-5 p-6 sm:grid-cols-2 sm:p-8" :aria-busy="form.processing" @submit.prevent="createSession">
                <div class="sm:col-span-2"><p class="runtime-eyebrow">Session baru</p><h2 class="font-display mt-1 text-lg font-bold t-ink">Siapkan ruang latihan</h2><p class="mt-1 text-sm t-muted">Anda otomatis menjadi fasilitator dan menyelesaikan roster sebelum Session dimulai.</p></div>
                <div v-if="!prerequisitesReady" class="sm:col-span-2" role="status" aria-labelledby="session-prerequisites-heading">
                    <h3 id="session-prerequisites-heading" class="font-display font-semibold t-ink">Sebelum membuat Session</h3>
                    <p class="mt-1 text-sm t-muted">Lengkapi setiap prasyarat berikut agar Session dapat dibuat.</p>
                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <div class="prerequisite-card rounded-2xl border p-5" :data-ready="hasExercises">
                            <div class="flex items-start gap-3">
                                <svg class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                <div><h4 class="font-semibold t-ink">Exercise</h4><p class="mt-1 text-sm t-ink">{{ hasExercises ? 'Exercise tersedia untuk dipilih.' : 'Belum ada Exercise yang dapat digunakan.' }}</p></div>
                            </div>
                            <Link v-if="!hasExercises" :href="route('tenant.ttx.scenarios.index')" class="btn btn-secondary mt-4 min-h-[44px] w-full">Lihat Katalog Skenario</Link>
                        </div>
                        <div class="prerequisite-card rounded-2xl border p-5" :data-ready="hasPlaybooks">
                            <div class="flex items-start gap-3">
                                <svg class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg>
                                <div><h4 class="font-semibold t-ink">Playbook</h4><p class="mt-1 text-sm t-ink">{{ hasPlaybooks ? 'Playbook aktif tersedia untuk dipilih.' : 'Belum ada Playbook aktif.' }}</p></div>
                            </div>
                            <Link v-if="!hasPlaybooks" :href="route('tenant.ttx.index')" class="btn btn-secondary mt-4 min-h-[44px] w-full">Buat Playbook</Link>
                        </div>
                    </div>
                    <p class="mt-4 text-sm font-medium t-ink">Tombol “Buat & Siapkan” tersedia setelah Exercise dan Playbook aktif tersedia.</p>
                </div>
                <template v-else>
                    <label class="text-sm font-medium t-ink">Exercise
                        <select v-model="form.exercise_id" required aria-label="Exercise" class="input mt-2 min-h-[44px] w-full" :disabled="form.processing"><option disabled value="">Pilih Exercise</option><option v-for="scenario in scenarios" :key="scenario.id" :value="scenario.id">{{ scenario.title }}</option></select>
                        <span class="mt-1 block text-xs t-muted">Exercise dibuat dari skenario yang dipilih melalui Katalog Skenario.</span>
                        <span v-if="form.errors.exercise_id" class="field-error">{{ form.errors.exercise_id }}</span>
                    </label>
                    <label class="text-sm font-medium t-ink">Playbook
                        <select v-model="form.playbook_id" required aria-label="Playbook" class="input mt-2 min-h-[44px] w-full" :disabled="form.processing"><option disabled value="">Pilih Playbook</option><option v-for="playbook in playbooks" :key="playbook.id" :value="playbook.id">{{ playbook.title }}</option></select>
                        <span class="mt-1 block text-xs t-muted">Playbook adalah panduan respons organisasi yang menjadi referensi Exercise.</span>
                        <span v-if="form.errors.playbook_id" class="field-error">{{ form.errors.playbook_id }}</span>
                    </label>
                    <label class="text-sm font-medium t-ink">Judul Session
                        <input v-model="form.title" required maxlength="255" class="input mt-2 min-h-[44px] w-full" :disabled="form.processing" placeholder="Contoh: Simulasi Respons Insiden Q4" />
                        <span v-if="form.errors.title" class="field-error">{{ form.errors.title }}</span>
                    </label>
                    <label class="text-sm font-medium t-ink">Jadwal
                        <input v-model="form.scheduled_at" type="datetime-local" class="input tabletop-datetime mt-2 min-h-[44px] w-full" :disabled="form.processing" />
                        <span class="mt-1 block text-xs t-muted">Jadwal bersifat informasi. Session dimulai secara manual oleh fasilitator.</span>
                        <span v-if="form.errors.scheduled_at" class="field-error">{{ form.errors.scheduled_at }}</span>
                    </label>
                    <div class="form-actions sm:col-span-2"><button type="button" class="btn btn-secondary min-h-[44px]" :disabled="form.processing" @click="showCreate = false">Batal</button><button class="btn btn-primary min-h-[44px] min-w-36" :disabled="form.processing || !form.exercise_id || !form.playbook_id">{{ form.processing ? 'Membuat...' : 'Buat & Siapkan' }}</button></div>
                </template>
            </form>

            <div v-if="loading" class="session-grid grid gap-4 md:grid-cols-2 xl:grid-cols-3" role="status" aria-live="polite" aria-label="Memuat daftar Session">
                <div v-for="n in 3" :key="n" class="card skeleton h-64" />
            </div>
            <div v-else-if="isEmpty" class="card"><EmptyState title="Belum ada Session" message="Mulai dari Katalog Skenario, buat Exercise organisasi, pastikan Playbook aktif tersedia, lalu buat Session.">
                <template v-if="ttx_available" #action>
                    <Link :href="route('tenant.ttx.scenarios.index')" class="btn btn-secondary min-h-[44px]">Katalog Skenario</Link>
                    <button type="button" class="btn btn-primary min-h-[44px]" @click="showCreate = true">Buat Session</button>
                </template>
            </EmptyState></div>
            <template v-else>
                <section class="session-filters card grid gap-4 p-5 md:grid-cols-3" aria-labelledby="session-filter-heading">
                    <div class="md:col-span-3 flex flex-wrap items-center justify-between gap-3">
                        <div><h2 id="session-filter-heading" class="font-display font-semibold t-ink">Temukan Session</h2><p class="mt-1 text-sm t-muted">Filter lokal tidak mengubah data atau status Session.</p></div>
                        <button v-if="hasFilters" type="button" class="btn btn-secondary min-h-[44px]" @click="clearFilters">Hapus filter</button>
                    </div>
                    <label class="text-sm font-medium t-ink">Cari Session atau Exercise<input v-model="search" type="search" class="input mt-2 min-h-[44px]" placeholder="Ketik judul..." /></label>
                    <label class="text-sm font-medium t-ink">Status<select v-model="statusFilter" class="input mt-2 min-h-[44px]"><option value="">Semua status</option><option v-for="(config, value) in statuses" :key="value" :value="value">{{ config.label }}</option></select></label>
                    <label class="text-sm font-medium t-ink">Fasilitator<select v-model="facilitatorFilter" class="input mt-2 min-h-[44px]"><option value="">Semua fasilitator</option><option v-for="facilitator in facilitators" :key="facilitator" :value="facilitator">{{ facilitator }}</option></select></label>
                </section>
                <div v-if="filteredSessions.length" class="session-grid grid gap-4 md:grid-cols-2 xl:grid-cols-3" role="list">
                <article v-for="session in filteredSessions" :key="session.id" class="runtime-session-card card flex flex-col gap-4 p-5" :data-status="session.status" role="listitem">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0"><h2 class="font-display font-semibold t-ink">{{ session.title }}</h2><p class="mt-1 text-sm t-muted">{{ session.scenario }}</p></div>
                        <BaseBadge :variant="statuses[session.status]?.variant ?? 'neutral'"><span class="sr-only">Status Session: </span>{{ statuses[session.status]?.label ?? session.status }}</BaseBadge>
                    </div>
                    <dl class="session-facts space-y-2 text-sm">
                        <div class="flex justify-between gap-4"><dt class="t-muted">Fasilitator</dt><dd class="text-right t-ink">{{ session.facilitator_name ?? 'Tidak tersedia' }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="t-muted">Jadwal informatif</dt><dd class="text-right t-ink">{{ formatDate(session.scheduled_at) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="t-muted">Tim</dt><dd class="tabular-nums text-right t-ink">{{ session.team_count }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="t-muted">Peserta</dt><dd class="tabular-nums text-right t-ink">{{ session.participant_count }}</dd></div>
                    </dl>
                    <Link v-if="session.access_available" :href="session.action_url" class="btn mt-auto min-h-[44px] w-full" :class="['ready', 'in_progress', 'paused', 'debrief'].includes(session.status) ? 'btn-primary' : 'btn-secondary'">{{ session.action_label }}</Link>
                    <Link v-else :href="session.action_url" class="btn btn-secondary mt-auto min-h-[44px] w-full" aria-label="Lihat status akses Tabletop">Lihat status akses</Link>
                </article>
                </div>
                <div v-else class="card"><EmptyState title="Tidak ada Session yang cocok" message="Ubah atau hapus filter untuk melihat Session lain."><template #action><button type="button" class="btn btn-secondary min-h-[44px]" @click="clearFilters">Hapus filter</button></template></EmptyState></div>
            </template>
        </div>
    </AppLayout>
</template>

<style scoped>
.runtime-hero,.create-session,.runtime-session-card{box-shadow:0 1px 2px color-mix(in srgb,var(--brand) 8%,transparent)}
.runtime-eyebrow{color:var(--brand-contrast);font-size:.75rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
.access-notice{border-color:var(--warn);background:var(--surface-2)}
.field-error{display:block;margin-top:.375rem;color:var(--danger);font-size:.75rem}
.form-actions{display:flex;align-items:center;justify-content:flex-end;gap:.75rem;border-top:1px solid var(--line);padding-top:1.25rem}
.runtime-session-card{position:relative;overflow:hidden;transition:border-color 160ms ease,box-shadow 160ms ease,transform 160ms ease}
.runtime-session-card::before{position:absolute;inset:0 auto 0 0;width:3px;background:var(--line);content:""}
.runtime-session-card[data-status="ready"]::before{background:var(--status-ready-fg)}
.runtime-session-card[data-status="in_progress"]::before{background:var(--status-active-bg)}
.runtime-session-card[data-status="paused"]::before{background:var(--status-paused-fg)}
.runtime-session-card[data-status="debrief"]::before{background:var(--status-debrief-fg)}
.runtime-session-card[data-status="completed"]::before{background:var(--status-completed-fg)}
.runtime-session-card[data-status="cancelled"]::before{background:var(--danger)}
.runtime-session-card:hover{border-color:var(--brand);box-shadow:0 8px 24px color-mix(in srgb,var(--brand) 10%,transparent);transform:translateY(-1px)}
.session-facts{border-top:1px solid var(--line);padding-top:1rem}
.btn:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.btn:disabled{cursor:not-allowed;opacity:.6}
.prerequisite-card{border-color:var(--line);background:var(--surface-2)}
.prerequisite-card svg{color:var(--muted)}
.prerequisite-card[data-ready="true"]{border-color:var(--status-completed-fg)}
.prerequisite-card[data-ready="true"] svg{color:var(--status-completed-fg)}
@media(max-width:639px){.form-actions{align-items:stretch;flex-direction:column-reverse}.form-actions .btn{width:100%}}
@media(prefers-reduced-motion:reduce){.runtime-session-card{transition:none}.runtime-session-card:hover{transform:none}}
</style>
