<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({
  campaignTitle: String,
  remedialAssigned: Boolean,
});
</script>

<template>
  <Head title="Pelatihan Keamanan" />

  <main class="teaching-page fade-in">
    <div class="teaching-shell">
      <header class="text-center space-y-4">
        <div class="warning-icon" aria-hidden="true">
          <svg class="w-10 h-10" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
          </svg>
        </div>
        <h1 class="text-3xl font-display font-bold t-ink">Ini Adalah Simulasi Keamanan</h1>
        <p class="mx-auto max-w-xl text-lg t-muted">
          Anda baru saja mengklik tautan dalam email simulasi phishing dari organisasi Anda.
        </p>
        <p v-if="campaignTitle" class="campaign-context">Kampanye: {{ campaignTitle }}</p>
      </header>

      <section class="card teaching-card space-y-6" aria-labelledby="warning-signs-heading">
        <div>
          <h2 id="warning-signs-heading" class="text-xl font-semibold t-ink mb-4">Tanda-tanda Phishing pada Email Ini:</h2>
          <ol class="space-y-4">
            <li class="flex gap-4">
              <span class="warning-number" aria-hidden="true">1</span>
              <div class="flex-1">
                <h3 class="font-medium t-ink mb-1">Pengirim Mencurigakan</h3>
                <p class="text-sm t-muted">Email phishing sering menyamar sebagai pengirim resmi, tetapi alamat email sebenarnya berbeda.</p>
              </div>
            </li>
            <li class="flex gap-4">
              <span class="warning-number" aria-hidden="true">2</span>
              <div class="flex-1">
                <h3 class="font-medium t-ink mb-1">Urgensi Berlebihan</h3>
                <p class="text-sm t-muted">Pesan yang memaksa Anda bertindak cepat, seperti ancaman akun diblokir, adalah taktik umum phishing.</p>
              </div>
            </li>
            <li class="flex gap-4">
              <span class="warning-number" aria-hidden="true">3</span>
              <div class="flex-1">
                <h3 class="font-medium t-ink mb-1">Tautan Mencurigakan</h3>
                <p class="text-sm t-muted">Periksa URL sebelum diklik. Arahkan kursor ke tautan tanpa mengklik untuk melihat tujuan sebenarnya.</p>
              </div>
            </li>
          </ol>
        </div>

        <div class="border-t border-divider pt-6">
          <h2 class="font-semibold t-ink mb-3">Tips Melindungi Diri:</h2>
          <ul class="space-y-2 text-sm t-muted">
            <li v-for="tip in [
              'Verifikasi pengirim melalui saluran resmi sebelum mengklik tautan',
              'Jangan pernah memberikan password atau data sensitif melalui email',
              'Laporkan email mencurigakan ke tim IT segera',
            ]" :key="tip" class="flex items-start gap-2">
              <svg class="success-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              <span>{{ tip }}</span>
            </li>
          </ul>
        </div>
      </section>

      <aside v-if="remedialAssigned" class="remedial-card" aria-labelledby="remedial-heading">
        <div class="flex gap-3">
          <svg class="w-6 h-6 flex-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
          </svg>
          <div>
            <h2 id="remedial-heading" class="font-semibold mb-1">Pelatihan Tambahan Tersedia</h2>
            <p class="text-sm">Pelatihan tambahan telah ditugaskan untuk membantu Anda mengenali phishing. Periksa dashboard pembelajaran Anda.</p>
          </div>
        </div>
      </aside>

      <div class="text-center space-y-3">
        <button type="button" class="acknowledge-button" @click="() => window.close()">Saya Mengerti</button>
        <p class="text-sm t-muted">Simulasi ini merupakan bagian dari program pelatihan keamanan organisasi Anda.</p>
      </div>
    </div>
  </main>
</template>

<style scoped>
.teaching-page{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:3rem 1rem;background:var(--bg);color:var(--ink)}
.teaching-shell{width:min(100%,42rem);display:flex;flex-direction:column;gap:2rem}
.warning-icon{width:5rem;height:5rem;display:inline-flex;align-items:center;justify-content:center;border-radius:1rem;background:var(--danger-bg);color:var(--danger)}
.campaign-context{display:inline-flex;min-height:2rem;align-items:center;padding:.25rem .75rem;border:1px solid var(--line);border-radius:var(--r-full);background:var(--surface);color:var(--muted);font-size:.75rem;font-weight:600}
.teaching-card{padding:clamp(1.25rem,4vw,2rem)}
.warning-number{width:2rem;height:2rem;flex:none;display:flex;align-items:center;justify-content:center;border-radius:999px;background:var(--danger-bg);color:var(--danger);font-weight:700}
.success-icon{width:1.25rem;height:1.25rem;flex:none;margin-top:.125rem;color:var(--ok)}
.remedial-card{padding:1.5rem;border:2px solid var(--brand);border-radius:var(--r-card);background:var(--brand-soft);color:var(--brand-contrast)}
.acknowledge-button{min-width:10rem;min-height:44px;display:inline-flex;align-items:center;justify-content:center;padding:.65rem 1.5rem;border-radius:var(--r-full);background:var(--action-primary);color:var(--action-primary-text);font-weight:600;transition:background .18s ease,box-shadow .18s ease,transform .15s ease}
.acknowledge-button:hover{background:var(--action-primary-hover);box-shadow:var(--glow)}
.acknowledge-button:focus-visible{outline:2px solid var(--brand);outline-offset:3px}
.acknowledge-button:active{transform:translateY(1px)}
@media (prefers-reduced-motion:reduce){.acknowledge-button{transition:none}}
</style>
