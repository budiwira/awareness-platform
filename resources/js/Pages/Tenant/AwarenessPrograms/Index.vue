<script setup>
import { onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { BaseAlert, BaseBadge } from '@/Components';

const props = defineProps({ programs: { type: Array, required: true }, filters: { type: Object, required: true }, loadError: { type: String, default: '' } });
const search = ref(props.filters.search ?? ''); const status = ref(props.filters.status ?? ''); const loading = ref(false);
const offStart = router.on('start', () => { loading.value = true; }); const offFinish = router.on('finish', () => { loading.value = false; }); onBeforeUnmount(() => { offStart(); offFinish(); });
const labels = { draft: 'Draft', scheduled: 'Terjadwal', active: 'Aktif', completed: 'Selesai', cancelled: 'Dibatalkan' };
const variants = { draft: 'draft', scheduled: 'warning', active: 'active', completed: 'completed', cancelled: 'danger' };
const apply = () => router.get(route('tenant.awareness-programs.index'), { search: search.value || undefined, status: status.value || undefined }, { preserveState: true, replace: true });
const formatter = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }); const date = (value) => value ? formatter.format(new Date(value)) : 'Belum diatur';
</script>

<template>
    <Head title="Awareness Program" /><AppLayout title="Awareness Program">
        <section class="program-hero fade-in"><div><p class="text-xs font-semibold uppercase tracking-[0.18em]" style="color:var(--brand)">Program kesadaran</p><h1 class="font-display mt-2 text-2xl font-semibold t-ink">Awareness Program</h1><p class="mt-3 max-w-2xl text-sm leading-6 t-muted">Kelola identitas, urutan Course, dan jadwal Program. Participant akan tersedia pada fase berikutnya.</p></div><Link :href="route('tenant.awareness-programs.create')" class="btn btn-primary">Buat Program</Link></section>
        <form class="card mt-6 grid gap-3 p-4 sm:grid-cols-[minmax(0,1fr)_13rem_auto] fade-in" @submit.prevent="apply"><div><label for="program-search" class="text-sm font-semibold t-ink">Cari Program</label><input id="program-search" v-model="search" type="search" class="input mt-2" placeholder="Nama Program"></div><div><label for="program-status" class="text-sm font-semibold t-ink">Status</label><select id="program-status" v-model="status" class="input mt-2"><option value="">Semua</option><option v-for="(label,key) in labels" :key="key" :value="key">{{ label }}</option></select></div><button class="btn btn-secondary min-h-[44px] self-end" type="submit">Terapkan</button></form>
        <section class="card mt-6 overflow-hidden fade-in" aria-live="polite"><BaseAlert v-if="loadError" class="m-5" variant="danger" title="Daftar Program gagal dimuat">{{ loadError }}</BaseAlert><div v-else-if="loading" class="space-y-3 p-5" aria-label="Memuat Program"><div v-for="row in 4" :key="row" class="skeleton h-16 rounded-xl"></div></div><EmptyState v-else-if="!programs.length" title="Belum ada Awareness Program" message="Buat Program pertama untuk menyusun Course dan jadwal pelatihan."><template #action><Link :href="route('tenant.awareness-programs.create')" class="btn btn-primary">Buat Program</Link></template></EmptyState><div v-else class="overflow-x-auto" role="region" tabindex="0" aria-label="Daftar Awareness Program"><table class="min-w-[760px] w-full text-left text-sm"><thead style="background:var(--surface-2)"><tr><th class="px-5 py-3">Program</th><th class="px-5 py-3">Status</th><th class="px-5 py-3 text-right">Course</th><th class="px-5 py-3">Jadwal</th><th class="px-5 py-3 text-right">Tindakan</th></tr></thead><tbody class="divide-y b-line"><tr v-for="program in programs" :key="program.id"><td class="px-5 py-4 font-semibold t-ink">{{ program.name }}</td><td class="px-5 py-4"><BaseBadge :variant="variants[program.status]">{{ labels[program.status] }}</BaseBadge></td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ program.course_count }}</td><td class="px-5 py-4 t-muted">{{ date(program.start_at) }} – {{ date(program.due_at) }}</td><td class="px-5 py-4 text-right"><Link :href="route('tenant.awareness-programs.show', program.id)" class="btn btn-secondary">{{ program.status === 'draft' ? 'Lanjutkan' : 'Lihat' }}</Link></td></tr></tbody></table></div></section>
    </AppLayout>
</template>

<style scoped>.program-hero{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:1.25rem;border:1px solid var(--line);border-radius:1.5rem;padding:clamp(1.5rem,4vw,2.5rem);background:linear-gradient(135deg,var(--surface),var(--brand-soft));box-shadow:var(--shadow-sm)}tbody tr{transition:background-color 160ms ease}tbody tr:hover{background:var(--surface-2)}@media(prefers-reduced-motion:reduce){tbody tr{transition:none}}</style>
