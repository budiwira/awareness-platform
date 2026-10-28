<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import CourseBuilderShell from '@/Components/CourseBuilderShell.vue';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({ course: Object, governance: Object, published_governance: Object, eligible_owners: Array, editable: Boolean });
const ownerSearch = ref('');
const form = useForm({
    version_id: props.governance.version_id,
    content_owner_id: props.governance.content_owner?.id ?? null,
    last_reviewed_on: props.governance.last_reviewed_on ?? '',
    review_due_on: props.governance.review_due_on ?? '',
    references: props.governance.references.map(reference => ({ label: reference.label, url: reference.url ?? '' })),
});
const filteredOwners = computed(() => {
    const term = ownerSearch.value.trim().toLowerCase();
    return props.eligible_owners.filter(owner => !term || `${owner.name} ${owner.email}`.toLowerCase().includes(term));
});
const statusLabel = status => ({ current: 'Current', due: 'Review due', overdue: 'Review overdue', not_recorded: 'Belum dicatat' }[status] ?? status);
const statusVariant = status => ({ current: 'success', due: 'warning', overdue: 'warning', not_recorded: 'neutral' }[status] ?? 'neutral');
const addReference = () => { if (form.references.length < 20) form.references.push({ label: '', url: '' }); };
const removeReference = index => form.references.splice(index, 1);
function moveReference(index, direction) {
    const target = index + direction;
    if (target < 0 || target >= form.references.length) return;
    [form.references[index], form.references[target]] = [form.references[target], form.references[index]];
}
function save() { form.put(route('platform.courses.governance.update', props.course.id), { preserveScroll: true }); }
</script>

