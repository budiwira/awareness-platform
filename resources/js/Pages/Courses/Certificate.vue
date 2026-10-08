<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({ certificate: { type: Object, required: true }, back_url: { type: String, required: true } });
const formatDate = (value) => value ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(value)) : '—';
const printCertificate = () => window.print();
</script>

<template>
    <Head title="Sertifikat Course" />
    <AppLayout title="Sertifikat Course">
        <div class="print-actions mb-6 flex flex-wrap items-center justify-between gap-3 fade-in"><Link :href="back_url" class="btn btn-secondary">← Kembali</Link><button type="button" class="btn btn-primary" @click="printCertificate">Cetak / Simpan PDF</button></div>
        <article class="certificate mx-auto fade-in" aria-labelledby="certificate-title">
            <div class="certificate-frame">
                <div class="brand-mark" aria-hidden="true">SA</div>
                <p class="brand-name">SecurAware</p>
                <p class="eyebrow">Certificate of Completion</p>
                <h1 id="certificate-title" class="certificate-title">Sertifikat Penyelesaian</h1>
                <p class="presented">Dengan bangga diberikan kepada</p>
                <p class="learner-name">{{ certificate.learner_name }}</p>
                <p class="completion-copy">atas keberhasilan menyelesaikan Course</p>
                <h2 class="course-title">{{ certificate.course_title }}</h2>
                <p class="version">{{ certificate.course_version }}</p>
                <div class="certificate-meta"><div><span>Diterbitkan</span><strong>{{ formatDate(certificate.issued_at) }}</strong></div><div><span>Kode referensi</span><strong class="reference">{{ certificate.verification_code }}</strong></div></div>
            </div>
        </article>
    </AppLayout>
</template>

<style scoped>
.certificate { max-width: 70rem; color: #172033; background: #fff; border: 1px solid #d8deea; padding: clamp(1rem, 3vw, 2rem); box-shadow: 0 20px 60px rgb(15 23 42 / .16); }
.certificate-frame { min-height: 42rem; border: 2px solid #4f46e5; padding: clamp(2rem, 6vw, 5rem); text-align: center; background: radial-gradient(circle at top, #eef2ff 0, #fff 42%); }
.brand-mark { width: 3.5rem; height: 3.5rem; margin: 0 auto; display: grid; place-items: center; border-radius: 1rem; background: #4f46e5; color: #fff; font-weight: 800; }
.brand-name { margin-top: .75rem; font-weight: 700; letter-spacing: .08em; }.eyebrow { margin-top: 3rem; color: #4f46e5; font-size: .78rem; font-weight: 800; letter-spacing: .2em; text-transform: uppercase; }
.certificate-title { margin-top: .75rem; font-family: var(--font-display); font-size: clamp(2rem, 5vw, 3.5rem); font-weight: 700; }.presented,.completion-copy { margin-top: 2rem; color: #526078; }.learner-name { margin-top: .75rem; font-family: var(--font-display); font-size: clamp(1.8rem, 4vw, 3rem); font-weight: 700; color: #312e81; }.course-title { margin-top: .75rem; font-family: var(--font-display); font-size: clamp(1.4rem, 3vw, 2rem); font-weight: 700; }.version { margin-top: .5rem; color: #526078; }.certificate-meta { margin-top: 4rem; display: grid; gap: 1.5rem; grid-template-columns: repeat(2,minmax(0,1fr)); border-top: 1px solid #d8deea; padding-top: 1.5rem; text-align: left; }.certificate-meta span { display: block; color: #64748b; font-size: .75rem; text-transform: uppercase; letter-spacing: .08em; }.certificate-meta strong { display: block; margin-top: .35rem; }.reference { overflow-wrap: anywhere; font-family: ui-monospace, monospace; font-size: .8rem; }
@media (max-width: 640px) { .certificate-meta { grid-template-columns: 1fr; }.certificate-frame { min-height: 0; } }
@media print { :global(body) { background: #fff !important; } :global(aside), :global(header), .print-actions { display: none !important; } :global(main) { padding: 0 !important; } .certificate { max-width: none; border: 0; box-shadow: none; padding: 0; break-inside: avoid; }.certificate-frame { min-height: 95vh; } }
@media (prefers-reduced-motion: reduce) { .certificate { animation: none; } }
</style>
