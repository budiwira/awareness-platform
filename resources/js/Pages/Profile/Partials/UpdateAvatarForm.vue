<script setup>
import BaseButton from '@/Components/BaseButton.vue';
import InputError from '@/Components/InputError.vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

const user = usePage().props.auth.user;
const fileInput = ref(null);
const previewUrl = ref(user.avatar_path ? `/storage/${user.avatar_path}` : null);
const selectedFile = ref(null);
const clientError = ref(null);
const form = useForm({ avatar: null });
const acceptedTypes = ['image/jpeg', 'image/png', 'image/webp'];
const maximumBytes = 2 * 1024 * 1024;

const resetSelection = () => {
    form.avatar = null;
    selectedFile.value = null;
    if (fileInput.value) fileInput.value.value = '';
};

const handleFileChange = event => {
    const file = event.target.files[0];
    clientError.value = null;
    if (!file) return resetSelection();
    if (!acceptedTypes.includes(file.type)) {
        clientError.value = 'Format file belum didukung. Pilih JPG, PNG, atau WEBP.';
        return resetSelection();
    }
    if (file.size > maximumBytes) {
        clientError.value = 'Ukuran file melebihi 2 MB. Pilih foto yang lebih kecil.';
        return resetSelection();
    }

    form.avatar = file;
    selectedFile.value = `${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} MB`;
    const reader = new FileReader();
    reader.onload = previewEvent => { previewUrl.value = previewEvent.target.result; };
    reader.readAsDataURL(file);
};

const submit = () => form.post(route('profile.avatar'), {
    preserveScroll: true,
    onSuccess: resetSelection,
});
const initials = (user?.name ?? '?').split(' ').map(part => part[0]).slice(0, 2).join('').toUpperCase();
</script>

<template>
    <section>
        <header>
            <h2 class="font-display text-lg font-semibold t-ink">Foto profil</h2>
            <p class="mt-2 text-sm leading-6 t-muted">Gunakan foto JPG, PNG, atau WEBP dengan ukuran maksimum 2 MB.</p>
        </header>
        <form class="mt-6 space-y-5" @submit.prevent="submit">
            <div class="avatar-row">
                <div v-if="previewUrl" class="avatar-preview" role="img" aria-label="Pratinjau foto profil" :style="{ backgroundImage: `url(${previewUrl})` }" />
                <div v-else class="avatar-fallback" aria-label="Inisial pengguna">{{ initials }}</div>
                <div>
                    <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" aria-describedby="avatar-guidance" aria-label="Pilih file foto profil" @change="handleFileChange">
                    <BaseButton variant="secondary" @click="fileInput?.click()">Pilih foto</BaseButton>
                    <p id="avatar-guidance" class="mt-2 text-xs t-muted">JPG, PNG, atau WEBP. Maksimal 2 MB.</p>
                    <p v-if="selectedFile" class="mt-2 max-w-xs break-all text-xs font-semibold t-ink" role="status">Dipilih: {{ selectedFile }}</p>
                </div>
            </div>
            <InputError :message="clientError || form.errors.avatar" />
            <div class="flex flex-wrap items-center gap-4">
                <BaseButton type="submit" :loading="form.processing" :disabled="!form.avatar">{{ form.processing ? 'Mengunggah…' : 'Unggah foto' }}</BaseButton>
                <p v-if="form.recentlySuccessful" class="text-sm t-muted" role="status" aria-live="polite">Foto profil tersimpan.</p>
            </div>
        </form>
    </section>
</template>

<style scoped>
.avatar-row { display:flex; align-items:center; gap:20px; }
.avatar-preview,.avatar-fallback { width:88px; height:88px; flex:none; border:4px solid var(--surface-2); border-radius:999px; background-position:center; background-size:cover; box-shadow:0 0 0 1px var(--line); }
.avatar-fallback { display:grid; place-items:center; color:var(--identity-accent-fg); background:var(--identity-accent-bg); font-family:var(--font-display); font-size:1.35rem; font-weight:700; }
@media(max-width:460px) { .avatar-row { align-items:flex-start; flex-direction:column; } }
</style>
