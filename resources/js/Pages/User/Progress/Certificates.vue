<script setup>
import { onBeforeUnmount, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import EmptyState from '@/Components/EmptyState.vue';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    certificates: { type: Object, default: () => ({ data: [] }) },
    error: { type: String, default: null },
});

const isLoading = ref(false);
const stopStart = router.on('start', () => { isLoading.value = true; });
const stopFinish = router.on('finish', () => { isLoading.value = false; });

onBeforeUnmount(() => {
    stopStart();
    stopFinish();
});

const formatDate = value => value
    ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(value))
    : 'Tidak tersedia';

const retry = () => router.reload({ only: ['certificates', 'error'] });
</script>

<template>
    <Head title="Certificates" />

    <AppLayout title="Certificates">
        <div class="evidence-page mx-auto max-w-6xl space-y-7 fade-in" data-testid="certificates-page">
            <header class="evidence-hero" aria-labelledby="certificates-title">
                <div class="evidence-hero__icon" aria-hidden="true">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="m8.5 14.5-1.5 7.5 5-3 5 3-1.5-7.5" />
                    </svg>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.16em]" style="color: var(--brand-contrast)">Progres</p>
                    <h1 id="certificates-title" class="mt-1 font-display text-3xl font-bold t-ink sm:text-4xl">Certificates</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 t-muted sm:text-base">Sertifikat Anda diterbitkan setelah menyelesaikan penugasan pembelajaran yang memenuhi syarat.</p>
                </div>
            </header>

            <section v-if="isLoading" class="grid gap-4 md:grid-cols-2" role="status" aria-live="polite" aria-label="Memuat Certificates" data-testid="certificates-loading">
                <div v-for="item in 4" :key="item" class="card space-y-4 p-5 sm:p-6">
                    <div class="flex items-center justify-between gap-4"><div class="skeleton h-6 w-24" /><div class="skeleton h-10 w-10 rounded-xl" /></div>
                    <div class="skeleton h-6 w-4/5" />
                    <div class="skeleton h-4 w-24" />
                    <div class="grid grid-cols-2 gap-3"><div class="skeleton h-14" /><div class="skeleton h-14" /></div>
                    <div class="skeleton h-11 w-40" />
                </div>
                <span class="sr-only">Certificates sedang dimuat.</span>
            </section>

            <section v-else-if="error" class="card flex flex-col items-start gap-4 p-6" role="alert" aria-labelledby="certificates-error-title">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl badge-warn" aria-hidden="true">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.7 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" /></svg>
                </div>
                <div>
                    <h2 id="certificates-error-title" class="font-display text-xl font-semibold t-ink">Certificates belum dapat dimuat</h2>
                    <p class="mt-1 text-sm leading-6 t-muted">{{ error }}</p>
                </div>
                <button type="button" class="btn btn-primary min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" @click="retry">Coba lagi</button>
            </section>

            <template v-else-if="certificates.data.length">
                <ul class="grid gap-4 md:grid-cols-2" aria-label="Daftar sertifikat">
                    <li v-for="certificate in certificates.data" :key="certificate.view_url">
                        <article class="certificate-card card flex h-full flex-col p-5 sm:p-6">
                            <div class="flex items-start justify-between gap-4">
                                <span class="badge badge-ok">{{ certificate.status_label }}</span>
                                <div class="certificate-card__icon" aria-hidden="true">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12Z" /><path stroke-linecap="round" stroke-linejoin="round" d="m8.5 14.5-1.5 7.5 5-3 5 3-1.5-7.5" /></svg>
                                </div>
                            </div>
                            <h2 class="mt-5 font-display text-xl font-bold leading-snug t-ink">{{ certificate.course_title }}</h2>
                            <p class="mt-1 text-sm t-muted">Course {{ certificate.course_version }}</p>
                            <dl class="mt-5 grid gap-3 sm:grid-cols-2">
                                <div class="evidence-meta">
                                    <dt>Diterbitkan</dt>
                                    <dd><time :datetime="certificate.issued_at">{{ formatDate(certificate.issued_at) }}</time></dd>
                                </div>
                                <div class="evidence-meta">
                                    <dt>Diselesaikan</dt>
                                    <dd><time :datetime="certificate.completed_at">{{ formatDate(certificate.completed_at) }}</time></dd>
                                </div>
                            </dl>
                            <Link :href="certificate.view_url" class="btn btn-secondary mt-6 min-h-[44px] self-start focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] focus-visible:ring-offset-2" :aria-label="`Lihat sertifikat ${certificate.course_title}`">
                                Lihat sertifikat
                                <svg class="h-4 w-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6" /></svg>
                            </Link>
                        </article>
                    </li>
                </ul>

                <nav v-if="certificates.last_page > 1" class="pagination-card" aria-label="Paginasi Certificates">
                    <Link v-if="certificates.prev_page_url" :href="certificates.prev_page_url" preserve-scroll class="pagination-link" rel="prev">Sebelumnya</Link>
                    <span v-else class="pagination-link is-disabled" aria-disabled="true">Sebelumnya</span>
                    <p class="text-sm tabular-nums t-muted">Halaman {{ certificates.current_page }} dari {{ certificates.last_page }}</p>
                    <Link v-if="certificates.next_page_url" :href="certificates.next_page_url" preserve-scroll class="pagination-link" rel="next">Berikutnya</Link>
                    <span v-else class="pagination-link is-disabled" aria-disabled="true">Berikutnya</span>
                </nav>
            </template>

            <section v-else class="card" aria-label="Certificates kosong">
                <EmptyState title="Belum ada sertifikat" message="Sertifikat akan muncul di sini setelah Anda menyelesaikan pembelajaran yang memenuhi syarat.">
                    <template #icon>
                        <svg class="mx-auto mb-3 h-10 w-10" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="var(--brand)" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12Z" /><path stroke-linecap="round" stroke-linejoin="round" d="m8.5 14.5-1.5 7.5 5-3 5 3-1.5-7.5" /></svg>
                    </template>
                </EmptyState>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.evidence-hero { display:flex; align-items:flex-start; gap:1rem; border:1px solid var(--line); border-radius:var(--r-card); padding:clamp(1.25rem,4vw,2rem); background:linear-gradient(135deg,var(--surface),var(--surface-2)); box-shadow:var(--shadow-sm); }
