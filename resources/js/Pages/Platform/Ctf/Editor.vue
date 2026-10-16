<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import { BaseAlert, BaseBadge, BaseButton } from '@/Components';

const props = defineProps({ challenge: { type: Object, default: null } });
const draft = computed(() => props.challenge?.draft ?? null);
const published = computed(() => props.challenge?.published ?? null);
const source = draft.value ?? { title: '', description: '', category: 'general', difficulty: 'beginner', points: 100, hint: '' };
const form = useForm({ title: source.title, description: source.description ?? '', category: source.category, difficulty: source.difficulty, points: source.points, hint: source.hint ?? '', flag: '' });
const confirmPublish = ref(false);
const confirmArchive = ref(false);
const creatingDraft = ref(false);

const save = () => {
    if (props.challenge === null) {
        form.post(route('platform.ctf.store'), { onError: () => form.reset('flag') });
        return;
    }
    form.patch(route('platform.ctf.versions.update', [props.challenge.id, draft.value.id]), {
        preserveScroll: true,
        onSuccess: () => form.reset('flag'),
        onError: () => form.reset('flag'),
    });
};
const publish = () => form.post(route('platform.ctf.versions.publish', [props.challenge.id, draft.value.id]), { preserveScroll: true, onFinish: () => { confirmPublish.value = false; } });
const createDraft = () => {
    creatingDraft.value = true;
    form.post(route('platform.ctf.drafts.store', props.challenge.id), {
        preserveState: false,
        onFinish: () => { creatingDraft.value = false; },
    });
};
const archive = () => form.post(route('platform.ctf.archive', props.challenge.id), { onFinish: () => { confirmArchive.value = false; } });
</script>

