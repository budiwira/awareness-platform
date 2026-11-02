<script setup>
import { ref } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import AppLayout from "@/Layouts/AppLayout.vue";
import BaseAlert from "@/Components/BaseAlert.vue";
import BaseBadge from "@/Components/BaseBadge.vue";
import EmptyState from "@/Components/EmptyState.vue";

defineProps({
    sessions: { type: Array, required: true },
    ttx_available: { type: Boolean, default: true },
    access_message: { type: String, default: null },
});

const loading = ref(false);
const loadError = ref("");

const statusConfig = {
    draft: { label: "Draft", variant: "draft" },
    ready: { label: "Siap", variant: "ready" },
    in_progress: { label: "Berlangsung", variant: "active" },
    paused: { label: "Dijeda", variant: "paused" },
    debrief: { label: "Debrief", variant: "debrief" },
    completed: { label: "Selesai", variant: "completed" },
    cancelled: { label: "Dibatalkan", variant: "danger" },
};

const formatDate = (value) => value
    ? new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }).format(new Date(value))
    : "Belum dijadwalkan";

function refresh() {
    router.reload({
        only: ["sessions", "ttx_available", "access_message"],
        onStart: () => { loading.value = true; loadError.value = ""; },
        onFinish: () => { loading.value = false; },
        onError: () => { loadError.value = "Daftar Session tidak dapat dimuat. Coba lagi."; },
    });
}
</script>

<template>
    <Head title="Tabletop" />

    <AppLayout title="Session Tabletop Saya">
        <div class="tabletop-page fade-in">
            <header class="tabletop-hero">
                <div>
                    <p class="tabletop-eyebrow">Tabletop Exercise</p>
                    <h1 class="font-display text-2xl font-bold t-ink sm:text-3xl">Session Tabletop Saya</h1>
                    <p class="tabletop-description">Buka Session yang ditugaskan kepada Anda atau tinjau hasil dan timeline yang telah dirilis.</p>
                </div>
                <button type="button" class="btn btn-secondary min-h-[44px] shrink-0" :disabled="loading" @click="refresh">
                    {{ loading ? "Memuat..." : "Muat ulang" }}
                </button>
            </header>

            <section v-if="!ttx_available" class="access-notice" role="status">
                <h2 class="font-display text-lg font-semibold t-ink">Akses Tabletop dijeda</h2>
                <p>{{ access_message }}</p>
            </section>

            <BaseAlert v-if="loadError" variant="danger" title="Gagal Memuat">
                <p>{{ loadError }}</p>
                <button type="button" class="btn btn-secondary mt-3 min-h-[44px]" :disabled="loading" @click="refresh">Coba Lagi</button>
            </BaseAlert>

            <div v-if="loading" class="session-list" role="status" aria-live="polite" aria-label="Memuat daftar Session Tabletop">
                <div v-for="n in 3" :key="n" class="session-card skeleton h-32" />
            </div>

            <div v-else-if="sessions.length" class="session-list" role="list">
                <article
                    v-for="session in sessions"
                    :key="session.id"
                    class="session-card"
                    :data-status="session.status"
                    role="listitem"
                >
                    <div class="session-content">
                        <div class="session-heading">
                            <h2
                                class="font-display text-lg font-semibold t-ink"
                            >
                                {{ session.title }}
                            </h2>
                            <BaseBadge
                                :variant="
                                    statusConfig[session.status]?.variant ??
                                    'neutral'
                                "
                            >
                                <span class="sr-only">Status session: </span>
                                {{
                                    statusConfig[session.status]?.label ??
                                    session.status
                                }}
                            </BaseBadge>
                        </div>
                        <p class="session-role">Exercise: {{ session.scenario }}</p>
                        <p class="session-role">Jadwal informatif: {{ formatDate(session.scheduled_at) }}</p>
                        <p v-if="session.access_available" class="session-role">
                            Tim: {{ session.team_name ?? "Belum ditetapkan" }} ·
                            Fasilitator: {{ session.facilitator_name }}
                        </p>
                        <p v-else class="session-role">Detail runtime disembunyikan sampai akses Tabletop aktif kembali.</p>
                    </div>

                    <Link
                        :href="session.action_url"
                        class="session-action"
                        :class="{
                            'session-action--historical': ['completed', 'cancelled'].includes(session.status),
                        }"
                    >
                        <span>{{ session.action_label }}</span>
                        <svg
                            class="h-4 w-4"
                            aria-hidden="true"
                            fill="none"
                            viewBox="0 0 24 24"
                            stroke="currentColor"
                            stroke-width="2"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                d="M5 12h14m-6-6l6 6-6 6"
                            />
                        </svg>
                    </Link>
                </article>
            </div>

            <EmptyState
                v-else
                title="Belum ada sesi Tabletop"
                message="Session akan muncul setelah Anda ditugaskan pada tim dan Session siap."
            />
        </div>
    </AppLayout>
