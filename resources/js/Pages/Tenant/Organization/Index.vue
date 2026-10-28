<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import BaseTableContainer from '@/Components/BaseTableContainer.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({
    units: { type: Array, default: () => [] },
    members: { type: Array, default: () => [] },
    activeUnits: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
    counts: { type: Object, required: true },
});

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const unitFilter = ref(props.filters.unit ?? '');
const loading = ref(false);
const loadError = ref('');
const unitModal = ref(false);
const editingUnit = ref(null);
const confirmUnit = ref(null);
const statusBusy = ref(false);
const memberModal = ref(false);
const selectedMember = ref(null);
const unitSearch = ref('');
const removalBusy = ref(null);
const unitForm = useForm({ code: '', name: '', description: '' });
const membershipForm = useForm({ organizational_unit_id: '' });
const activeTab = computed(() => props.filters.tab ?? 'units');
const filteredUnitChoices = computed(() => {
    const query = unitSearch.value.trim().toLocaleLowerCase('id-ID');
    return query ? props.activeUnits.filter((unit) => `${unit.name} ${unit.code}`.toLocaleLowerCase('id-ID').includes(query)) : props.activeUnits;
});

function visit(tab = activeTab.value) {
    router.get(route('tenant.organization.index'), {
        tab,
        search: search.value || undefined,
        status: tab === 'units' ? status.value || undefined : undefined,
        unit: tab === 'members' ? unitFilter.value || undefined : undefined,
    }, {
        preserveState: true,
        replace: true,
        onStart: () => { loading.value = true; loadError.value = ''; },
        onError: () => { loadError.value = 'Data organisasi tidak dapat dimuat. Coba lagi.'; },
        onFinish: () => { loading.value = false; },
    });
}
function switchTab(tab) {
    search.value = '';
    status.value = '';
    unitFilter.value = '';
    visit(tab);
}
function openCreate() {
    editingUnit.value = null;
    unitForm.reset();
    unitForm.clearErrors();
    unitModal.value = true;
}
function openEdit(unit) {
    editingUnit.value = unit;
    unitForm.code = unit.code;
    unitForm.name = unit.name;
    unitForm.description = unit.description ?? '';
    unitForm.clearErrors();
    unitModal.value = true;
}
function saveUnit() {
    const options = { preserveScroll: true, onSuccess: () => { unitModal.value = false; editingUnit.value = null; unitForm.reset(); } };
    if (editingUnit.value) unitForm.patch(route('tenant.organization.units.update', editingUnit.value.id), options);
    else unitForm.post(route('tenant.organization.units.store'), options);
}
function updateStatus() {
    statusBusy.value = true;
    router.patch(route('tenant.organization.units.status', confirmUnit.value.id), { is_active: !confirmUnit.value.is_active }, {
        preserveScroll: true,
        onError: () => { loadError.value = 'Status Unit tidak dapat diperbarui. Coba lagi.'; },
        onFinish: () => { statusBusy.value = false; confirmUnit.value = null; },
    });
}
function openMembership(member) {
    selectedMember.value = member;
    unitSearch.value = '';
    membershipForm.organizational_unit_id = member.organizational_unit?.id ?? '';
    membershipForm.clearErrors();
    memberModal.value = true;
}
function saveMembership() {
    membershipForm.put(route('tenant.organization.members.update', selectedMember.value.id), {
        preserveScroll: true,
        onSuccess: () => { memberModal.value = false; selectedMember.value = null; membershipForm.reset(); },
    });
}
function removeMembership(member) {
    removalBusy.value = member.id;
    router.delete(route('tenant.organization.members.destroy', member.id), {
        preserveScroll: true,
        onError: () => { loadError.value = 'Keanggotaan Unit tidak dapat dihapus. Coba lagi.'; },
        onFinish: () => { removalBusy.value = null; },
    });
}
</script>

