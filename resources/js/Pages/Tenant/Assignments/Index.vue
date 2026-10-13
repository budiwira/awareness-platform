<script setup>
import { computed, ref, watch } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Modal from '@/Components/Modal.vue';
import { BaseButton, BaseSelect, BaseTextarea } from '@/Components';

const props = defineProps({ assignments: Array, users: Array, modules: Array });

const showForm = ref(false);
const form = useForm({ user_id: '', training_module_id: '' });
const updatingId = ref(null);
const cancellationTarget = ref(null);
const cancellationForm = useForm({ status: 'cancelled', cancellation_reason: '' });

const selectedUser = computed(() => props.users.find((user) => user.id === Number(form.user_id)));
const assignableModules = computed(() => {
    if (!selectedUser.value) return [];
    const ids = new Set(selectedUser.value.assignable_module_ids ?? []);
    return props.modules.filter((module) => ids.has(module.id));
});
const hasNoAssignableModules = computed(() => Boolean(selectedUser.value) && assignableModules.value.length === 0);
const hasEligibleLearners = computed(() => props.users.length > 0);

watch(() => form.user_id, () => {
    form.training_module_id = '';
    form.clearErrors('user_id', 'training_module_id');
});

const sortBy = ref('terbaru'); // 'terbaru' | 'nama_az'

const sortedAssignments = computed(() => {
    const arr = [...props.assignments];
    if (sortBy.value === 'nama_az') {
        return arr.sort((a, b) => (a.user?.name ?? '').localeCompare(b.user?.name ?? ''));
    }
    // Default: terbaru (created_at desc sudah dari controller)
    return arr;
});

const formatDate = (dateString) => {
    if (!dateString) return '-';
    const d = new Date(dateString);
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return `${d.getDate()} ${months[d.getMonth()]} ${d.getFullYear()}`;
};

const submit = () => {
    if (form.processing) return;
    form.post(route('tenant.assignments.store'), {
        onSuccess: () => {
            form.reset();
            showForm.value = false;
        },
    });
};

const openCancellation = (assignment) => {
    cancellationTarget.value = assignment;
    cancellationForm.reset();
    cancellationForm.clearErrors();
};

const closeCancellation = () => {
    if (cancellationForm.processing) return;
    cancellationTarget.value = null;
    cancellationForm.reset();
    cancellationForm.clearErrors();
};

const cancelAssignment = () => {
    if (!cancellationTarget.value || cancellationForm.processing) return;
    updatingId.value = cancellationTarget.value.id;
    cancellationForm.patch(route('tenant.assignments.update', cancellationTarget.value.id), {
        preserveScroll: true,
        onSuccess: closeCancellation,
        onFinish: () => (updatingId.value = null),
    });
};

const statusLabel = (status) => ({
    assigned: 'Ditugaskan',
    in_progress: 'Sedang berjalan',
    completed: 'Selesai',
    cancelled: 'Dibatalkan',
}[status] ?? status);
</script>

