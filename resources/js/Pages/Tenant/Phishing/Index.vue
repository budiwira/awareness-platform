<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseBadge } from '@/Components';

defineProps({
  campaigns: Array,
});

const statusVariant = (status) => ({
  draft: 'draft',
  running: 'active',
  completed: 'completed',
}[status] ?? 'neutral');
</script>

<template>
  <Head title="Simulasi Phishing" />
  
  <AppLayout title="Simulasi Phishing">
    <div class="space-y-6 fade-in">
      <p class="max-w-3xl t-muted">
        Tinjau kampanye phishing yang telah tercatat untuk kebutuhan historis dan pelaporan organisasi.
      </p>

      <BaseAlert variant="info" title="Kampanye phishing hanya-baca">
        Pembuatan dan pengiriman kampanye baru telah dinonaktifkan. Catatan, target, dan analitik kampanye yang sudah ada tetap tersedia.
      </BaseAlert>

      <div v-if="campaigns.length === 0" class="card"><EmptyState title="Belum ada catatan kampanye" message="Organisasi ini belum memiliki kampanye phishing historis untuk ditinjau." /></div>

      <div v-else class="grid gap-4">
        <Link 
          v-for="c in campaigns" 
          :key="c.id" 
          :href="route('tenant.phishing.show', c.id)"
          class="campaign-card card p-5 sm:p-6"
        >
          <div class="flex items-start justify-between gap-4">
            <div class="space-y-2 flex-1">
              <div class="flex flex-wrap items-center gap-3">
                <h3 class="text-lg font-semibold t-ink">{{ c.title }}</h3>
                <BaseBadge :variant="statusVariant(c.status)">
                  {{ c.status === 'draft' ? 'Draft' : c.status === 'running' ? 'Berjalan' : 'Selesai' }}
                </BaseBadge>
              </div>
              <dl class="grid gap-1 text-sm t-muted sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:gap-4">
                <div><dt class="sr-only">Pengirim</dt><dd>Pengirim: {{ c.sender_name }}</dd></div>
                <div><dt class="sr-only">Subjek</dt><dd>Subjek: {{ c.subject }}</dd></div>
                <div><dt class="sr-only">Jumlah target</dt><dd class="tabular-nums sm:text-right">{{ c.targets_count }} target</dd></div>
              </dl>
              <div class="text-xs t-muted">
                Dibuat oleh {{ c.creator.name }} • {{ new Date(c.created_at).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) }}
              </div>
            </div>
            <svg class="w-5 h-5 t-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
            </svg>
          </div>
        </Link>
      </div>
    </div>
  </AppLayout>
</template>

<style scoped>
.campaign-card{display:block;transition:box-shadow .18s ease,border-color .18s ease,transform .15s ease}
.campaign-card:hover{border-color:var(--brand);box-shadow:var(--glow)}
.campaign-card:focus-visible{outline:2px solid var(--brand);outline-offset:3px}
.campaign-card:active{transform:translateY(1px)}
@media (prefers-reduced-motion:reduce){.campaign-card{transition:none}}
</style>
