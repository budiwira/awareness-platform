<script setup>
defineProps({
    runtime: { type: Object, required: true },
    actionBusy: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['reset', 'restart', 'exit']);
const formatDateTime = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(value))
    : '-';
</script>

<template>
    <div class="course-preview-banner-wrap">
        <section class="preview-banner fade-in" data-testid="preview-banner" aria-label="Mode Preview sebagai Learner">
            <div>
                <p class="font-display text-sm font-semibold t-ink">Preview sebagai Learner Â· {{ runtime.preview.version_state === 'draft' ? 'Draft' : 'Published' }} v{{ runtime.preview.version_number }}</p>
                <p class="mt-1 text-xs leading-5 t-muted">Progres ini sementara, tidak disimpan sebagai aktivitas Learner, dan dipertahankan hanya di tab browser ini hingga Preview direset, tab ditutup, atau token kedaluwarsa pada {{ formatDateTime(runtime.preview.expires_at) }}.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn btn-secondary" :disabled="actionBusy" @click="emit('reset')">{{ actionBusy ? 'Memproses...' : 'Reset Preview' }}</button>
                <a :href="runtime.preview.exit_url" class="btn btn-primary" @click="emit('exit')">Keluar Preview</a>
            </div>
        </section>
        <div v-if="error" class="preview-error" role="alert">
            <span>{{ error }}</span>
            <button type="button" class="btn btn-secondary" @click="emit('restart')">Mulai ulang Preview</button>
        </div>
    </div>
</template>

<style scoped>
.course-preview-banner-wrap { width:min(100% - 2rem,90rem); margin:1rem auto 0; }
.preview-banner { display:flex; align-items:center; justify-content:space-between; gap:1rem; border:1px solid var(--brand); border-radius:1rem; padding:1rem; background:var(--surface); box-shadow:var(--shadow-sm); }
.preview-error { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem; margin-top:.75rem; border:1px solid var(--danger); border-radius:.9rem; padding:.85rem 1rem; background:var(--danger-bg); color:var(--danger); font-size:.875rem; }
@media (max-width:640px) { .preview-banner { align-items:stretch; flex-direction:column; } }
</style>

