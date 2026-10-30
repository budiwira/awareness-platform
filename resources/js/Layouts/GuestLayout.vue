<script setup>
import { Link } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

defineProps({
    eyebrow: { type: String, default: 'Security Platform' },
    title: { type: String, required: true },
    description: { type: String, default: '' },
});

const theme = ref('light');
const toggleTheme = () => {
    theme.value = theme.value === 'light' ? 'dark' : 'light';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
};
onMounted(() => {
    theme.value = localStorage.getItem('theme') || 'light';
    document.documentElement.dataset.theme = theme.value;
});
</script>

<template>
    <main class="guest-shell fade-in">
        <header class="guest-header">
            <Link href="/" class="guest-brand" aria-label="SecurAware - beranda">
                <ApplicationLogo class="guest-brand-logo" />
            </Link>
            <button type="button" class="theme-toggle" :aria-label="theme === 'light' ? 'Aktifkan mode gelap' : 'Aktifkan mode terang'" @click="toggleTheme">
                <svg v-if="theme === 'light'" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.8A9 9 0 1111.2 3 7 7 0 0021 12.8z" /></svg>
                <svg v-else aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4" /><path stroke-linecap="round" d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></svg>
            </button>
        </header>
        <section class="guest-stage" aria-labelledby="guest-title">
            <div class="guest-glow guest-glow--one" aria-hidden="true"></div><div class="guest-glow guest-glow--two" aria-hidden="true"></div>
            <article class="guest-card">
                <div class="guest-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="10" width="14" height="10" rx="2" /><path stroke-linecap="round" d="M8 10V7a4 4 0 018 0v3" /></svg></div>
                <p class="guest-eyebrow">{{ eyebrow }}</p><h1 id="guest-title" class="font-display">{{ title }}</h1><p v-if="description" class="guest-description">{{ description }}</p>
                <div class="guest-content"><slot /></div>
            </article>
        </section>
        <footer class="guest-footer"><span>&copy; {{ new Date().getFullYear() }} SecurAware</span><Link href="/login">Kembali ke masuk</Link></footer>
    </main>
</template>

<style scoped>
.guest-shell{min-height:100vh;display:grid;grid-template-rows:auto 1fr auto;background:var(--public-auth-page-bg);color:var(--public-text);font-family:Inter,sans-serif;overflow:hidden}.guest-header{min-height:76px;display:flex;align-items:center;justify-content:space-between;padding:14px clamp(20px,5vw,72px);border-bottom:1px solid var(--public-border);background:var(--public-bg)}.guest-brand{min-height:44px;display:inline-flex;align-items:center;gap:11px;color:var(--public-text);border-radius:12px}.guest-brand span{display:grid;line-height:1.15}.guest-brand strong{font-size:1rem;font-weight:700}.guest-brand small{margin-top:3px;color:var(--public-text-muted);font-size:.68rem}.theme-toggle{width:44px;height:44px;display:grid;place-items:center;border:1px solid var(--public-border);border-radius:12px;color:var(--public-text-muted);background:var(--public-surface);transition:color .18s ease,border-color .18s ease,background .18s ease,transform .15s ease}.theme-toggle:hover{color:var(--public-text);border-color:var(--public-brand);background:var(--public-brand-soft)}.theme-toggle:active{transform:translateY(1px)}.theme-toggle svg{width:20px;height:20px}.guest-stage{position:relative;display:grid;place-items:center;padding:52px 20px}.guest-glow{position:absolute;border-radius:999px;pointer-events:none;opacity:.7}.guest-glow--one{width:260px;height:260px;top:4%;left:8%;background:color-mix(in srgb,var(--public-brand) 12%,transparent)}.guest-glow--two{width:220px;height:220px;right:7%;bottom:3%;background:color-mix(in srgb,var(--public-brand) 8%,transparent)}.guest-card{position:relative;width:min(100%,500px);padding:clamp(28px,5vw,44px);border:1px solid var(--public-border);border-radius:24px;background:var(--public-surface);box-shadow:var(--public-shadow)}.guest-icon{width:46px;height:46px;display:grid;place-items:center;margin:0 auto 16px;border-radius:14px;color:var(--public-brand-on-soft);background:var(--public-brand-soft)}.guest-icon svg{width:22px;height:22px}.guest-eyebrow{margin:0;color:var(--public-brand);font-size:.72rem;font-weight:700;letter-spacing:.12em;text-align:center;text-transform:uppercase}.guest-card h1{margin:8px 0 0;font-size:clamp(1.65rem,5vw,2rem);line-height:1.2;text-align:center}.guest-description{max-width:390px;margin:12px auto 0;color:var(--public-text-muted);font-size:.9rem;line-height:1.6;text-align:center}.guest-content{margin-top:28px}.guest-footer{min-height:64px;display:flex;align-items:center;justify-content:space-between;gap:20px;padding:12px clamp(20px,5vw,72px);color:var(--public-text-muted);background:var(--public-footer-bg);font-size:.75rem}.guest-footer a{min-height:44px;display:inline-flex;align-items:center;color:var(--public-text-muted);text-decoration:underline;text-underline-offset:3px}.guest-footer a:hover{color:var(--public-text)}.guest-shell :deep(input){min-height:48px;border-color:var(--public-input-border);border-radius:12px;color:var(--public-text);background:var(--public-input-bg)}.guest-shell :deep(input:focus){border-color:var(--public-brand);box-shadow:0 0 0 3px color-mix(in srgb,var(--public-brand) 18%,transparent)}.guest-shell :deep(label){color:var(--public-text)}.guest-shell :deep(.base-btn){width:100%;background:var(--public-button-primary);color:var(--public-button-primary-text)}.guest-shell :deep(.base-btn:hover:not(:disabled)){background:var(--public-brand-hover)}.guest-shell :focus-visible{outline:2px solid var(--public-focus);outline-offset:3px}@media(max-width:520px){.guest-header{min-height:68px}.guest-stage{align-items:start;padding:24px 16px}.guest-card{padding:28px 20px;border-radius:20px}.guest-footer{justify-content:center;flex-wrap:wrap}}@media(prefers-reduced-motion:reduce){.theme-toggle{transition:none}}
.guest-brand{gap:0}.guest-brand-logo{display:block;width:188px;height:auto}
</style>
