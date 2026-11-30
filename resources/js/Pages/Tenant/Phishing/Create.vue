<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';

defineProps({
  readOnlyMessage: String,
});
</script>

<template>
  <Head title="Kampanye Phishing Hanya-Baca" />

  <AppLayout title="Kampanye Phishing Hanya-Baca">
    <main class="mx-auto max-w-3xl space-y-6 fade-in">
      <section class="card space-y-5 p-6 sm:p-8" aria-labelledby="phishing-read-only-title">
        <div>
          <p class="text-sm font-semibold uppercase tracking-wide t-brand">Portfolio v1.0</p>
          <h1 id="phishing-read-only-title" class="mt-2 font-display text-2xl font-semibold t-ink">Pembuatan kampanye tidak tersedia</h1>
          <p class="mt-2 text-sm leading-6 t-muted">{{ readOnlyMessage }}</p>
        </div>
        <BaseAlert variant="info" title="Catatan historis tetap tersedia">
          Kembali ke daftar kampanye untuk meninjau informasi, target, dan analitik yang telah tersimpan.
        </BaseAlert>
        <Link :href="route('tenant.phishing.index')" class="btn btn-primary">Kembali ke riwayat kampanye</Link>
      </section>
    </main>
  </AppLayout>
</template>