<template>
    <Head title="Organisasi" />
    <AppLayout title="Organisasi">
        <main class="fade-in space-y-6">
            <header class="organization-hero">
                <div class="max-w-3xl"><p class="text-xs font-semibold uppercase tracking-[0.18em] text-[var(--brand)]">Struktur tenant</p><h1 class="font-display mt-2 text-3xl t-ink">Organisasi</h1><p class="mt-3 text-sm leading-6 t-muted">Kelompokkan learner berdasarkan Unit internal tanpa mengubah role atau hak akses aplikasi.</p></div>
                <BaseButton v-if="activeTab === 'units'" class="w-full sm:w-auto" @click="openCreate">Tambah Unit</BaseButton>
            </header>

            <nav class="card grid grid-cols-2 gap-2 p-2" aria-label="Area organisasi">
                <button v-for="tab in [{ key: 'units', label: 'Units', count: counts.units }, { key: 'members', label: 'Members', count: counts.members }]" :key="tab.key" type="button" class="min-h-11 rounded-2xl px-4 text-sm font-semibold transition duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px" :class="activeTab === tab.key ? 'bg-[var(--nav-active-bg)] text-[var(--nav-active-text)]' : 't-ink hover:bg-[var(--surface-2)]'" :aria-current="activeTab === tab.key ? 'page' : undefined" @click="switchTab(tab.key)">{{ tab.label }} <BaseBadge class="ml-2" variant="neutral" size="sm">{{ tab.count }}</BaseBadge></button>
            </nav>

            <form class="card grid gap-4 p-4 md:grid-cols-[1fr_220px_auto] md:items-end" @submit.prevent="visit()">
                <BaseInput id="organization-search" v-model="search" :label="activeTab === 'units' ? 'Cari nama atau kode Unit' : 'Cari nama atau email member'" type="search" />
                <BaseSelect v-if="activeTab === 'units'" id="organization-status" v-model="status" label="Status"><option value="">Semua status</option><option value="active">Aktif</option><option value="inactive">Tidak aktif</option></BaseSelect>
                <BaseSelect v-else id="organization-unit-filter" v-model="unitFilter" label="Unit"><option value="">Semua Unit</option><option value="unassigned">Unassigned</option><option v-for="unit in units" :key="unit.id" :value="String(unit.id)">{{ unit.name }}</option></BaseSelect>
                <BaseButton type="submit" variant="secondary" :loading="loading">Terapkan</BaseButton>
            </form>

            <BaseAlert v-if="loadError" variant="danger" title="Terjadi kesalahan">{{ loadError }}</BaseAlert>
            <div v-if="loading" class="grid gap-4" aria-live="polite" aria-label="Memuat data organisasi"><div v-for="n in 4" :key="n" class="skeleton h-24 rounded-2xl" /></div>

            <template v-else-if="activeTab === 'units'">
                <section v-if="units.length" aria-label="Daftar Unit organisasi">
                    <BaseTableContainer class="hidden md:block"><table class="w-full text-left text-sm"><thead><tr><th class="px-5 py-4">Unit</th><th class="px-5 py-4 text-right">Members</th><th class="px-5 py-4">Status</th><th class="px-5 py-4 text-right">Aksi</th></tr></thead><tbody><tr v-for="unit in units" :key="unit.id"><td class="px-5 py-4"><strong class="block t-ink">{{ unit.name }}</strong><span class="mt-1 block font-mono text-xs t-muted">{{ unit.code }}</span><span v-if="unit.description" class="mt-2 block max-w-xl t-muted">{{ unit.description }}</span></td><td class="px-5 py-4 text-right tabular-nums t-ink">{{ unit.member_count }}</td><td class="px-5 py-4"><BaseBadge :variant="unit.is_active ? 'success' : 'neutral'">{{ unit.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></td><td class="px-5 py-4"><div class="flex justify-end gap-2"><BaseButton size="sm" variant="secondary" @click="openEdit(unit)">Edit</BaseButton><BaseButton size="sm" :variant="unit.is_active ? 'danger' : 'secondary'" @click="confirmUnit = unit">{{ unit.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</BaseButton></div></td></tr></tbody></table></BaseTableContainer>
                    <div class="grid gap-4 md:hidden"><article v-for="unit in units" :key="unit.id" class="card p-5"><div class="flex items-start justify-between gap-3"><div class="min-w-0"><h2 class="font-display break-words text-lg t-ink">{{ unit.name }}</h2><p class="mt-1 break-all font-mono text-xs t-muted">{{ unit.code }}</p></div><BaseBadge :variant="unit.is_active ? 'success' : 'neutral'">{{ unit.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></div><p v-if="unit.description" class="mt-4 text-sm leading-6 t-muted">{{ unit.description }}</p><p class="mt-4 text-sm font-semibold t-ink"><span class="tabular-nums">{{ unit.member_count }}</span> members</p><div class="mt-5 grid grid-cols-2 gap-2"><BaseButton variant="secondary" @click="openEdit(unit)">Edit</BaseButton><BaseButton :variant="unit.is_active ? 'danger' : 'secondary'" @click="confirmUnit = unit">{{ unit.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</BaseButton></div></article></div>
                </section>
                <section v-else class="card"><EmptyState title="No organizational units yet." message="Tambahkan Unit seperti Finance, HR, Sales, atau IT untuk mengklasifikasikan learner dan mempersiapkan targeting Awareness Program." /><div class="flex justify-center pb-8"><BaseButton @click="openCreate">Tambah Unit</BaseButton></div></section>
            </template>

            <template v-else>
                <BaseAlert v-if="counts.unassigned" variant="warning" title="Learner belum diklasifikasikan">{{ counts.unassigned }} users have not been assigned an organizational unit.</BaseAlert>
                <section v-if="members.length" aria-label="Daftar member organisasi">
                    <BaseTableContainer class="hidden md:block"><table class="w-full text-left text-sm"><thead><tr><th class="px-5 py-4">Member</th><th class="px-5 py-4">Unit saat ini</th><th class="px-5 py-4">Status akun</th><th class="px-5 py-4 text-right">Aksi</th></tr></thead><tbody><tr v-for="member in members" :key="member.id"><td class="px-5 py-4"><strong class="block t-ink">{{ member.name }}</strong><span class="mt-1 block t-muted">{{ member.email }}</span></td><td class="px-5 py-4"><BaseBadge :variant="member.organizational_unit ? 'brand' : 'neutral'">{{ member.organizational_unit?.name ?? 'Unassigned' }}</BaseBadge></td><td class="px-5 py-4"><BaseBadge :variant="member.is_active ? 'success' : 'neutral'">{{ member.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></td><td class="px-5 py-4"><div class="flex justify-end gap-2"><BaseButton size="sm" variant="secondary" :disabled="!member.is_active" @click="openMembership(member)">{{ member.organizational_unit ? 'Ubah Unit' : 'Tetapkan Unit' }}</BaseButton><BaseButton v-if="member.organizational_unit" size="sm" variant="ghost" :loading="removalBusy === member.id" @click="removeMembership(member)">Hapus Unit</BaseButton></div></td></tr></tbody></table></BaseTableContainer>
                    <div class="grid gap-4 md:hidden"><article v-for="member in members" :key="member.id" class="card p-5"><h2 class="font-display text-lg t-ink">{{ member.name }}</h2><p class="mt-1 break-all text-sm t-muted">{{ member.email }}</p><div class="mt-4 flex flex-wrap gap-2"><BaseBadge :variant="member.organizational_unit ? 'brand' : 'neutral'">{{ member.organizational_unit?.name ?? 'Unassigned' }}</BaseBadge><BaseBadge :variant="member.is_active ? 'success' : 'neutral'">{{ member.is_active ? 'Aktif' : 'Tidak aktif' }}</BaseBadge></div><div class="mt-5 grid gap-2 sm:grid-cols-2"><BaseButton variant="secondary" :disabled="!member.is_active" @click="openMembership(member)">{{ member.organizational_unit ? 'Ubah Unit' : 'Tetapkan Unit' }}</BaseButton><BaseButton v-if="member.organizational_unit" variant="ghost" :loading="removalBusy === member.id" @click="removeMembership(member)">Hapus Unit</BaseButton></div></article></div>
                </section>
                <section v-else class="card"><EmptyState title="Tidak ada member yang cocok" message="Ubah pencarian atau filter Unit untuk melihat learner lain." /></section>
            </template>
        </main>

        <Modal :show="unitModal" max-width="lg" :closeable="!unitForm.processing" @close="!unitForm.processing && (unitModal = false)"><form class="p-6 sm:p-8" @submit.prevent="saveUnit"><h2 class="font-display text-2xl t-ink">{{ editingUnit ? 'Edit Unit' : 'Tambah Unit' }}</h2><p class="mt-2 text-sm leading-6 t-muted">Kode menjadi identitas stabil dan tidak dapat diubah setelah Unit dibuat.</p><div class="mt-6 space-y-5"><BaseInput id="unit-code" v-model="unitForm.code" label="Kode Unit" placeholder="contoh: finance" :disabled="Boolean(editingUnit)" :error="unitForm.errors.code" required /><BaseInput id="unit-name" v-model="unitForm.name" label="Nama Unit" :error="unitForm.errors.name" required /><BaseTextarea id="unit-description" v-model="unitForm.description" label="Deskripsi" :error="unitForm.errors.description" :rows="4" /></div><div class="mt-7 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="unitForm.processing" @click="unitModal = false">Batal</BaseButton><BaseButton type="submit" :loading="unitForm.processing">{{ unitForm.processing ? 'Menyimpan…' : 'Simpan Unit' }}</BaseButton></div></form></Modal>

        <Modal :show="memberModal" max-width="lg" :closeable="!membershipForm.processing" @close="!membershipForm.processing && (memberModal = false)"><form class="p-6 sm:p-8" @submit.prevent="saveMembership"><h2 class="font-display text-2xl t-ink">Tetapkan Unit</h2><p class="mt-2 text-sm leading-6 t-muted">Pilih Unit aktif untuk {{ selectedMember?.name }}. Perubahan ini tidak mengubah role atau hak akses.</p><BaseInput id="unit-choice-search" v-model="unitSearch" class="mt-6" label="Cari Unit" type="search" placeholder="Nama atau kode Unit" /><fieldset class="mt-4"><legend class="sr-only">Unit aktif</legend><div v-if="filteredUnitChoices.length" class="max-h-72 space-y-2 overflow-y-auto pr-1"><label v-for="unit in filteredUnitChoices" :key="unit.id" class="flex min-h-12 cursor-pointer items-center gap-3 rounded-2xl border border-[var(--line)] bg-[var(--surface-2)] p-4 transition duration-150 hover:border-[var(--brand)] focus-within:ring-2 focus-within:ring-[var(--brand)] active:translate-y-px"><input v-model="membershipForm.organizational_unit_id" type="radio" :value="unit.id" class="text-[var(--brand)] focus:ring-[var(--brand)]"><span><strong class="block t-ink">{{ unit.name }}</strong><span class="font-mono text-xs t-muted">{{ unit.code }}</span></span></label></div><EmptyState v-else title="Unit aktif tidak ditemukan" message="Ubah pencarian atau aktifkan kembali Unit yang diperlukan." /></fieldset><p v-if="membershipForm.errors.organizational_unit_id" class="mt-3 text-sm text-[var(--danger)]" role="alert">{{ membershipForm.errors.organizational_unit_id }}</p><div class="mt-7 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="membershipForm.processing" @click="memberModal = false">Batal</BaseButton><BaseButton type="submit" :loading="membershipForm.processing" :disabled="!membershipForm.organizational_unit_id">{{ membershipForm.processing ? 'Menyimpan…' : 'Simpan Keanggotaan' }}</BaseButton></div></form></Modal>

        <ConfirmationDialog :show="Boolean(confirmUnit)" :title="confirmUnit?.is_active ? `Nonaktifkan ${confirmUnit.name}?` : `Aktifkan kembali ${confirmUnit?.name ?? 'Unit'}?`" :description="confirmUnit?.is_active ? `${confirmUnit.member_count} users saat ini berada di Unit ini. Keanggotaan tetap dipertahankan, tetapi Unit tidak dapat dipilih untuk membership baru atau program mendatang.` : 'Unit ini akan tersedia lagi untuk membership baru dan targeting program mendatang.'" :confirm-label="confirmUnit?.is_active ? 'Nonaktifkan Unit' : 'Aktifkan Unit'" :processing="statusBusy" :destructive="Boolean(confirmUnit?.is_active)" @cancel="confirmUnit = null" @confirm="updateStatus" />
    </AppLayout>
</template>

<style scoped>
.organization-hero { display: flex; flex-direction: column; gap: 1.25rem; border: 1px solid var(--line); border-radius: 1.5rem; padding: clamp(1.5rem, 4vw, 2.5rem); background: linear-gradient(135deg, var(--surface), var(--brand-soft)); box-shadow: var(--shadow-sm); }
tbody tr { transition: background-color 160ms ease; }
tbody tr:hover { background: var(--surface-2); }
@media (min-width: 640px) { .organization-hero { flex-direction: row; align-items: end; justify-content: space-between; } }
@media (prefers-reduced-motion: reduce) { tbody tr { transition: none; } }
</style>
