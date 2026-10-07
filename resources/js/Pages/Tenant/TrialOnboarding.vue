<script setup>
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    workspaceName: { type: String, required: true },
    durationDays: { type: Number, required: true },
});
</script>

<template>
    <Head title="Trial siap digunakan" />
    <main class="onboarding-page fade-in">
        <section class="onboarding-card" aria-labelledby="onboarding-title">
            <span class="status-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none"><path d="M5 12.5 9.2 17 19 7" /></svg>
            </span>
            <p class="eyebrow">Email terverifikasi</p>
            <h1 id="onboarding-title" class="font-display">Workspace trial Anda siap.</h1>
            <p>
                Selamat datang di {{ workspaceName }}. Akses trial Anda aktif selama
                {{ durationDays }} hari dan dapat mulai digunakan sekarang.
            </p>
            <Link :href="route('tenant.dashboard')" class="primary-action">
                Buka dashboard
                <svg viewBox="0 0 20 20" fill="none"><path d="M4 10h12m-5-5 5 5-5 5" /></svg>
            </Link>
        </section>
    </main>
</template>

<style scoped>
.onboarding-page{min-height:100vh;display:grid;place-items:center;padding:32px;background:var(--bg)}
.onboarding-card{width:min(100%,680px);padding:clamp(32px,7vw,72px);border:1px solid var(--line);border-radius:24px;background:var(--surface);box-shadow:var(--shadow-lg);text-align:center}
.status-mark{display:grid;place-items:center;width:64px;height:64px;margin:0 auto 24px;border-radius:20px;color:var(--ok);background:var(--ok-bg)}
.status-mark svg{width:34px;height:34px;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.eyebrow{margin:0 0 12px;color:var(--brand);font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
h1{margin:0;color:var(--ink);font-size:clamp(2.25rem,6vw,4rem);line-height:1;letter-spacing:-.055em}
.onboarding-card>p:last-of-type{max-width:530px;margin:22px auto 30px;color:var(--muted);font-size:16px;line-height:1.7}
.primary-action{display:inline-flex;align-items:center;justify-content:center;gap:10px;min-height:50px;padding:0 22px;border-radius:13px;color:var(--white);background:linear-gradient(135deg,var(--brand-strong),var(--brand));font-weight:800;box-shadow:0 12px 28px color-mix(in srgb,var(--brand) 24%,transparent);transition:transform .18s ease,filter .18s ease,box-shadow .18s ease}
.primary-action:hover,.primary-action:focus-visible{filter:brightness(1.06);transform:translateY(-1px);box-shadow:0 16px 34px color-mix(in srgb,var(--brand) 32%,transparent)}
.primary-action:active{transform:translateY(1px)}
.primary-action svg{width:19px;height:19px;stroke:currentColor;stroke-width:1.8}
@media(max-width:560px){.onboarding-page{padding:20px}.onboarding-card{border-radius:20px}}
@media(prefers-reduced-motion:reduce){.primary-action:hover{transform:none}}
</style>
