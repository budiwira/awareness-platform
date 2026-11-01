<script setup>
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, ref } from "vue";
import AppLayout from "@/Layouts/AppLayout.vue";
import EmptyState from "@/Components/EmptyState.vue";

defineProps({ events: { type: Array, required: true } });

const page = usePage();
const loading = ref(false);
const navigationError = ref("");
const stopStart = router.on("start", () => {
    loading.value = true;
    navigationError.value = "";
});
const stopFinish = router.on("finish", (event) => {
    loading.value = false;
    if (!event.detail.visit.completed && !event.detail.visit.interrupted) {
        navigationError.value = "Daftar Event belum berhasil dimuat ulang.";
    }
});
onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});
const loadError = computed(() => navigationError.value || page.props.errors?.load || "");
const refresh = () => router.reload({ only: ["events"] });
const statuses = {
    draft: ["Draft", "badge-neutral"],
    scheduled: ["Terjadwal", "chip-brand"],
    active: ["Aktif", "badge-success"],
    completed: ["Selesai", "badge-neutral"],
    cancelled: ["Dibatalkan", "badge-danger"],
};
const modes = { individual: "Individual", team: "Team" };
const action = (status) =>
    ({
        draft: "Edit",
        scheduled: "Lihat",
        active: "Monitor",
        completed: "Lihat Hasil",
        cancelled: "Lihat Riwayat",
    })[status];
const formatDate = (value) =>
    new Intl.DateTimeFormat("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    }).format(new Date(value));
</script>

<template>
    <Head title="CTF Events" />
    <AppLayout title="CTF Events">
        <main class="fade-in mx-auto max-w-7xl space-y-6">
            <header
                class="card flex flex-col gap-5 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8"
            >
                <div>
                    <p
                        class="text-sm font-semibold uppercase tracking-wider text-[var(--brand)]"
                    >
                        Kompetisi tenant
                    </p>
                    <h1 class="mt-2 font-display text-3xl font-bold t-ink">
                        Tenant CTF Events
                    </h1>
                    <p class="mt-2 max-w-2xl t-muted">
                        Kelola kompetisi individual dan Team dengan penilaian
                        server-authoritative.
                    </p>
                </div>
                <Link
                    :href="route('tenant.ctf.events.create')"
                    class="btn btn-primary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px"
                    >Buat Event</Link
                >
            </header>

            <div v-if="loadError" class="card flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <div><p class="font-semibold t-ink">Event tidak dapat dimuat</p><p class="mt-1 text-sm t-muted">{{ loadError }}</p></div>
                <button type="button" class="btn btn-secondary min-h-[44px]" @click="refresh">Coba lagi</button>
            </div>
            <div
                v-else-if="loading"
                class="grid gap-4"
                aria-label="Memuat Event"
                aria-live="polite"
            >
                <div v-for="n in 3" :key="n" class="card p-6">
                    <div class="skeleton h-6 w-56" />
                    <div class="mt-4 skeleton h-16 w-full" />
                </div>
            </div>
            <section
                v-else-if="events.length"
                class="card overflow-hidden"
                aria-labelledby="event-list-title"
            >
                <h2 id="event-list-title" class="sr-only">Daftar Event</h2>
                <div class="hidden overflow-x-auto md:block">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b b-line text-left t-muted">
                                <th class="px-5 py-4">Event</th>
                                <th class="px-5 py-4">Mode</th>
                                <th class="px-5 py-4">Status</th>
                                <th class="px-5 py-4">Jadwal</th>
                                <th class="px-5 py-4 text-right">Challenge</th>
                                <th class="px-5 py-4 text-right">
                                    Participant
                                </th>
                                <th class="px-5 py-4 text-right">Team</th>
                                <th class="px-5 py-4 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="event in events"
                                :key="event.id"
                                class="border-b b-line last:border-0"
                            >
                                <td class="px-5 py-4 font-semibold t-ink">
                                    {{ event.title }}
                                </td>
                                <td class="px-5 py-4">
                                    {{ modes[event.mode] }}
                                </td>
                                <td class="px-5 py-4">
                                    <span
                                        class="badge"
                                        :class="statuses[event.status][1]"
                                        >{{ statuses[event.status][0] }}</span
                                    >
                                </td>
                                <td class="px-5 py-4">
                                    <span class="block">{{
                                        formatDate(event.starts_at)
                                    }}</span
                                    ><span class="text-xs t-muted"
                                        >hingga
                                        {{ formatDate(event.ends_at) }}</span
                                    >
                                </td>
                                <td class="px-5 py-4 text-right tabular-nums">
                                    {{ event.challenge_count }}
                                </td>
                                <td class="px-5 py-4 text-right tabular-nums">
                                    {{ event.participant_count }}
                                </td>
                                <td class="px-5 py-4 text-right tabular-nums">
                                    {{ event.team_count ?? "—" }}
                                </td>
                                <td class="px-5 py-4 text-right">
                                    <Link
                                        :href="
                                            event.status === 'draft'
                                                ? route(
                                                      'tenant.ctf.events.edit',
                                                      event.id,
                                                  )
                                                : route(
                                                      'tenant.ctf.events.show',
                                                      event.id,
                                                  )
                                        "
                                        class="btn btn-secondary min-h-[44px]"
                                        >{{ action(event.status) }}</Link
                                    >
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="divide-y b-line md:hidden">
                    <article
                        v-for="event in events"
                        :key="event.id"
                        class="space-y-4 p-5"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <h2 class="font-display text-lg font-bold t-ink">
                                {{ event.title }}
                            </h2>
                            <span
                                class="badge shrink-0"
                                :class="statuses[event.status][1]"
                                >{{ statuses[event.status][0] }}</span
                            >
                        </div>
                        <dl class="grid grid-cols-2 gap-3 text-sm">
                            <div>
                                <dt class="t-muted">Mode</dt>
                                <dd class="font-medium">
                                    {{ modes[event.mode] }}
                                </dd>
                            </div>
                            <div>
                                <dt class="t-muted">Mulai</dt>
                                <dd class="font-medium">
                                    {{ formatDate(event.starts_at) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="t-muted">Challenge</dt>
                                <dd>{{ event.challenge_count }}</dd>
                            </div>
                            <div>
                                <dt class="t-muted">Participant</dt>
                                <dd>{{ event.participant_count }}</dd>
                            </div>
                        </dl>
                        <Link
                            :href="
                                event.status === 'draft'
                                    ? route('tenant.ctf.events.edit', event.id)
                                    : route('tenant.ctf.events.show', event.id)
                            "
                            class="btn btn-secondary min-h-[44px] w-full"
                            >{{ action(event.status) }}</Link
                        >
                    </article>
                </div>
            </section>
            <div v-else class="card">
                <EmptyState
                    title="Belum ada CTF Event"
                    message="Buat Event draft pertama untuk memilih Challenge dan menyusun roster."
                    ><template #action
                        ><Link
                            :href="route('tenant.ctf.events.create')"
                            class="btn btn-primary min-h-[44px]"
                            >Buat Event</Link
                        ></template
                    ></EmptyState
                >
            </div>
        </main>
    </AppLayout>
</template>
