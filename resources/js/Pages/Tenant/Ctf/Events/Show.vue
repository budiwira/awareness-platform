<script setup>
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import { computed, reactive, ref } from "vue";
import AppLayout from "@/Layouts/AppLayout.vue";
import EmptyState from "@/Components/EmptyState.vue";

const props = defineProps({
    event: { type: Object, required: true },
    eligible_challenges: { type: Array, required: true },
    eligible_learners: { type: Array, required: true },
    leaderboard: { type: Object, default: null },
    server_now: { type: String, required: true },
});
const page = usePage();
const statuses = {
    draft: ["Draft", "badge-neutral"],
    scheduled: ["Terjadwal", "chip-brand"],
    active: ["Aktif", "badge-success"],
    completed: ["Selesai", "badge-neutral"],
    cancelled: ["Dibatalkan", "badge-danger"],
};
const modeLabel = computed(() =>
    props.event.mode === "team" ? "Team" : "Individual",
);
const isDraft = computed(() => props.event.status === "draft");
const rosterMutable = computed(
    () =>
        isDraft.value ||
        (props.event.status === "scheduled" &&
            new Date(props.server_now) < new Date(props.event.starts_at)),
);
const missingScheduleRequirements = computed(() => {
    const requirements = [];

    if (!props.event.challenges.length) {
        requirements.push("Tambahkan minimal 1 Challenge.");
    }

    if (!props.event.participants.length) {
        requirements.push("Tambahkan minimal 1 Participant.");
    }

    if (props.event.mode === "team" && props.event.participants.length) {
        const assignedParticipantIds = new Set(
            props.event.teams.flatMap((team) => team.participant_ids),
        );
        const compositionAppearsComplete =
            props.event.teams.length > 0 &&
            props.event.teams.every(
                (team) => team.participant_ids.length > 0,
            ) &&
            props.event.participants.every((participant) =>
                assignedParticipantIds.has(participant.id),
            );

        if (!compositionAppearsComplete) {
            requirements.push(
                "Tempatkan setiap Participant ke Team yang memiliki anggota.",
            );
        }
    }

    return requirements;
});
const scheduleReady = computed(
    () => missingScheduleRequirements.value.length === 0,
);
const scheduledWithZeroScores = computed(
    () =>
        props.event.status === "scheduled" &&
        Boolean(props.leaderboard?.entries?.length) &&
        props.leaderboard.entries.every(
            (entry) =>
                Number(entry.total_points) === 0 &&
                Number(entry.challenges_solved) === 0,
        ),
);
const processing = ref("");
const challengeForm = useForm({ challenge_id: "" });
const participantForm = useForm({ user_id: "", team_id: "" });
const teamForm = useForm({ name: "" });
const cancelForm = useForm({ reason: "" });
const teamNames = reactive(
    Object.fromEntries(props.event.teams.map((team) => [team.id, team.name])),
);
const formatDate = (value) =>
    value
        ? new Intl.DateTimeFormat("id-ID", {
              day: "numeric",
              month: "short",
              year: "numeric",
              hour: "2-digit",
              minute: "2-digit",
          }).format(new Date(value))
        : "—";
const firstError = computed(
    () => Object.values(page.props.errors ?? {})[0] ?? null,
);
const mutate = (method, url, data = {}, key = "action") => {
    processing.value = key;
    router.visit(url, {
        method,
        data,
        preserveScroll: true,
        onFinish: () => {
            processing.value = "";
        },
    });
};
const addChallenge = () =>
    challengeForm.post(
        route("tenant.ctf.events.challenges.store", props.event.id),
        { preserveScroll: true, onSuccess: () => challengeForm.reset() },
    );
const addParticipant = () =>
    participantForm.post(
        route("tenant.ctf.events.participants.store", props.event.id),
        { preserveScroll: true, onSuccess: () => participantForm.reset() },
    );
const createTeam = () =>
    teamForm.post(route("tenant.ctf.events.teams.store", props.event.id), {
        preserveScroll: true,
        onSuccess: () => teamForm.reset(),
    });
const cancelEvent = () =>
    cancelForm.post(route("tenant.ctf.events.cancel", props.event.id), {
        preserveScroll: true,
        onSuccess: () => cancelForm.reset(),
    });
