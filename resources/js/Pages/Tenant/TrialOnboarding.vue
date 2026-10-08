<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';

const props = defineProps({
    organizationName: { type: String, default: '' },
});

const form = useForm({ organization_name: props.organizationName });
const submit = () => form.post(route('trial.onboarding.store'), { preserveScroll: true });
</script>

<template>
    <Head title="Trial siap digunakan" />
    <main class="onboarding-page fade-in">
        <section class="onboarding-card" aria-labelledby="onboarding-title">
            <span class="status-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none"><path d="M4 20h16M6 20V8l6-4 6 4v12M9 11h2m2 0h2m-6 4h2m2 0h2" /></svg>
            </span>
            <p class="eyebrow">Email terverifikasi</p>
            <h1 id="onboarding-title" class="font-display">Lengkapi organisasi Anda.</h1>
            <p>
                Beri nama workspace agar tim Anda mengenali organisasi ini. Anda dapat langsung
                menggunakan Free Trial setelah langkah singkat ini.
            </p>
            <form class="onboarding-form" @submit.prevent="submit">
                <BaseInput
                    id="organization-name"
                    v-model="form.organization_name"
                    label="Nama organisasi"
                    placeholder="Contoh: PT Nusantara Aman"
                    :error="form.errors.organization_name"
                    required
                />
                <BaseButton type="submit" size="lg" :loading="form.processing" :disabled="form.processing">
                    {{ form.processing ? 'Menyiapkan organisasi…' : 'Simpan dan buka dashboard' }}
                </BaseButton>
            </form>
        </section>
    </main>
</template>

<style scoped>
.onboarding-page{min-height:100vh;display:grid;place-items:center;padding:32px;background:var(--bg)}
.onboarding-card{width:min(100%,680px);padding:clamp(32px,7vw,72px);border:1px solid var(--line);border-radius:24px;background:var(--surface);box-shadow:var(--shadow-lg);text-align:center}
.status-mark{display:grid;place-items:center;width:64px;height:64px;margin:0 auto 24px;border-radius:20px;color:var(--ok);background:var(--ok-bg)}
.status-mark svg{width:34px;height:34px;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.eyebrow{margin:0 0 12px;color:var(--brand-chip-text);font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
h1{margin:0;color:var(--ink);font-size:clamp(2.25rem,6vw,4rem);line-height:1;letter-spacing:-.055em}
.onboarding-card>p:last-of-type{max-width:530px;margin:22px auto 30px;color:var(--muted);font-size:16px;line-height:1.7}
.onboarding-form{display:grid;gap:20px;max-width:480px;margin:0 auto;text-align:left}
.onboarding-form :deep(.base-btn){width:100%}
@media(max-width:560px){.onboarding-page{padding:20px}.onboarding-card{padding:32px 22px;border-radius:20px}}
</style>
