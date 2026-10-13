<script setup>
import Modal from '@/Components/Modal.vue';
import BaseButton from '@/Components/BaseButton.vue';

defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, required: true },
    description: { type: String, required: true },
    confirmLabel: { type: String, required: true },
    processingLabel: { type: String, default: 'Memproses…' },
    cancelLabel: { type: String, default: 'Batal' },
    processing: { type: Boolean, default: false },
    destructive: { type: Boolean, default: false },
});

defineEmits(['cancel', 'confirm']);
</script>

<template>
    <Modal :show="show" max-width="lg" :closeable="!processing" @close="$emit('cancel')">
        <section class="p-6 sm:p-8">
            <h2 class="font-display text-xl font-semibold t-ink">{{ title }}</h2>
            <p class="mt-3 text-sm leading-6 t-muted">{{ description }}</p>
            <div class="mt-7 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <BaseButton variant="secondary" :disabled="processing" @click="$emit('cancel')">
                    {{ cancelLabel }}
                </BaseButton>
                <BaseButton
                    :variant="destructive ? 'danger' : 'primary'"
                    :loading="processing"
                    @click="$emit('confirm')"
                >
                    {{ processing ? processingLabel : confirmLabel }}
                </BaseButton>
            </div>
        </section>
    </Modal>
</template>
