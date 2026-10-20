<script setup>
import { Head, Link, useForm } from "@inertiajs/vue3";
import AppLayout from "@/Layouts/AppLayout.vue";

const props = defineProps({ event: { type: Object, default: null } });
const toLocal = (value) => {
    if (!value) return "";
    const date = new Date(value);
    const offset = date.getTimezoneOffset() * 60000;
    return new Date(date.getTime() - offset).toISOString().slice(0, 16);
};
const form = useForm({
    title: props.event?.title ?? "",
    description: props.event?.description ?? "",
    mode: props.event?.mode ?? "individual",
    starts_at: toLocal(props.event?.starts_at),
    ends_at: toLocal(props.event?.ends_at),
});
const submit = () => {
    form.transform((data) => ({
        ...data,
        starts_at: new Date(data.starts_at).toISOString(),
        ends_at: new Date(data.ends_at).toISOString(),
    }));
    const options = { preserveScroll: true };
    props.event
        ? form.put(route("tenant.ctf.events.update", props.event.id), options)
        : form.post(route("tenant.ctf.events.store"), options);
};
</script>

<template>
    <Head :title="event ? 'Edit CTF Event' : 'Buat CTF Event'" />
    <AppLayout :title="event ? 'Edit CTF Event' : 'Buat CTF Event'">
        <main class="fade-in mx-auto max-w-3xl space-y-6">
            <header class="card p-6 sm:p-8">
                <p
                    class="text-sm font-semibold uppercase tracking-wider text-[var(--brand)]"
                >
                    Event management
                </p>
                <h1 class="mt-2 font-display text-3xl font-bold t-ink">
                    {{ event ? "Edit Event draft" : "Buat Event draft" }}
                </h1>
                <p class="mt-2 t-muted">
                    Status, tenant, actor, dan lifecycle ditentukan oleh server.
                </p>
            </header>
            <form
                class="card space-y-6 p-6 sm:p-8"
                :aria-busy="form.processing"
                @submit.prevent="submit"
            >
                <div
                    v-if="Object.keys(form.errors).length"
                    class="badge-danger rounded-xl border p-4"
                    role="alert"
                >
                    <p class="font-semibold">Periksa kembali isian Event.</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
                        <li v-for="message in form.errors" :key="message">
                            {{ message }}
                        </li>
                    </ul>
                </div>
                <div>
                    <label
                        for="event-title"
                        class="mb-2 block text-sm font-semibold t-ink"
                        >Judul</label
                    ><input
                        id="event-title"
                        v-model="form.title"
                        class="input w-full"
                        required
                        maxlength="255"
                        autocomplete="off"
                    />
                    <p
                        v-if="form.errors.title"
                        class="mt-2 text-sm text-[var(--danger)]"
                    >
                        {{ form.errors.title }}
                    </p>
                </div>
                <div>
                    <label
                        for="event-description"
                        class="mb-2 block text-sm font-semibold t-ink"
                        >Deskripsi
                        <span class="font-normal t-muted"
                            >(opsional)</span
                        ></label
                    ><textarea
                        id="event-description"
                        v-model="form.description"
                        class="input min-h-28 w-full"
                        maxlength="5000"
                    />
                </div>
                <fieldset>
                    <legend class="mb-3 text-sm font-semibold t-ink">
                        Mode
                    </legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label
                            v-for="option in [
                                {
                                    value: 'individual',
                                    label: 'Individual',
                                    text: 'Setiap learner memiliki skor sendiri.',
                                },
                                {
                                    value: 'team',
                                    label: 'Team',
                                    text: 'Skor dihitung untuk Team.',
                                },
                            ]"
                            :key="option.value"
                            class="card flex cursor-pointer gap-3 p-4 transition duration-150 hover:shadow-md focus-within:ring-2 focus-within:ring-[var(--brand)] active:translate-y-px"
                            ><input
                                v-model="form.mode"
                                type="radio"
                                name="mode"
                                :value="option.value"
                                class="mt-1"
                            /><span
                                ><span class="block font-semibold t-ink">{{
                                    option.label
                                }}</span
                                ><span class="text-sm t-muted">{{
                                    option.text
                                }}</span></span
                            ></label
                        >
                    </div>
                </fieldset>
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <label
                            for="starts-at"
                            class="mb-2 block text-sm font-semibold t-ink"
                            >Mulai</label
                        ><input
                            id="starts-at"
                            v-model="form.starts_at"
                            type="datetime-local"
                            class="input w-full"
                            required
                        />
                    </div>
                    <div>
                        <label
                            for="ends-at"
                            class="mb-2 block text-sm font-semibold t-ink"
                            >Selesai</label
                        ><input
                            id="ends-at"
                            v-model="form.ends_at"
                            type="datetime-local"
                            class="input w-full"
                            required
                        />
                    </div>
                </div>
                <div
                    class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end"
                >
                    <Link
                        :href="
                            event
                                ? route('tenant.ctf.events.show', event.id)
                                : route('tenant.ctf.events.index')
                        "
                        class="btn btn-secondary min-h-[44px]"
                        >Batal</Link
                    ><button
                        type="submit"
                        class="btn btn-primary min-h-[44px]"
                        :disabled="form.processing"
                    >
                        {{
                            form.processing
                                ? "Menyimpan…"
                                : event
                                  ? "Simpan perubahan"
                                  : "Buat Event draft"
                        }}
                    </button>
                </div>
            </form>
        </main>
    </AppLayout>
</template>