const reorder = (index, delta) => {
    const order = props.event.challenges.map((item) => item.id);
    [order[index], order[index + delta]] = [order[index + delta], order[index]];
    mutate(
        "put",
        route("tenant.ctf.events.challenges.reorder", props.event.id),
        { challenge_order: order },
        "reorder",
    );
};
</script>

<template>
    <Head :title="event.title" />
    <AppLayout title="Kelola CTF Event">
        <main class="fade-in mx-auto max-w-7xl space-y-6">
            <header class="card p-6 sm:p-8">
                <div
                    class="flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between"
                >
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="badge"
                                :class="statuses[event.status][1]"
                                >{{ statuses[event.status][0] }}</span
                            ><span class="badge badge-neutral">{{
                                modeLabel
                            }}</span>
                        </div>
                        <h1 class="mt-3 font-display text-3xl font-bold t-ink">
                            {{ event.title }}
                        </h1>
                        <p
                            v-if="event.description"
                            class="mt-2 max-w-3xl t-muted"
                        >
                            {{ event.description }}
                        </p>
                        <p
                            v-if="event.status === 'cancelled'"
                            class="mt-3 rounded-xl badge-danger p-3"
                        >
                            <strong>Alasan pembatalan:</strong>
                            {{ event.cancellation_reason }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <Link
                            :href="route('tenant.ctf.events.index')"
                            class="btn btn-secondary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px"
                            >Kembali</Link
                        ><Link
                            :href="route('tenant.ctf.events.analytics', event.id)"
                            class="btn btn-primary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px"
                        >
                            <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V9m5 10V5m5 14v-7m5 7V3" /></svg>
                            Analytics
                        </Link><Link
                            v-if="isDraft"
                            :href="route('tenant.ctf.events.edit', event.id)"
                            class="btn btn-secondary min-h-[44px] focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px"
                            >Edit Draft</Link
                        >
                    </div>
                </div>
                <dl
                    class="mt-6 grid gap-4 border-t b-line pt-5 sm:grid-cols-2 lg:grid-cols-5"
                >
                    <div>
                        <dt
                            class="text-xs font-semibold uppercase tracking-wider t-muted"
                        >
                            Mulai
                        </dt>
                        <dd class="mt-1 font-medium t-ink">
                            {{ formatDate(event.starts_at) }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs font-semibold uppercase tracking-wider t-muted"
                        >
                            Selesai
                        </dt>
                        <dd class="mt-1 font-medium t-ink">
                            {{ formatDate(event.ends_at) }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs font-semibold uppercase tracking-wider t-muted"
                        >
                            Challenge
                        </dt>
                        <dd
                            class="mt-1 text-right font-semibold tabular-nums t-ink"
                        >
                            {{ event.challenge_count }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs font-semibold uppercase tracking-wider t-muted"
                        >
                            Participant
                        </dt>
                        <dd
                            class="mt-1 text-right font-semibold tabular-nums t-ink"
                        >
                            {{ event.participant_count }}
                        </dd>
                    </div>
                    <div v-if="event.mode === 'team'">
                        <dt
                            class="text-xs font-semibold uppercase tracking-wider t-muted"
                        >
                            Team
                        </dt>
                        <dd
                            class="mt-1 text-right font-semibold tabular-nums t-ink"
                        >
                            {{ event.team_count }}
                        </dd>
                    </div>
                </dl>
            </header>

            <div
                v-if="event.status === 'scheduled'"
                class="flex items-start gap-3 rounded-2xl border b-line bg-surface2 p-4 text-sm t-ink"
                role="note"
                aria-label="Ketentuan Event terjadwal"
            >
                <svg
                    class="mt-0.5 h-5 w-5 shrink-0 text-[var(--brand)]"
                    aria-hidden="true"
                    fill="none"
                    viewBox="0 0 24 24"
                    stroke="currentColor"
                    stroke-width="2"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 11v5m0-8h.01" />
                </svg>
                <p>
                    Konfigurasi Challenge terkunci setelah Event dijadwalkan.
                    Roster dan Team masih dapat diubah sebelum Event mulai
                    selama invariant server tetap valid. Waktu server dan
                    lifecycle tetap menjadi acuan.
                </p>
            </div>

            <div v-if="firstError" class="card badge-danger p-5" role="alert">
                <p class="font-semibold">Tindakan tidak dapat diproses</p>
                <p class="mt-1 text-sm">{{ firstError }}</p>
            </div>

            <section
                class="card p-6 sm:p-8"
                aria-labelledby="challenge-heading"
            >
                <div
                    class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div>
                        <h2
                            id="challenge-heading"
                            class="font-display text-2xl font-bold t-ink"
                        >
                            Challenge
                        </h2>
                        <p class="mt-1 text-sm t-muted">
                            Snapshot poin dikunci oleh server dari Published
                            Version saat Challenge ditambahkan.
                        </p>
                    </div>
                </div>
                <form
                    v-if="isDraft && eligible_challenges.length"
                    class="mt-5 flex flex-col gap-3 sm:flex-row"
                    @submit.prevent="addChallenge"
                >
                    <div class="flex-1">
                        <label for="challenge" class="sr-only"
                            >Pilih Challenge</label
                        ><select
                            id="challenge"
                            v-model="challengeForm.challenge_id"
                            class="input w-full"
                            required
                        >
                            <option value="" disabled>
                                Pilih Challenge eligible
                            </option>
                            <option
                                v-for="item in eligible_challenges"
                                :key="item.id"
                                :value="item.id"
                            >
                                {{ item.title }} — {{ item.category }} ·
                                {{ item.difficulty }} · {{ item.points }} poin
                            </option>
                        </select>
                    </div>
                    <button
                        class="btn btn-primary min-h-[44px]"
                        :disabled="challengeForm.processing"
                    >
                        {{
                            challengeForm.processing
                                ? "Menambahkan…"
                                : "Tambah Challenge"
                        }}
                    </button>
                </form>
                <div
                    v-if="event.challenges.length"
                    class="mt-5 divide-y b-line"
                >
                    <article
                        v-for="(item, index) in event.challenges"
                        :key="item.id"
                        class="flex flex-col gap-4 py-4 sm:flex-row sm:items-center"
                    >
                        <div class="flex min-w-0 flex-1 gap-3">
                            <span
                                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-surface2 font-bold"
                                >{{ item.position }}</span
                            >
                            <div>
                                <h3 class="font-semibold t-ink">
                                    {{ item.title }}
                                </h3>
                                <p class="text-sm t-muted">
                                    {{ item.category }} ·
                                    {{ item.difficulty }} ·
                                    {{ item.points }} poin
                                </p>
                            </div>
                        </div>
                        <div v-if="isDraft" class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="btn btn-secondary min-h-[44px]"
                                :disabled="
                                    index === 0 || processing === 'reorder'
                                "
                                :aria-label="`Naikkan ${item.title}`"
                                @click="reorder(index, -1)"
                            >
                                Naik</button
                            ><button
                                type="button"
                                class="btn btn-secondary min-h-[44px]"
                                :disabled="
                                    index === event.challenges.length - 1 ||
                                    processing === 'reorder'
                                "
                                :aria-label="`Turunkan ${item.title}`"
                                @click="reorder(index, 1)"
                            >
                                Turun</button
                            ><button
                                type="button"
                                class="btn min-h-[44px] badge-danger"
                                :disabled="
                                    processing === `challenge-${item.id}`
                                "
                                @click="
                                    mutate(
                                        'delete',
                                        route(
                                            'tenant.ctf.events.challenges.destroy',
                                            [event.id, item.id],
                                        ),
                                        {},
                                        `challenge-${item.id}`,
                                    )
                                "
                            >
                                Hapus
                            </button>
                        </div>
                    </article>
                </div>
                <EmptyState
                    v-else
                    title="Belum ada Challenge"
                    message="Tambahkan minimal satu Challenge sebelum menjadwalkan Event."
                />
            </section>

            <section
                class="card p-6 sm:p-8"
                aria-labelledby="participant-heading"
            >
                <h2
                    id="participant-heading"
                    class="font-display text-2xl font-bold t-ink"
                >
                    Participant
                </h2>
                <p class="mt-1 text-sm t-muted">
                    Hanya learner aktif dalam tenant ini yang memiliki akses
                    CTF.
                </p>
                <form
                    v-if="rosterMutable && eligible_learners.length"
                    class="mt-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,14rem)_auto]"
                    @submit.prevent="addParticipant"
                >
                    <div>
                        <label for="learner" class="sr-only"
                            >Pilih learner</label
                        ><select
                            id="learner"
                            v-model="participantForm.user_id"
                            class="input w-full"
                            required
                        >
                            <option value="" disabled>Pilih learner</option>
                            <option
                                v-for="learner in eligible_learners"
                                :key="learner.id"
                                :value="learner.id"
                            >
                                {{ learner.name }} — {{ learner.email }}
                            </option>
                        </select>
                    </div>
                    <div v-if="event.mode === 'team'">
                        <label for="participant-team" class="sr-only"
                            >Pilih Team</label
                        ><select
                            id="participant-team"
                            v-model="participantForm.team_id"
                            class="input w-full"
                            :required="event.status === 'scheduled'"
                        >
                            <option value="">
                                {{
                                    event.status === "scheduled"
                                        ? "Pilih Team"
                                        : "Belum ditentukan"
                                }}
                            </option>
                            <option
                                v-for="team in event.teams"
                                :key="team.id"
                                :value="team.id"
                            >
                                {{ team.name }}
                            </option>
                        </select>
                    </div>
                    <button
                        class="btn btn-primary min-h-[44px]"
                        :disabled="participantForm.processing"
                    >
                        {{
                            participantForm.processing
                                ? "Menambahkan…"
                                : "Tambah Participant"
                        }}
                    </button>
                </form>
                <div
                    v-if="event.participants.length"
                    class="mt-5 divide-y b-line"
                >
                    <article
                        v-for="participant in event.participants"
                        :key="participant.id"
                        class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center"
                    >
                        <div class="min-w-0 flex-1">
                            <h3 class="font-semibold t-ink">
                                {{ participant.name }}
                            </h3>
                            <p class="truncate text-sm t-muted">
                                {{ participant.email }}
                            </p>
                        </div>
                        <select
                            v-if="
                                event.mode === 'team' &&
                                rosterMutable &&
                                event.teams.length
                            "
                            :value="participant.team_id ?? ''"
                            class="input min-h-[44px] sm:w-52"
                            :aria-label="`Team untuk ${participant.name}`"
                            @change="
                                mutate(
                                    'put',
                                    route(
                                        'tenant.ctf.events.participants.team',
                                        [event.id, participant.id],
                                    ),
                                    { team_id: Number($event.target.value) },
                                    `participant-${participant.id}`,
                                )
                            "
                        >
                            <option value="" disabled>Belum ada Team</option>
                            <option
                                v-for="team in event.teams"
                                :key="team.id"
                                :value="team.id"
                            >
                                {{ team.name }}
                            </option></select
                        ><span
                            v-else-if="event.mode === 'team'"
                            class="badge badge-neutral"
                            >{{
                                event.teams.find(
                                    (team) => team.id === participant.team_id,
                                )?.name ?? "Belum ada Team"
                            }}</span
                        ><button
                            v-if="rosterMutable"
                            type="button"
                            class="btn min-h-[44px] badge-danger"
                            :disabled="
                                processing === `remove-${participant.id}`
                            "
                            @click="
                                mutate(
                                    'delete',
                                    route(
                                        'tenant.ctf.events.participants.destroy',
                                        [event.id, participant.id],
                                    ),
                                    {},
                                    `remove-${participant.id}`,
                                )
                            "
                        >
                            Hapus
                        </button>
                    </article>
                </div>
                <EmptyState
                    v-else
                    title="Roster masih kosong"
                    message="Tambahkan minimal satu participant sebelum menjadwalkan Event."
                />
            </section>

            <section
                v-if="event.mode === 'team'"
                class="card p-6 sm:p-8"
                aria-labelledby="team-heading"
            >
                <h2
                    id="team-heading"
                    class="font-display text-2xl font-bold t-ink"
                >
                    Team
                </h2>
                <p class="mt-1 text-sm t-muted">
                    Event terjadwal harus menjaga setiap participant tepat dalam
                    satu Team dan tidak memiliki Team kosong.
                </p>
                <form
                    v-if="rosterMutable"
                    class="mt-5 flex flex-col gap-3 sm:flex-row"
                    @submit.prevent="createTeam"
                >
                    <div class="flex-1">
                        <label for="team-name" class="sr-only">Nama Team</label
                        ><input
                            id="team-name"
                            v-model="teamForm.name"
                            class="input w-full"
                            placeholder="Nama Team"
                            required
                            maxlength="120"
                        />
                    </div>
                    <button
                        class="btn btn-primary min-h-[44px]"
                        :disabled="teamForm.processing"
                    >
                        {{ teamForm.processing ? "Membuat…" : "Buat Team" }}
                    </button>
                </form>
                <div
                    v-if="event.teams.length"
                    class="mt-5 grid gap-4 lg:grid-cols-2"
                >
                    <article
                        v-for="team in event.teams"
                        :key="team.id"
                        class="rounded-2xl border b-line p-5"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-display text-lg font-bold t-ink">
                                {{ team.name }}
                            </h3>
                            <span class="badge badge-neutral"
                                >{{ team.participant_ids.length }} anggota</span
                            >
                        </div>
                        <ul class="mt-4 space-y-2 text-sm">
                            <li
                                v-for="participantId in team.participant_ids"
                                :key="participantId"
                            >
                                {{
                                    event.participants.find(
                                        (item) => item.id === participantId,
                                    )?.name
                                }}
                            </li>
                            <li
                                v-if="!team.participant_ids.length"
                                class="t-muted"
                            >
                                Belum ada anggota
                            </li>
                        </ul>
                        <form
                            v-if="rosterMutable"
                            class="mt-4 flex flex-col gap-2 sm:flex-row"
                            @submit.prevent="
                                mutate(
                                    'put',
                                    route('tenant.ctf.events.teams.update', [
                                        event.id,
                                        team.id,
                                    ]),
                                    { name: teamNames[team.id] },
                                    `team-${team.id}`,
                                )
                            "
                        >
                            <label :for="`team-name-${team.id}`" class="sr-only"
                                >Nama baru untuk {{ team.name }}</label
                            ><input
                                :id="`team-name-${team.id}`"
                                v-model="teamNames[team.id]"
                                class="input min-h-[44px] min-w-0 flex-1"
                                required
                                maxlength="120"
                            /><button
                                type="submit"
                                class="btn btn-secondary min-h-[44px]"
                            >
                                Simpan nama</button
                            ><button
                                type="button"
                                class="btn min-h-[44px] badge-danger"
                                @click="
                                    mutate(
                                        'delete',
                                        route(
                                            'tenant.ctf.events.teams.destroy',
                                            [event.id, team.id],
                                        ),
                                        {},
                                        `team-${team.id}`,
                                    )
                                "
                            >
                                Hapus Team
                            </button>
                        </form>
                    </article>
                </div>
                <EmptyState
                    v-else
                    title="Belum ada Team"
                    message="Buat Team lalu tempatkan setiap participant sebelum penjadwalan."
                />
            </section>

            <section
                v-if="isDraft"
                class="card p-6 sm:p-8"
                aria-labelledby="schedule-heading"
            >
                <h2
                    id="schedule-heading"
                    class="font-display text-2xl font-bold t-ink"
                >
                    Jadwalkan Event
                </h2>
                <p class="mt-2 t-muted">
                    Penjadwalan mengunci konfigurasi Challenge. Roster dan Team
                    tetap dapat berubah sebelum waktu mulai selama seluruh
                    invariant tetap valid.
                </p>
                <dl class="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-sm t-muted">Mode</dt>
                        <dd class="font-semibold">{{ modeLabel }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm t-muted">Challenge</dt>
                        <dd class="font-semibold">
                            {{ event.challenge_count }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm t-muted">Participant</dt>
                        <dd class="font-semibold">
                            {{ event.participant_count }}
                        </dd>
                    </div>
                    <div v-if="event.mode === 'team'">
                        <dt class="text-sm t-muted">Team</dt>
                        <dd class="font-semibold">{{ event.team_count }}</dd>
                    </div>
                </dl>
                <div
                    v-if="missingScheduleRequirements.length"
                    id="schedule-readiness"
                    class="mt-5 rounded-2xl border b-line bg-surface2 p-4"
                    role="status"
                >
                    <p class="font-semibold t-ink">
                        Lengkapi sebelum menjadwalkan
                    </p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm t-muted">
                        <li
                            v-for="requirement in missingScheduleRequirements"
                            :key="requirement"
                        >
                            {{ requirement }}
                        </li>
                    </ul>
                </div>
                <button
                    type="button"
                    class="btn btn-primary mt-6 min-h-[44px]"
                    :disabled="processing === 'schedule' || !scheduleReady"
                    :aria-describedby="
                        scheduleReady ? undefined : 'schedule-readiness'
                    "
                    @click="
                        mutate(
                            'post',
                            route('tenant.ctf.events.schedule', event.id),
                            {},
                            'schedule',
                        )
                    "
                >
                    {{
                        processing === "schedule"
                            ? "Menjadwalkan…"
                            : "Konfirmasi dan jadwalkan"
                    }}
                </button>
            </section>

            <section
                v-if="leaderboard"
                class="card overflow-hidden"
                aria-labelledby="leaderboard-heading"
            >
                <div class="p-6 sm:p-8">
                    <h2
                        id="leaderboard-heading"
                        class="font-display text-2xl font-bold t-ink"
                    >
                        Leaderboard
                    </h2>
                    <p class="mt-1 text-sm t-muted">
                        Peringkat dan poin dihitung oleh projection server.
                        Baris tanpa skor tetap ditampilkan.
                    </p>
                    <p
                        v-if="scheduledWithZeroScores"
                        class="mt-3 rounded-xl border b-line bg-surface2 px-4 py-3 text-sm t-ink"
                        role="note"
                    >
                        Event belum dimulai. Standing akan diperbarui setelah
                        Event aktif.
                    </p>
                </div>
                <div v-if="leaderboard.entries.length" class="overflow-x-auto">
                    <table class="w-full min-w-[560px] text-sm">
                        <thead>
                            <tr class="border-y b-line text-left t-muted">
                                <th class="px-5 py-4 text-right">Peringkat</th>
                                <th class="px-5 py-4">
                                    {{
                                        event.mode === "team"
                                            ? "Team"
                                            : "Learner"
                                    }}
                                </th>
                                <th class="px-5 py-4 text-right">Poin</th>
                                <th class="px-5 py-4 text-right">
                                    Challenge selesai
                                </th>
                                <th class="px-5 py-4">Terakhir selesai</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="entry in leaderboard.entries"
                                :key="entry.participant_id ?? entry.team_id"
                                class="border-b b-line last:border-0"
                            >
                                <td
                                    class="px-5 py-4 text-right font-semibold tabular-nums"
                                >
                                    {{ entry.rank }}
                                </td>
                                <td class="px-5 py-4 font-medium">
                                    {{ entry.display_name ?? entry.team_name }}
                                </td>
                                <td class="px-5 py-4 text-right tabular-nums">
                                    {{ entry.total_points }}
                                </td>
                                <td class="px-5 py-4 text-right tabular-nums">
                                    {{ entry.challenges_solved }}
                                </td>
                                <td class="px-5 py-4">
                                    {{ formatDate(entry.last_solved_at) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <EmptyState
                    v-else
                    title="Leaderboard belum memiliki baris"
                    message="Participant atau Team akan muncul setelah roster tersedia."
                />
            </section>

            <section
                v-if="!['completed', 'cancelled'].includes(event.status)"
                class="card border-[var(--danger)] p-6 sm:p-8"
                aria-labelledby="cancel-heading"
            >
                <h2
                    id="cancel-heading"
                    class="font-display text-xl font-bold t-ink"
                >
                    Batalkan Event
                </h2>
                <p class="mt-2 text-sm t-muted">
                    Pembatalan tidak menghapus Challenge, roster, Team, hasil,
                    atau leaderboard historis.
                </p>
                <form
                    class="mt-4 flex flex-col gap-3 sm:flex-row"
                    @submit.prevent="cancelEvent"
                >
                    <div class="flex-1">
                        <label for="cancel-reason" class="sr-only"
                            >Alasan pembatalan</label
                        ><input
                            id="cancel-reason"
                            v-model="cancelForm.reason"
                            class="input w-full"
                            placeholder="Alasan pembatalan"
                            required
                            maxlength="1000"
                        />
                    </div>
                    <button
                        class="btn min-h-[44px] badge-danger"
                        :disabled="cancelForm.processing"
                    >
                        {{
                            cancelForm.processing
                                ? "Membatalkan…"
                                : "Batalkan Event"
                        }}
                    </button>
                </form>
            </section>
        </main>
    </AppLayout>
</template>