</template>

<style scoped>
.tabletop-page {
    display: flex;
    flex-direction: column;
    gap: var(--sp-6);
}

.tabletop-hero {
    padding: var(--sp-6);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    background: var(--surface);
}

.tabletop-eyebrow {
    margin: 0 0 var(--sp-1);
    color: var(--muted);
    font-size: 0.75rem;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}

.tabletop-description {
    max-width: 44rem;
    margin: var(--sp-2) 0 0;
    color: var(--muted);
    line-height: 1.6;
}

.session-list {
    display: grid;
    gap: var(--sp-4);
}

.access-notice {
    padding: var(--sp-5);
    border: 1px solid var(--warn);
    border-radius: var(--r-xl);
    background: var(--surface-2);
}

.access-notice p {
    margin: var(--sp-2) 0 0;
    color: var(--muted);
    font-size: 0.875rem;
    line-height: 1.6;
}

.session-card {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-5);
    min-width: 0;
    padding: var(--sp-5);
    border: 1px solid var(--line);
    border-radius: var(--r-xl);
    background: var(--surface);
    box-shadow: var(--shadow-sm);
    overflow: hidden;
}

.session-card::before {
    position: absolute;
    inset: 0 auto 0 0;
    width: 4px;
    background: var(--brand);
    content: "";
}

.session-card[data-status="paused"]::before { background: var(--warn); }
.session-card[data-status="completed"]::before { background: var(--status-completed-fg); }
.session-card[data-status="cancelled"]::before { background: var(--danger); }

.session-content {
    min-width: 0;
}

.session-heading {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    flex-wrap: wrap;
}

.session-role {
    margin: var(--sp-2) 0 0;
    color: var(--muted);
    font-size: 0.875rem;
}

.session-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
    min-height: 44px;
    flex: 0 0 auto;
    padding: var(--sp-2) var(--sp-4);
    border: 1px solid var(--brand);
    border-radius: var(--r-full);
    background: var(--brand);
    color: var(--white);
    font-size: 0.875rem;
    font-weight: 600;
    transition:
        background var(--dur) var(--ease),
        transform var(--dur-fast) var(--ease),
        box-shadow var(--dur) var(--ease);
}

.session-action:hover {
    background: var(--brand-strong);
}

.session-action:focus-visible {
    outline: 2px solid var(--brand);
    outline-offset: 2px;
}

.session-action:active {
    transform: translateY(1px);
}

.session-action--historical {
    border-color: var(--line);
    background: var(--surface-2);
    color: var(--ink);
}

.session-action--historical:hover {
    border-color: var(--brand);
    background: var(--surface);
}

@media (max-width: 640px) {
    .tabletop-hero,
    .session-card {
        padding: var(--sp-4);
    }

    .session-card {
        align-items: stretch;
        flex-direction: column;
    }

    .session-action {
        width: 100%;
    }
}

@media (prefers-reduced-motion: reduce) {
    .session-action {
        transition: none;
    }
}
</style>