<template>
    <Head title="Governance Course" />
    <AppLayout title="Course Builder">
      <CourseBuilderShell :course="course" active="governance">
        <main class="space-y-5" aria-labelledby="governance-title">
            <header class="governance-hero">
                <div><p class="text-sm font-semibold text-[var(--brand)]">Content governance</p><h1 id="governance-title" class="font-display mt-2 text-3xl t-ink">Governance</h1><p class="mt-2 max-w-2xl text-sm leading-6 t-muted">Tetapkan pemilik yang akuntabel, siklus review, dan dasar referensi untuk setiap versi Course.</p></div>
                <BaseBadge :variant="statusVariant(governance.review_status)">{{ statusLabel(governance.review_status) }}</BaseBadge>
            </header>

            <form v-if="editable" class="space-y-5" @submit.prevent="save">
                <section class="card p-5 sm:p-7" aria-labelledby="owner-heading">
                    <h2 id="owner-heading" class="font-display text-xl t-ink">Content Owner</h2><p class="mt-1 text-sm t-muted">Pilih Platform Admin aktif yang bertanggung jawab atas isi versi ini.</p>
                    <BaseAlert v-if="!eligible_owners.length" class="mt-5" variant="warning" title="Content Owner tidak tersedia">Tambahkan atau aktifkan Platform Admin sebelum publikasi.</BaseAlert>
                    <template v-else><BaseInput id="owner-search" v-model="ownerSearch" class="mt-5" type="search" label="Cari Content Owner" placeholder="Nama atau email" /><fieldset class="mt-4"><legend class="sr-only">Pilih Content Owner</legend><div class="grid gap-2 sm:grid-cols-2"><label v-for="owner in filteredOwners" :key="owner.id" class="owner-option"><input v-model="form.content_owner_id" type="radio" :value="owner.id" class="text-[var(--brand)] focus:ring-[var(--brand)]"><span><strong class="block t-ink">{{ owner.name }}</strong><span class="text-sm t-muted">{{ owner.email }}</span></span></label></div><EmptyState v-if="!filteredOwners.length" title="Content Owner tidak ditemukan" message="Ubah pencarian untuk melihat Platform Admin aktif lain." /></fieldset></template>
                    <p v-if="form.errors.content_owner_id" class="mt-3 text-sm text-[var(--danger)]" role="alert">{{ form.errors.content_owner_id }}</p>
                </section>

                <section class="card p-5 sm:p-7" aria-labelledby="review-heading"><h2 id="review-heading" class="font-display text-xl t-ink">Review</h2><div class="mt-5 grid gap-5 sm:grid-cols-2"><BaseInput id="last-reviewed-on" v-model="form.last_reviewed_on" type="date" label="Last Reviewed" :max="new Date().toISOString().slice(0, 10)" :error="form.errors.last_reviewed_on" /><BaseInput id="review-due-on" v-model="form.review_due_on" type="date" label="Review Due" :error="form.errors.review_due_on" /></div></section>

                <section class="card p-5 sm:p-7" aria-labelledby="references-heading"><div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"><div><h2 id="references-heading" class="font-display text-xl t-ink">Content Basis & References</h2><p class="mt-1 text-sm t-muted">Tambahkan maksimal 20 sumber. URL bersifat opsional dan harus menggunakan http/https.</p></div><BaseButton type="button" variant="secondary" :disabled="form.references.length >= 20" @click="addReference">Add Reference</BaseButton></div>
                    <div v-if="form.references.length" class="mt-5 space-y-3"><article v-for="(reference, index) in form.references" :key="index" class="reference-card"><div class="flex items-center justify-between gap-3"><span class="font-semibold tabular-nums t-ink">{{ index + 1 }}</span><div class="flex gap-1"><BaseButton type="button" size="sm" variant="ghost" :disabled="index === 0" :aria-label="`Naikkan referensi ${index + 1}`" @click="moveReference(index, -1)">Naik</BaseButton><BaseButton type="button" size="sm" variant="ghost" :disabled="index === form.references.length - 1" :aria-label="`Turunkan referensi ${index + 1}`" @click="moveReference(index, 1)">Turun</BaseButton><BaseButton type="button" size="sm" variant="danger" :aria-label="`Hapus referensi ${index + 1}`" @click="removeReference(index)">Hapus</BaseButton></div></div><div class="mt-4 grid gap-4 lg:grid-cols-2"><BaseInput :id="`reference-label-${index}`" v-model="reference.label" label="Label" :error="form.errors[`references.${index}.label`]" required /><BaseInput :id="`reference-url-${index}`" v-model="reference.url" type="url" label="URL (opsional)" placeholder="https://" :error="form.errors[`references.${index}.url`]" /></div></article></div>
                    <EmptyState v-else title="Belum ada referensi konten" message="Tambahkan kebijakan internal, standar, atau sumber lain yang menjadi dasar materi Course." />
                </section>
                <div class="flex justify-end"><BaseButton type="submit" :loading="form.processing">{{ form.processing ? 'Menyimpan…' : 'Save Changes' }}</BaseButton></div>
            </form>

            <section v-else-if="governance.has_metadata" class="card p-5 sm:p-7" aria-labelledby="snapshot-heading"><div class="flex flex-wrap items-center justify-between gap-3"><h2 id="snapshot-heading" class="font-display text-xl t-ink">Published governance snapshot</h2><BaseBadge :variant="statusVariant(governance.review_status)">{{ statusLabel(governance.review_status) }}</BaseBadge></div><dl class="mt-6 grid gap-5 sm:grid-cols-3"><div><dt class="text-sm font-semibold t-muted">Content Owner</dt><dd class="mt-1 t-ink">{{ governance.content_owner?.name }}</dd><dd class="text-sm t-muted">{{ governance.content_owner?.email }}</dd></div><div><dt class="text-sm font-semibold t-muted">Last Reviewed</dt><dd class="mt-1 t-ink">{{ governance.last_reviewed_on }}</dd></div><div><dt class="text-sm font-semibold t-muted">Review Due</dt><dd class="mt-1 t-ink">{{ governance.review_due_on }}</dd></div></dl><div class="mt-7"><h3 class="font-display text-lg t-ink">References</h3><ol class="mt-3 space-y-2"><li v-for="reference in governance.references" :key="reference.id" class="rounded-2xl border border-[var(--line)] p-4"><a v-if="reference.url" :href="reference.url" target="_blank" rel="noopener noreferrer" class="font-semibold text-[var(--brand)] underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">{{ reference.label }}</a><span v-else class="font-semibold t-ink">{{ reference.label }}</span></li></ol></div></section>
            <BaseAlert v-else variant="info" title="Historical governance">Governance metadata was not recorded for this historical version.</BaseAlert>

            <section v-if="editable && published_governance" class="card p-5 sm:p-7" aria-labelledby="published-reference"><h2 id="published-reference" class="font-display text-xl t-ink">Published v{{ published_governance.version_number }}</h2><p class="mt-2 text-sm t-muted">Snapshot governance versi terbit sebelumnya tetap immutable.</p><BaseAlert v-if="!published_governance.has_metadata" class="mt-5" variant="info" title="Historical governance">Governance metadata was not recorded for this historical version.</BaseAlert><dl v-else class="mt-5 grid gap-4 sm:grid-cols-3"><div><dt class="text-sm t-muted">Content Owner</dt><dd class="font-semibold t-ink">{{ published_governance.content_owner?.name }}</dd></div><div><dt class="text-sm t-muted">Last Reviewed</dt><dd class="t-ink">{{ published_governance.last_reviewed_on }}</dd></div><div><dt class="text-sm t-muted">Review Due</dt><dd class="t-ink">{{ published_governance.review_due_on }}</dd></div></dl></section>
        </main>
      </CourseBuilderShell>
    </AppLayout>
</template>

<style scoped>
.governance-hero { display:flex; flex-direction:column; gap:1rem; border:1px solid var(--line); border-radius:1.5rem; padding:clamp(1.5rem,4vw,2.5rem); background:linear-gradient(135deg,var(--surface),var(--brand-soft)); box-shadow:var(--shadow-sm); }
.owner-option,.reference-card { border:1px solid var(--line); border-radius:1rem; background:var(--surface-2); padding:1rem; transition:border-color 160ms ease,transform 160ms ease; }
.owner-option { display:flex; min-height:3rem; cursor:pointer; align-items:center; gap:.75rem; }
.owner-option:hover,.owner-option:focus-within { border-color:var(--brand); }
.owner-option:active { transform:translateY(1px); }
@media (min-width:640px){.governance-hero{flex-direction:row;align-items:end;justify-content:space-between}}
@media (prefers-reduced-motion:reduce){.owner-option,.reference-card{transition:none}}
</style>
