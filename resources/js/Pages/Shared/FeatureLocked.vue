<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { Link } from '@inertiajs/vue3';

defineProps({
  title: String,
  feature: String,
  message: String,
  cta: String,
});
</script>

<template>
  <AppLayout>
    <main class="min-h-[60vh] flex items-center justify-center px-4 fade-in">
      <section class="card max-w-lg w-full p-6 text-center sm:p-10" aria-labelledby="feature-locked-title">
        <div class="locked-icon" aria-hidden="true">
          <svg class="w-10 h-10" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
          </svg>
        </div>

        <div class="mt-6 space-y-2">
          <h1 id="feature-locked-title" class="text-2xl font-display font-bold t-ink">
            {{ title || feature || 'Fitur Tidak Tersedia' }}
          </h1>
          <p class="t-muted">
            {{ message }}
          </p>
        </div>

        <div class="mt-6 flex flex-col items-center gap-3">
          <Link
            :href="route('dashboard')"
            class="btn btn-primary min-w-56"
          >
            Kembali ke Dashboard
          </Link>
          <p class="text-sm t-muted">
            {{ cta }}
          </p>
        </div>
      </section>
    </main>
  </AppLayout>
</template>

<style scoped>
.locked-icon{width:5rem;height:5rem;display:inline-flex;align-items:center;justify-content:center;border-radius:1rem;background:var(--warn-bg);color:var(--warn)}
</style>
