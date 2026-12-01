<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({
  campaign: Object,
  targets: Array,
  stats: Object,
});

const campaignBadge = { draft: 'draft', running: 'active', completed: 'completed' };

const targetStatus = (target) => {
  if (props.campaign.status === 'draft') {
    return target.status === 'clicked'
      ? { label: 'Status tersimpan: clicked', variant: 'neutral' }
      : { label: 'Belum dikirim', variant: 'neutral' };
  }
  if (target.status === 'clicked' && target.clicked_at) return { label: 'Diklik', variant: 'danger' };
  if (target.status === 'clicked') return { label: 'Klik tanpa bukti waktu', variant: 'neutral' };
  if (target.status === 'sent') return { label: 'Status tersimpan: sent', variant: 'neutral' };
  return { label: target.status, variant: 'neutral' };
};

const formatDate = (iso) => {
  if (!iso) return '-';
  const d = new Date(iso);
  return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
};
</script>

<template>
  <Head :title="campaign.title" />
  
  <AppLayout :title="campaign.title">
    <div class="space-y-6 fade-in">
      <div class="flex flex-col items-start gap-4 sm:flex-row sm:justify-between">
        <div>
          <Link
            :href="route('tenant.phishing.index')" 
            class="back-link mb-3"
          >
            <svg class="w-4 h-4 mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
            </svg>
            Kembali
          </Link>
          <div class="flex items-center gap-3">
            <BaseBadge :variant="campaignBadge[campaign.status] ?? 'neutral'">
              {{ campaign.status === 'draft' ? 'Draft' : campaign.status === 'running' ? 'Berjalan' : 'Selesai' }}
            </BaseBadge>
          </div>
        </div>
      </div>

      <BaseAlert v-if="campaign.status === 'draft'" variant="info" title="Draft historis hanya-baca">
        Draft ini dipertahankan sebagai catatan historis dan tidak dapat dikirim. Status target tidak dianggap sebagai bukti pengiriman.
      </BaseAlert>
      <BaseAlert v-else variant="info" title="Kampanye historis hanya-baca">
        Informasi, target, dan analitik berikut ditampilkan tanpa mengubah bukti kampanye yang tersimpan.
      </BaseAlert>

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div class="card p-6 space-y-2">
          <div class="text-sm t-muted">Total Target</div>
          <div class="text-3xl font-display font-bold t-ink">{{ stats.total }}</div>
        </div>
        <div class="card p-6 space-y-2">
          <div class="text-sm t-muted">Klik Tercatat</div>
          <div class="text-3xl font-display font-bold t-ink">{{ stats.recorded_clicks }}</div>
          <div class="text-xs t-muted">Status clicked dengan bukti waktu pada kampanye non-draft</div>
        </div>
      </div>

      <div class="card p-6 space-y-4">
        <h2 class="text-lg font-semibold t-ink">Preview Email</h2>
        <p class="text-sm t-muted">Course remediasi: <span class="font-medium t-ink">{{ campaign.remediation_course ?? 'Belum dikonfigurasi' }}</span></p>
        <div class="space-y-3 p-4 rounded-lg bg-surface-elevated">
          <div class="text-sm">
            <span class="t-muted">Dari:</span> 
            <span class="t-ink font-medium ml-2">{{ campaign.sender_name }}</span>
          </div>
          <div class="text-sm">
            <span class="t-muted">Subjek:</span> 
            <span class="t-ink font-medium ml-2">{{ campaign.subject }}</span>
          </div>
          <div class="border-t border-divider pt-3 text-sm t-ink whitespace-pre-wrap font-mono">{{ campaign.body_template }}</div>
        </div>
      </div>

      <div class="card p-6 space-y-4">
        <h2 class="text-lg font-semibold t-ink">Target ({{ targets.length }})</h2>
        <BaseTableContainer v-if="targets.length" aria-label="Target kampanye phishing">
          <table class="w-full">
            <thead class="border-b border-divider">
              <tr class="text-left text-sm t-muted">
                <th class="pb-3 font-medium">Nama</th>
                <th class="pb-3 font-medium">Email</th>
                <th class="pb-3 font-medium text-center">Status</th>
                <th class="pb-3 font-medium text-right">Waktu Klik</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-divider">
              <tr v-for="t in targets" :key="t.id" class="text-sm">
                <td class="py-3 t-ink">{{ t.user_name }}</td>
                <td class="py-3 t-muted">{{ t.user_email }}</td>
                <td class="py-3 text-center">
                  <BaseBadge :variant="targetStatus(t).variant">
                    {{ targetStatus(t).label }}
                  </BaseBadge>
                </td>
                <td class="py-3 text-right t-muted">{{ formatDate(t.clicked_at) }}</td>
              </tr>
            </tbody>
          </table>
        </BaseTableContainer>
        <EmptyState v-else title="Belum ada target" message="Kampanye ini belum memiliki target simulasi." />
      </div>
    </div>
  </AppLayout>
</template>

<style scoped>
.back-link{min-height:44px;display:inline-flex;align-items:center;border-radius:var(--r-full);color:var(--muted);transition:color .18s ease,background .18s ease}
.back-link:hover{color:var(--ink)}
.back-link:focus-visible{outline:2px solid var(--brand);outline-offset:3px}
</style>