<template>
    <Head title="Training Assignments" />

    <AppLayout title="Training Assignments">
        <div class="flex items-end justify-between gap-6 mb-8 flex-wrap">
            <div>
                <div class="text-sm font-medium t-muted mb-2">Manajemen penugasan</div>
                <h1 class="font-display text-2xl font-bold t-ink">Training anggota</h1>
                <p class="text-sm t-muted mt-2 max-w-xl">
                    Atur modul yang perlu diselesaikan anggota dan pantau progresnya dari satu tempat.
                </p>
            </div>
            <div class="flex items-center gap-3">
                <select v-model="sortBy" class="input text-sm">
                    <option value="terbaru">Terbaru</option>
                    <option value="nama_az">Nama A-Z</option>
                </select>
                <BaseButton
                    @click="showForm = !showForm"
                    :disabled="!hasEligibleLearners || form.processing"
                >
                    Tugaskan modul
                </BaseButton>
            </div>
        </div>

        <div v-if="!hasEligibleLearners" class="card p-6 mb-8 fade-in" role="status">
            <div class="font-semibold t-ink">Belum ada learner aktif</div>
            <p class="text-sm t-muted mt-1">Aktifkan atau tambahkan learner terlebih dahulu sebelum membuat penugasan.</p>
        </div>

        <div v-if="showForm" class="card p-6 mb-8 fade-in">
            <div class="flex items-start justify-between gap-4 mb-5">
                <div>
                    <div class="font-semibold t-ink">Buat penugasan baru</div>
                    <p class="text-sm t-muted mt-1">Pilih anggota dan modul yang akan masuk ke daftar training mereka.</p>
                </div>
                <BaseButton variant="ghost" size="sm" :disabled="form.processing" @click="showForm = false">Tutup</BaseButton>
            </div>
            <form @submit.prevent="submit" class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                <BaseSelect v-model="form.user_id" label="Anggota" required :error="form.errors.user_id" :disabled="form.processing">
                        <option value="" disabled>Pilih anggota</option>
                        <option v-for="user in users" :key="user.id" :value="user.id">{{ user.name }} — {{ user.email }}</option>
                </BaseSelect>
                <BaseSelect v-model="form.training_module_id" label="Modul training" required :error="form.errors.training_module_id" :disabled="form.processing || !selectedUser || hasNoAssignableModules">
                        <option value="" disabled>{{ selectedUser ? 'Pilih modul' : 'Pilih anggota terlebih dahulu' }}</option>
                        <option v-for="mod in assignableModules" :key="mod.id" :value="mod.id">{{ mod.title }} ({{ mod.duration_minutes }} menit)</option>
                </BaseSelect>
                <BaseButton type="submit" :loading="form.processing" :disabled="!form.training_module_id || hasNoAssignableModules">{{ form.processing ? 'Memproses...' : 'Buat penugasan' }}</BaseButton>
            </form>
            <div v-if="hasNoAssignableModules" class="mt-4 rounded-xl border b-line p-4 text-sm t-muted" role="status">
                <div class="font-semibold t-ink">Tidak ada modul yang dapat ditugaskan</div>
                <p class="mt-1">Semua modul yang tersedia sudah ditugaskan kepada anggota ini.</p>
            </div>
        </div>

        <div class="card overflow-hidden">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left t-muted border-b b-line">
                        <th class="px-6 py-3 font-medium">Anggota</th>
                        <th class="px-6 py-3 font-medium">Modul</th>
                        <th class="px-6 py-3 font-medium">Tanggal Penugasan</th>
                        <th class="px-6 py-3 font-medium">Status</th>
                        <th class="px-6 py-3 font-medium text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="assignment in sortedAssignments" :key="assignment.id" class="border-b b-line">
                        <td class="px-6 py-3">
                            <div class="font-medium t-ink">{{ assignment.user?.name ?? 'Anggota tidak tersedia' }}</div>
                            <div class="text-xs t-muted">{{ assignment.user?.email ?? 'Data akun tidak tersedia' }}</div>
                        </td>
                        <td class="px-6 py-3 t-ink">{{ assignment.module?.title ?? 'Modul tidak tersedia' }}</td>
                        <td class="px-6 py-3 t-muted">{{ formatDate(assignment.created_at) }}</td>
                        <td class="px-6 py-3">
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium" 
                                  :class="{
                                      'status-draft': assignment.status === 'assigned',
                                      'status-active': assignment.status === 'in_progress',
                                      'status-completed': assignment.status === 'completed',
                                      'badge-danger': assignment.status === 'cancelled'
                                  }">
                                {{ statusLabel(assignment.status) }}
                            </span>
                        </td>
                        <td class="px-6 py-3 text-right space-x-2">
                            <BaseButton v-if="['assigned', 'in_progress'].includes(assignment.status)"
                                    size="sm"
                                    variant="secondary"
                                    :loading="updatingId === assignment.id"
                                    :disabled="updatingId !== null && updatingId !== assignment.id"
                                    @click="openCancellation(assignment)">
                                {{ updatingId === assignment.id ? 'Memproses...' : 'Batalkan' }}
                            </BaseButton>
                        </td>
                    </tr>
                    <tr v-if="sortedAssignments.length === 0">
                        <td colspan="5" class="px-6 py-12 text-center">
                            <div class="font-semibold t-ink">Belum ada penugasan</div>
                            <p class="text-sm t-muted mt-1">Buat penugasan pertama untuk mulai mengatur training anggota.</p>
                            <BaseButton class="mt-4" :disabled="!hasEligibleLearners" @click="showForm = true">Buat penugasan</BaseButton>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Modal :show="Boolean(cancellationTarget)" max-width="md" @close="closeCancellation">
            <form class="p-6" @submit.prevent="cancelAssignment">
                <h2 class="font-display text-xl font-semibold t-ink">Batalkan penugasan</h2>
                <p class="mt-2 text-sm leading-6 t-muted">
                    Riwayat progres dan hasil tetap tersimpan. Penugasan yang dibatalkan tidak dapat dilanjutkan learner.
                </p>
                <BaseTextarea
                    v-model="cancellationForm.cancellation_reason"
                    class="mt-5"
                    label="Alasan pembatalan"
                    placeholder="Jelaskan alasan pembatalan"
                    :maxlength="1000"
                    :error="cancellationForm.errors.cancellation_reason"
                    :disabled="cancellationForm.processing"
                    required
                />
                <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <BaseButton type="button" variant="secondary" :disabled="cancellationForm.processing" @click="closeCancellation">Kembali</BaseButton>
                    <BaseButton type="submit" variant="danger" :loading="cancellationForm.processing" :disabled="!cancellationForm.cancellation_reason.trim()">
                        {{ cancellationForm.processing ? 'Memproses...' : 'Batalkan penugasan' }}
                    </BaseButton>
                </div>
            </form>
        </Modal>
    </AppLayout>
</template>
