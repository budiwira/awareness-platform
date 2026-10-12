<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';

const props = defineProps({
    session: { type: Object, required: true },
    message: { type: String, required: true },
    backUrl: { type: String, required: true },
});

const formatDate = (value) => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : 'Belum dijadwalkan';
</script>

<template>
    <Head title="Tabletop tidak tersedia" />
    <AppLayout title="Tabletop">
        <main class="access-unavailable fade-in mx-auto max-w-3xl space-y-6">
            <header class="card p-6 sm:p-8">
                <p class="access-eyebrow text-sm font-semibold uppercase tracking-wide">Tabletop Exercise</p>
                <h1 class="font-display mt-2 text-2xl font-bold t-ink sm:text-3xl">Akses Tabletop tidak tersedia</h1>
                <p class="access-copy mt-3 max-w-2xl text-sm leading-6">{{ message }}</p>
            </header>

            <section class="card space-y-5 p-6" aria-labelledby="session-heading">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="session-heading" class="font-display text-xl font-semibold t-ink">{{ props.session.title }}</h2>
                        <p class="access-copy mt-1 text-sm">{{ props.session.scenario }}</p>
                    </div>
                    <BaseBadge variant="warning">Akses dijeda</BaseBadge>
                </div>
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="access-copy">Status session</dt><dd class="mt-1 font-medium t-ink">{{ props.session.status }}</dd></div>
                    <div><dt class="access-copy">Jadwal</dt><dd class="mt-1 font-medium t-ink">{{ formatDate(props.session.scheduled_at) }}</dd></div>
                </dl>
                <p class="access-preservation rounded-xl border p-4 text-sm">
                    Respons dan progres yang sudah tersimpan tidak berubah. Hubungi pengelola organisasi untuk mengaktifkan kembali akses Tabletop.
                </p>
                <Link :href="backUrl" class="btn btn-primary">Kembali ke daftar session</Link>
            </section>
        </main>
    </AppLayout>
</template>

<style scoped>
.access-copy { color: var(--ink); }
.access-eyebrow { color: var(--ink); }
.access-preservation { border-color: var(--line); background: var(--surface-2); color: var(--ink); }
.access-unavailable :deep(.base-badge--warning) { color: color-mix(in srgb, var(--warning) 62%, var(--ink)); }
.access-unavailable.fade-in { animation-name: access-unavailable-enter; }

@keyframes access-unavailable-enter {
    from { transform: translateY(4px); }
    to { transform: none; }
}
</style>
