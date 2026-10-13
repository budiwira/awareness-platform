<script setup>
import { nextTick, ref, watch } from "vue";
import axios from "axios";
import Modal from "@/Components/Modal.vue";

const props = defineProps({ show: Boolean, sessionId: [Number, String] });
const emit = defineEmits([
    "close",
    "cancelled",
    "conflict",
    "unknown-outcome",
    "access-lost",
    "processing-change",
]);
const reason = ref("");
const error = ref("");
const processing = ref(false);
const textarea = ref(null);

watch(
    () => props.show,
    async (show) => {
        if (!show) return;
        reason.value = "";
        error.value = "";
        await nextTick();
        textarea.value?.focus();
    },
);

const close = () => {
    if (!processing.value) emit("close");
};
const submit = async () => {
    if (processing.value || !reason.value.trim()) return;
    processing.value = true;
    emit("processing-change", true);
    error.value = "";
    try {
        await axios.post(route("tenant.ttx.sessions.cancel", props.sessionId), {
            cancellation_reason: reason.value,
        });
        emit("cancelled");
    } catch (failure) {
        const status = failure.response?.status;
        if ([401, 403, 404, 419].includes(status)) {
            emit("access-lost");
            return;
        }
        if (status === 409) {
            emit("conflict");
            return;
        }
        if (!status || status >= 500) {
            emit("unknown-outcome");
            return;
        }
        error.value =
            failure.response?.data?.errors?.cancellation_reason?.[0] ??
            failure.response?.data?.errors?.session?.[0] ??
            failure.response?.data?.message ??
            "Session tidak dapat dibatalkan.";
    } finally {
        processing.value = false;
        emit("processing-change", false);
    }
};
</script>

<template>
    <Modal :show="show" max-width="lg" :closeable="!processing" @close="close">
        <form class="p-6 sm:p-8" aria-labelledby="cancel-session-title" @submit.prevent="submit">
            <div class="danger-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.6 2.4 17.3A2 2 0 0 0 4.1 20h15.8a2 2 0 0 0 1.7-2.7L13.7 3.6a2 2 0 0 0-3.4 0Z" /></svg>
            </div>
            <h2 id="cancel-session-title" class="font-display mt-4 text-xl font-bold t-ink">Batalkan Session?</h2>
            <p class="cancel-copy mt-2 text-sm leading-6">Tindakan ini terminal dan tidak dapat dibuka kembali. Seluruh timeline, respons, dan bukti yang sudah tercatat tetap disimpan.</p>
            <label for="ttx-cancellation-reason" class="mt-6 block text-sm font-semibold t-ink">Alasan pembatalan</label>
            <textarea id="ttx-cancellation-reason" ref="textarea" v-model="reason" class="input mt-2 min-h-32 w-full resize-y" maxlength="2000" required :disabled="processing" :aria-invalid="Boolean(error)" :aria-describedby="error ? 'ttx-cancellation-error' : undefined" placeholder="Jelaskan alasan operasional pembatalan session." />
            <p class="cancel-counter mt-1 text-right text-xs">{{ reason.length }} / 2000</p>
            <p v-if="error" id="ttx-cancellation-error" class="cancel-error mt-2 text-sm" role="alert">{{ error }}</p>
            <div class="mt-7 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <button type="button" class="btn btn-secondary" :disabled="processing" @click="close">Kembali</button>
                <button type="submit" class="btn cancel-button" :disabled="processing || !reason.trim()">{{ processing ? "Membatalkan..." : "Batalkan Session" }}</button>
            </div>
        </form>
    </Modal>
</template>

<style scoped>
.danger-icon { display: grid; width: 3rem; height: 3rem; place-items: center; border-radius: var(--r-xl); background: color-mix(in srgb, var(--danger) 12%, transparent); color: var(--danger); }
.danger-icon svg { width: 1.5rem; height: 1.5rem; }
.cancel-copy, .cancel-counter { color: color-mix(in srgb, var(--muted) 65%, var(--ink)); }
.cancel-error { color: var(--danger); }
.cancel-button { border: 1px solid var(--danger); background: var(--danger); color: var(--white); transition: filter 160ms ease, transform 160ms ease, box-shadow 160ms ease; }
.cancel-button:hover { filter: brightness(.9); }
.cancel-button:active { transform: translateY(1px); }
.cancel-button:focus-visible { outline: 2px solid var(--danger); outline-offset: 3px; }
.cancel-button:disabled { cursor: not-allowed; opacity: .6; }
@media (prefers-reduced-motion: reduce) { .cancel-button { transition: none; } }
</style>
