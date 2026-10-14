<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';
import TabletopNav from '@/Components/TabletopNav.vue';

const props = defineProps({ playbook: { type: Object, required: true } });
const editing = ref(false);
const confirmingDeactivate = ref(false);
const lifecycleProcessing = ref(false);
const editForm = useForm({ title: props.playbook.title, description: props.playbook.description ?? '', content: props.playbook.content ?? '' });

const submitEdit = () => {
    if (editForm.processing) return;
    editForm.patch(route('tenant.ttx.playbooks.update', props.playbook.id), {
        preserveScroll: true,
        onSuccess: () => { editing.value = false; },
    });
};

const cancelEdit = () => {
    editForm.clearErrors();
    editForm.defaults({ title: props.playbook.title, description: props.playbook.description ?? '', content: props.playbook.content ?? '' });
    editForm.reset();
    editing.value = false;
};

const deactivate = () => {
    if (lifecycleProcessing.value) return;
    router.patch(route('tenant.ttx.playbooks.deactivate', props.playbook.id), {}, {
        preserveScroll: true,
        onStart: () => { lifecycleProcessing.value = true; },
        onSuccess: () => { confirmingDeactivate.value = false; },
        onFinish: () => { lifecycleProcessing.value = false; },
    });
};

const reactivate = () => {
    if (lifecycleProcessing.value) return;
    router.patch(route('tenant.ttx.playbooks.reactivate', props.playbook.id), {}, {
        preserveScroll: true,
        onStart: () => { lifecycleProcessing.value = true; },
        onFinish: () => { lifecycleProcessing.value = false; },
    });
};
</script>

