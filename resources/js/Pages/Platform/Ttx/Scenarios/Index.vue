<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ scenarios: { type: Array, default: () => [] } });
const page = usePage();
const busyId = ref(null);
const loading = ref(false);
const loadError = ref('');
const errors = computed(() => page.props.errors ?? {});
const statusLabel = { draft: 'Draft', published: 'Terbit', archived: 'Arsip' };
const statusClass = { draft: 'status-draft', published: 'status-published', archived: 'status-archived' };
const formattedDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value)) : '—';

function visit(url) {
    router.visit(url, {
        onStart: () => { loading.value = true; loadError.value = ''; },
        onFinish: () => { loading.value = false; },
        onError: () => { loadError.value = 'Halaman tidak dapat dimuat. Coba lagi.'; },
    });
}

function archiveScenario(item) {
    busyId.value = item.id;
    router.post(route('platform.ttx.scenarios.archive', item.id), {}, {
        preserveScroll: true,
        onFinish: () => { busyId.value = null; },
    });
}

function createDraft(item) {
    busyId.value = item.id;
    router.post(route('platform.ttx.scenarios.draft.create', item.id), {}, {
        preserveScroll: true,
        onSuccess: () => visit(route('platform.ttx.scenarios.edit', item.id)),
        onFinish: () => { busyId.value = null; },
    });
}
</script>

<template>
    <Head title="Katalog Skenario Tabletop" />
    <AppLayout title="Katalog Skenario Tabletop">
        <main class="scenario-catalog fade-in space-y-6">
            <header class="scenario-hero card flex flex-col gap-6 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8">
                <div>
                    <p class="catalog-eyebrow text-xs font-semibold uppercase tracking-[0.12em]">Katalog Platform</p>
                    <h1 class="font-display mt-2 text-2xl leading-tight t-ink sm:text-[1.75rem]">Skenario Tabletop</h1>
                    <p class="catalog-secondary mt-2 max-w-2xl text-sm leading-6">Tulis dan terbitkan template yang tersedia di Katalog Skenario Tenant Admin untuk membuat Exercise organisasi.</p>
                </div>
                <Link :href="route('platform.ttx.scenarios.create')" class="btn action-primary min-h-[44px] shrink-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)] focus-visible:ring-offset-2 active:translate-y-px">Buat Skenario</Link>
            </header>

            <p v-if="loadError || Object.keys(errors).length" role="alert" class="card p-4 text-sm badge-danger">{{ loadError || Object.values(errors)[0] }}</p>
            <div v-if="loading" class="grid gap-5 md:grid-cols-2 xl:grid-cols-3" role="status" aria-label="Memuat skenario">
                <div v-for="n in 3" :key="n" class="scenario-card card skeleton h-64" />
            </div>
            <div v-else-if="props.scenarios.length" class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                <article v-for="item in props.scenarios" :key="item.id" class="scenario-card card flex min-h-64 flex-col gap-4 p-5 sm:p-6">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="font-display min-w-0 text-lg leading-6 t-ink">{{ item.title }}</h2>
                        <span class="badge shrink-0" :class="statusClass[item.status]">{{ statusLabel[item.status] }}</span>
                    </div>
                    <div class="catalog-secondary text-sm">
                        <span class="sr-only">Capability: </span>{{ (item.capability_codes ?? []).join(', ') || 'Belum ada capability' }}
                    </div>
                    <div class="flex flex-wrap gap-x-4 gap-y-2 text-xs">
                        <span v-if="item.published_revision_number" class="revision-meta"><span class="revision-dot status-published" aria-hidden="true" />Revision terbit {{ item.published_revision_number }}</span>
                        <span v-if="item.draft_revision_number" class="revision-meta"><span class="revision-dot status-draft" aria-hidden="true" />Draft revision {{ item.draft_revision_number }}</span>
                        <span v-if="!item.published_revision_number && !item.draft_revision_number" class="revision-meta">Belum ada revision</span>
                    </div>
                    <div class="catalog-tertiary mt-auto flex items-center justify-between gap-3 text-xs">
                        <span>Diperbarui</span>
                        <time :datetime="item.updated_at">{{ formattedDate(item.updated_at) }}</time>
                    </div>
                    <div class="scenario-actions flex flex-wrap gap-2 border-t b-line pt-4">
                        <button type="button" class="btn btn-secondary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)] active:translate-y-px" @click="visit(route('platform.ttx.scenarios.edit', item.id))">{{ item.status === 'archived' ? 'Lihat riwayat' : item.draft_revision_number ? 'Lanjutkan edit' : 'Kelola' }}</button>
                        <button v-if="item.status === 'published' && !item.draft_revision_number" type="button" class="btn action-primary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)] active:translate-y-px" :disabled="busyId === item.id" @click="createDraft(item)">{{ busyId === item.id ? 'Membuat draft...' : 'Buat Draft' }}</button>
                        <button v-if="item.status !== 'archived'" type="button" class="btn btn-secondary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--nav-active-bg)] active:translate-y-px" :disabled="busyId === item.id" @click="archiveScenario(item)">{{ busyId === item.id ? 'Memproses...' : 'Arsipkan' }}</button>
                    </div>
                </article>
            </div>
            <div v-else class="scenario-empty card"><EmptyState title="Belum ada skenario" message="Buat draft skenario pertama untuk memulai katalog Tabletop." /></div>
        </main>
    </AppLayout>
</template>

<style scoped>
.scenario-hero,
.scenario-card,
.scenario-empty {
    box-shadow: 0 1px 2px color-mix(in srgb, var(--nav-active-bg) 8%, transparent);
}

.scenario-card:hover {
    border-color: var(--line);
    transform: none;
}

.catalog-eyebrow {
    color: var(--nav-hover-text);
}

.catalog-secondary,
.revision-meta {
    color: var(--secondary-text);
}

.catalog-tertiary {
    color: var(--secondary-text);
}

.revision-meta {
    display: inline-flex;
    align-items: center;
    gap: .375rem;
}

.revision-dot {
    width: .5rem;
    height: .5rem;
    flex: 0 0 auto;
    border-radius: 999px;
}

.scenario-actions .btn:disabled {
    cursor: not-allowed;
    opacity: .6;
}

@media (max-width: 420px) {
    .scenario-actions .btn {
        flex: 1 1 100%;
    }
}
</style>