.evidence-hero__icon,.certificate-card__icon { display:grid; flex:none; place-items:center; border-radius:1rem; background:var(--brand-soft); color:var(--brand-contrast); }
.evidence-hero__icon { width:3rem; height:3rem; }.certificate-card__icon { width:2.5rem; height:2.5rem; }
.certificate-card { box-shadow:var(--shadow-sm); transition:border-color 180ms ease,box-shadow 180ms ease,transform 180ms ease; }
.certificate-card:hover { border-color:var(--card-hover); box-shadow:var(--shadow-md); transform:translateY(-2px); }
.evidence-meta { border-radius:1rem; padding:.8rem; background:var(--surface-2); }.evidence-meta dt { color:var(--ink); font-size:.75rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; }.evidence-meta dd { margin-top:.3rem; color:var(--ink); font-size:.875rem; font-weight:600; }
.pagination-card { display:flex; align-items:center; justify-content:space-between; gap:.75rem; border:1px solid var(--line); border-radius:1.25rem; padding:.75rem; background:var(--surface); }
.pagination-link { display:inline-flex; min-height:44px; align-items:center; justify-content:center; border-radius:999px; padding:.55rem 1rem; color:var(--ink); font-size:.875rem; font-weight:600; transition:background-color 150ms ease,transform 150ms ease; }.pagination-link:hover { background:var(--surface-2); }.pagination-link:active { transform:translateY(1px); }.pagination-link:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }.pagination-link.is-disabled { color:var(--muted); opacity:.6; }
@media (max-width:480px) { .evidence-hero { flex-direction:column; }.pagination-card { flex-wrap:wrap; }.pagination-card p { order:-1; width:100%; text-align:center; } }
@media (prefers-reduced-motion:reduce) { .certificate-card { transition:none; }.certificate-card:hover { transform:none; } }
</style>