<template>
    <Head :title="`Playbook: ${playbook.title}`" />

    <AppLayout :title="playbook.title">
        <main class="fade-in space-y-6">
            <TabletopNav />
            <Link :href="route('tenant.ttx.index')" class="inline-flex min-h-[44px] items-center gap-2 text-sm chip-brand transition duration-150 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] active:translate-y-px">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18" /></svg>
                Kembali ke Playbook
            </Link>

            <article class="card p-6 sm:p-8">
                <header class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <h1 class="font-display text-2xl font-bold t-ink">{{ playbook.title }}</h1>
                            <span v-if="playbook.is_active" class="badge chip-brand border">Aktif</span>
                            <span v-else class="badge border b-line t-muted">Nonaktif</span>
                        </div>
                        <p class="mt-2 text-sm t-muted">{{ playbook.is_active ? 'Tersedia untuk Session baru.' : 'Tidak tersedia untuk Session baru. Session yang sudah ada tetap menggunakan snapshotnya.' }}</p>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <button v-if="!editing" type="button" class="btn btn-secondary min-h-[44px]" :disabled="lifecycleProcessing" @click="editing = true">Edit</button>
                        <button v-if="playbook.is_active" type="button" class="btn btn-secondary min-h-[44px]" :disabled="lifecycleProcessing" @click="confirmingDeactivate = true">Nonaktifkan</button>
                        <button v-else type="button" class="btn btn-primary min-h-[44px]" :disabled="lifecycleProcessing" @click="reactivate">{{ lifecycleProcessing ? 'Mengaktifkan...' : 'Aktifkan kembali' }}</button>
                    </div>
                </header>

                <form v-if="editing" class="mt-8 space-y-5 border-t b-line pt-6" :aria-busy="editForm.processing" @submit.prevent="submitEdit">
                    <div>
                        <label for="edit-playbook-title" class="text-sm font-medium t-ink">Judul Playbook</label>
                        <input id="edit-playbook-title" v-model="editForm.title" type="text" required maxlength="255" class="input mt-2 min-h-[44px] w-full" :disabled="editForm.processing" :aria-invalid="editForm.errors.title ? 'true' : undefined" :aria-describedby="editForm.errors.title ? 'edit-playbook-title-error' : undefined" />
                        <p v-if="editForm.errors.title" id="edit-playbook-title-error" class="mt-2 text-sm text-danger" role="alert">{{ editForm.errors.title }}</p>
                    </div>
                    <div>
                        <label for="edit-playbook-description" class="text-sm font-medium t-ink">Deskripsi singkat</label>
                        <textarea id="edit-playbook-description" v-model="editForm.description" rows="2" maxlength="2000" class="input mt-2 w-full" :disabled="editForm.processing" :aria-invalid="editForm.errors.description ? 'true' : undefined" :aria-describedby="editForm.errors.description ? 'edit-playbook-description-error' : undefined"></textarea>
                        <p v-if="editForm.errors.description" id="edit-playbook-description-error" class="mt-2 text-sm text-danger" role="alert">{{ editForm.errors.description }}</p>
                    </div>
                    <div>
                        <label for="edit-playbook-content" class="text-sm font-medium t-ink">Prosedur</label>
                        <textarea id="edit-playbook-content" v-model="editForm.content" rows="7" maxlength="20000" class="input mt-2 w-full font-mono" :disabled="editForm.processing" :aria-invalid="editForm.errors.content ? 'true' : undefined" :aria-describedby="editForm.errors.content ? 'edit-playbook-content-error' : undefined"></textarea>
                        <p v-if="editForm.errors.content" id="edit-playbook-content-error" class="mt-2 text-sm text-danger" role="alert">{{ editForm.errors.content }}</p>
                    </div>
                    <p v-if="playbook.structured_phases?.length" class="rounded-xl border b-line bg-surface2 p-4 text-sm t-muted">Struktur phase terkelola tetap dipertahankan dan tidak diubah oleh editor generik ini.</p>
                    <div class="flex flex-wrap gap-3">
                        <button class="btn btn-primary min-h-[44px]" :disabled="editForm.processing">{{ editForm.processing ? 'Menyimpan...' : 'Simpan perubahan' }}</button>
                        <button type="button" class="btn btn-secondary min-h-[44px]" :disabled="editForm.processing" @click="cancelEdit">Batal</button>
                    </div>
                </form>

                <div v-else class="mt-8 space-y-6">
                    <section v-if="playbook.description" aria-labelledby="playbook-description-heading"><h2 id="playbook-description-heading" class="text-sm font-semibold t-ink">Deskripsi</h2><p class="mt-2 leading-relaxed t-muted">{{ playbook.description }}</p></section>
                    <section v-if="playbook.content" aria-labelledby="playbook-content-heading"><h2 id="playbook-content-heading" class="text-sm font-semibold t-ink">Prosedur</h2><div class="mt-3 rounded-xl border b-line bg-app p-5 sm:p-6"><pre class="whitespace-pre-wrap break-words font-mono text-sm leading-relaxed t-ink">{{ playbook.content }}</pre></div></section>
                    <p v-if="!playbook.description && !playbook.content" class="rounded-xl border b-line bg-surface2 p-4 text-sm t-muted">Belum ada deskripsi atau prosedur generik.</p>
                    <section v-if="playbook.structured_phases?.length" aria-labelledby="structured-phases-heading"><h2 id="structured-phases-heading" class="text-sm font-semibold t-ink">Phase terstruktur</h2><p class="mt-2 text-sm t-muted">Playbook ini memiliki {{ playbook.structured_phases.length }} phase terkelola untuk persiapan Session.</p></section>
                    <section class="border-t b-line pt-6" aria-labelledby="playbook-metadata-heading">
                        <h2 id="playbook-metadata-heading" class="text-sm font-semibold t-ink">Metadata</h2>
                        <dl class="mt-3 grid grid-cols-1 gap-4 text-sm md:grid-cols-2">
                            <div><dt class="t-muted">ID</dt><dd class="font-mono t-ink">{{ playbook.id }}</dd></div>
                            <div><dt class="t-muted">Status</dt><dd class="t-ink">{{ playbook.is_active ? 'Aktif' : 'Nonaktif' }}</dd></div>
                            <div><dt class="t-muted">Dibuat</dt><dd class="t-ink">{{ new Date(playbook.created_at).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) }}</dd></div>
                            <div><dt class="t-muted">Diperbarui</dt><dd class="t-ink">{{ new Date(playbook.updated_at).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) }}</dd></div>
                        </dl>
                    </section>
                </div>
            </article>

            <ConfirmationDialog
                :show="confirmingDeactivate"
                title="Nonaktifkan Playbook?"
                description="Playbook tidak akan tersedia untuk Session baru. Session yang sudah ada tidak berubah dan tetap menggunakan snapshot Playbook-nya."
                confirm-label="Nonaktifkan"
                processing-label="Menonaktifkan..."
                :processing="lifecycleProcessing"
                @cancel="confirmingDeactivate = false"
                @confirm="deactivate"
            />
        </main>
    </AppLayout>
</template>
