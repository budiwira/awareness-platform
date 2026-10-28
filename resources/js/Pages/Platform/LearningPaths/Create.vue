<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';

const form = useForm({ code: '', name: '', description: '' });
const submit = () => form.post(route('platform.learning-paths.store'));
</script>

<template>
    <Head title="Buat Learning Path" />
    <AppLayout title="Buat Learning Path"><main class="fade-in mx-auto max-w-4xl space-y-6"><header class="card p-6 sm:p-8"><Link :href="route('platform.learning-paths.index')" class="inline-flex min-h-11 items-center gap-2 rounded-xl text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"><svg aria-hidden="true" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6"/></svg>Kembali ke Learning Paths</Link><p class="mt-4 text-sm font-semibold uppercase tracking-wide t-muted">Detail</p><h1 class="font-display mt-2 text-3xl t-ink">Buat Learning Path</h1><p class="mt-2 text-sm leading-6 t-muted">Mulai dengan identitas stabil. Course dan status aktivasi dikelola setelah Draft dibuat.</p></header><form class="card p-6 sm:p-8" @submit.prevent="submit"><div class="grid gap-5"><BaseInput id="path-code" v-model="form.code" label="Kode stabil" hint="Huruf kecil, angka, dan tanda hubung. Kode tidak dapat diubah." :error="form.errors.code" required /><BaseInput id="path-name" v-model="form.name" label="Nama Path" :error="form.errors.name" required /><BaseTextarea id="path-description" v-model="form.description" label="Deskripsi" :rows="5" :error="form.errors.description" /></div><div class="mt-8 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><Link :href="route('platform.learning-paths.index')" class="inline-flex min-h-11 items-center justify-center rounded-full px-5 font-semibold t-muted transition hover:bg-[var(--surface-2)] hover:t-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">Batal</Link><BaseButton type="submit" :loading="form.processing">{{ form.processing ? 'Membuat…' : 'Buat Draft' }}</BaseButton></div></form></main></AppLayout>
</template>