<template>
    <Head :title="challenge ? `CTF · ${draft?.title ?? published?.title}` : 'Buat Challenge CTF'" />
    <AppLayout title="Authoring CTF">
        <section class="fade-in mb-7 rounded-2xl border b-line bg-surface p-6 shadow-sm sm:p-8">
            <Link :href="route('platform.ctf.index')" class="inline-flex min-h-[44px] items-center text-sm font-semibold t-ink transition duration-150 hover:opacity-75 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]">← Kembali ke daftar</Link>
            <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div><p class="text-sm font-semibold uppercase tracking-wider" style="color: var(--brand-contrast)">{{ challenge ? 'Identitas challenge' : 'Challenge baru' }}</p><h1 class="font-display mt-2 text-3xl font-semibold t-ink">{{ draft?.title ?? published?.title ?? 'Buat challenge' }}</h1><p class="mt-3 max-w-2xl text-sm leading-6 t-muted">{{ draft ? `Anda sedang mengedit Draft v${draft.version_number}.` : published ? `Versi v${published.version_number} sudah terbit dan hanya-baca.` : 'Challenge dibuat bersama Draft v1 dan belum tersedia untuk learner.' }}</p></div>
                <div class="flex flex-wrap gap-2"><BaseBadge v-if="draft" variant="draft">Draft v{{ draft.version_number }}</BaseBadge><BaseBadge v-if="published" variant="published">Terbit v{{ published.version_number }}</BaseBadge><BaseBadge v-if="challenge?.lifecycle === 'archived'" variant="archived">Diarsipkan</BaseBadge></div>
            </div>
        </section>

        <BaseAlert v-if="Object.keys(form.errors).length" variant="danger" class="mb-5" role="alert">Periksa kembali isian yang ditandai sebelum melanjutkan.</BaseAlert>

        <form v-if="!challenge || draft" class="card fade-in grid grid-cols-1 gap-5 p-6 md:grid-cols-2" @submit.prevent="save">
            <div class="md:col-span-2"><label for="ctf-title" class="text-sm font-medium t-ink">Judul</label><input id="ctf-title" v-model="form.title" class="input mt-2 w-full" required maxlength="255"><p v-if="form.errors.title" class="mt-1 text-sm" style="color: var(--danger)">{{ form.errors.title }}</p></div>
            <div class="md:col-span-2"><label for="ctf-description" class="text-sm font-medium t-ink">Deskripsi tantangan</label><textarea id="ctf-description" v-model="form.description" class="input mt-2 w-full" rows="5" maxlength="2000" /></div>
            <div><label for="ctf-category" class="text-sm font-medium t-ink">Kategori</label><select id="ctf-category" v-model="form.category" class="input mt-2 w-full"><option value="general">Umum</option><option value="phishing">Phishing</option><option value="password">Kata sandi</option><option value="social_engineering">Rekayasa sosial</option><option value="web">Web</option></select></div>
            <div><label for="ctf-difficulty" class="text-sm font-medium t-ink">Kesulitan</label><select id="ctf-difficulty" v-model="form.difficulty" class="input mt-2 w-full"><option value="beginner">Pemula</option><option value="intermediate">Menengah</option><option value="advanced">Lanjutan</option></select></div>
            <div><label for="ctf-points" class="text-sm font-medium t-ink">Poin</label><input id="ctf-points" v-model.number="form.points" class="input mt-2 w-full text-right tabular-nums" type="number" min="10" max="1000" required></div>
            <div><label for="ctf-hint" class="text-sm font-medium t-ink">Petunjuk (opsional)</label><input id="ctf-hint" v-model="form.hint" class="input mt-2 w-full" maxlength="1000"></div>
            <div class="rounded-2xl border b-line bg-app p-5 md:col-span-2"><div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"><div><label for="ctf-flag" class="text-sm font-semibold t-ink">Flag rahasia</label><p class="mt-1 text-sm t-muted">{{ draft?.flag_configured ? 'Flag sudah dikonfigurasi. Isi hanya untuk menggantinya.' : 'Flag belum dikonfigurasi.' }} Nilai diproses satu kali dan tidak akan ditampilkan kembali.</p></div><BaseBadge :variant="draft?.flag_configured ? 'published' : 'warning'">{{ draft?.flag_configured ? 'Terkonfigurasi' : 'Belum siap' }}</BaseBadge></div><input id="ctf-flag" v-model="form.flag" class="input mt-4 w-full font-mono" type="password" autocomplete="new-password" maxlength="255" :required="!draft?.flag_configured && challenge !== null"><p v-if="form.errors.flag" class="mt-1 text-sm" style="color: var(--danger)">{{ form.errors.flag }}</p></div>
            <div class="flex flex-col gap-3 border-t b-line pt-5 md:col-span-2 sm:flex-row sm:justify-between"><BaseButton v-if="challenge" type="button" variant="secondary" :disabled="form.processing" @click="confirmArchive = true">Arsipkan challenge</BaseButton><span v-else /><div class="flex flex-col gap-3 sm:flex-row"><BaseButton type="submit" :loading="form.processing" :disabled="form.processing">{{ form.processing ? 'Menyimpan…' : challenge ? 'Simpan Draft' : 'Buat Draft v1' }}</BaseButton><BaseButton v-if="challenge" type="button" variant="secondary" :disabled="form.processing || !draft.flag_configured" @click="confirmPublish = true">Terbitkan Draft</BaseButton></div></div>
        </form>

        <section v-else-if="published" class="card fade-in p-6"><div class="grid gap-5 md:grid-cols-2"><div class="md:col-span-2"><p class="text-sm t-muted">Deskripsi</p><p class="mt-2 whitespace-pre-line t-ink">{{ published.description || 'Tidak ada deskripsi.' }}</p></div><div><p class="text-sm t-muted">Kategori</p><p class="mt-1 font-medium t-ink">{{ published.category }}</p></div><div><p class="text-sm t-muted">Kesulitan</p><p class="mt-1 font-medium t-ink">{{ published.difficulty }}</p></div><div><p class="text-sm t-muted">Poin</p><p class="mt-1 font-medium tabular-nums t-ink">{{ published.points }}</p></div><div><p class="text-sm t-muted">Verifier</p><p class="mt-1 font-medium t-ink">{{ published.requires_rekey ? 'Perlu re-key' : 'HMAC canonical' }}</p></div></div><div class="mt-7 flex flex-col gap-3 border-t b-line pt-5 sm:flex-row sm:justify-between"><BaseButton variant="secondary" @click="confirmArchive = true">Arsipkan challenge</BaseButton><BaseButton :loading="creatingDraft" :disabled="creatingDraft" @click="createDraft">{{ creatingDraft ? 'Membuat Draft…' : 'Buat Draft baru' }}</BaseButton></div></section>

        <ConfirmationDialog :show="confirmPublish" title="Terbitkan versi ini?" :description="published ? 'Versi ini akan dibekukan dan menggantikan versi terbit saat ini. Versi sebelumnya akan dipensiunkan.' : 'Versi ini akan dibekukan dan tersedia untuk learner. Perubahan berikutnya harus dibuat sebagai Draft baru.'" confirm-label="Terbitkan versi" processing-label="Menerbitkan…" :processing="form.processing" @cancel="confirmPublish = false" @confirm="publish" />
        <ConfirmationDialog :show="confirmArchive" title="Arsipkan challenge?" description="Challenge akan dihapus dari penemuan learner dan tidak menerima submission baru. Hasil, attempt, dan riwayat versi tetap tersimpan." confirm-label="Arsipkan challenge" processing-label="Mengarsipkan…" :processing="form.processing" destructive @cancel="confirmArchive = false" @confirm="archive" />
    </AppLayout>
</template>
