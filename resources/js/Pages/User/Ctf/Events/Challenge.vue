<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import RichContent from '@/Components/RichContent.vue';

const props = defineProps({ event: { type: Object, required: true }, challenge: { type: Object, required: true }, review: { type: Object, default: null } });
const pageErrors = computed(() => usePage().props.errors ?? {});
const form = useForm({ flag: '' });
const canSubmit = computed(() => props.event.status === 'active' && !props.challenge.solved);
const difficultyLabel = (difficulty) => ({ beginner: 'Pemula', intermediate: 'Menengah', advanced: 'Lanjutan' }[difficulty] ?? difficulty);
const statusCopy = computed(() => {
    if (props.event.status === 'scheduled') return 'Submission belum tersedia sebelum Event dimulai.';
    if (props.event.status === 'completed') return 'Event telah selesai. Challenge ini hanya dapat dibaca.';
    if (props.event.status === 'cancelled') return 'Event dibatalkan. Gameplay dan review tidak tersedia.';
    if (props.challenge.solved) return 'Challenge ini sudah diselesaikan.';
    return 'Masukkan flag untuk diverifikasi secara authoritative oleh server.';
});
const submit = () => form.post(route('user.ctf.events.challenges.submit', [props.event.id, props.challenge.id]), {
    preserveScroll: true,
    onFinish: () => form.reset('flag'),
});
</script>

<template>
    <Head :title="challenge.title" />
    <AppLayout title="Challenge Event">
        <main class="fade-in mx-auto max-w-5xl space-y-6" aria-labelledby="challenge-title">
            <Link :href="route('user.ctf.events.show', event.id)" class="inline-flex min-h-11 items-center gap-2 rounded-lg text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">
                <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6" stroke-linecap="round" stroke-linejoin="round" /></svg>
                Kembali ke {{ event.title }}
            </Link>

            <section class="hero-brand overflow-hidden rounded-2xl px-6 py-8 shadow-sm sm:px-8" aria-labelledby="challenge-title">
                <div class="flex flex-wrap items-start justify-between gap-4"><div><p class="text-sm font-semibold uppercase tracking-wider t-on-hero">{{ challenge.category_label }} · {{ difficultyLabel(challenge.difficulty) }}</p><h1 id="challenge-title" class="mt-2 font-display text-3xl t-on-hero sm:text-4xl">{{ challenge.title }}</h1></div><BaseBadge :variant="challenge.solved ? 'success' : 'neutral'">{{ challenge.solved ? `Selesai · ${challenge.points_snapshot} poin` : `${challenge.points_snapshot} poin` }}</BaseBadge></div>
                <p class="mt-4 max-w-3xl whitespace-pre-line text-sm leading-6 t-on-hero-muted">{{ challenge.description }}</p>
            </section>

            <section class="card p-5 sm:p-7" aria-labelledby="submission-title">
                <h2 id="submission-title" class="font-display text-xl t-ink">{{ canSubmit ? 'Kirim flag' : 'Status Challenge' }}</h2>
                <p class="mt-2 text-sm leading-6 t-muted">{{ statusCopy }}</p>
                <form v-if="canSubmit" class="mt-5 space-y-3" @submit.prevent="submit">
                    <BaseInput id="event-flag" v-model="form.flag" label="Flag" placeholder="FLAG{...}" autocomplete="off" required :disabled="form.processing" :error="form.errors.flag ?? pageErrors.flag" hint="Input dibersihkan setelah setiap percobaan dan tidak disimpan di sesi." />
                    <BaseButton type="submit" :loading="form.processing" :disabled="form.processing || !form.flag.trim()">{{ form.processing ? 'Memeriksa...' : 'Kirim flag' }}</BaseButton>
                </form>
                <p v-else-if="challenge.solved" class="mt-4 inline-flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold" role="status" style="background: var(--status-completed-bg); color: var(--status-completed-fg)">
                    <svg class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m5 12 4 4L19 6" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    Challenge ini sudah diselesaikan. {{ challenge.points_snapshot }} poin dicatat sebagai bukti Event yang sah.
                </p>
            </section>

            <section v-if="event.status === 'active'" class="card p-5 sm:p-7" aria-labelledby="hints-disabled-title">
                <h2 id="hints-disabled-title" class="font-display text-xl t-ink">Hint</h2><p class="mt-2 text-sm t-muted">Hint dinonaktifkan selama Event aktif. Tidak ada konten hint tersembunyi yang dikirim ke halaman ini.</p>
            </section>

            <section v-if="event.status === 'completed'" class="card p-5 sm:p-7" aria-labelledby="review-title">
                <h2 id="review-title" class="font-display text-xl t-ink">Review Challenge</h2>
                <p v-if="!review?.review_available" class="mt-3 text-sm t-muted">Review untuk versi Event ini belum tersedia.</p>
                <div v-else class="mt-6 grid gap-6 md:grid-cols-2">
                    <article><h3 class="font-semibold t-ink">Penjelasan solusi</h3><RichContent class="mt-2" :html="review.solution_explanation_html" /></article>
                    <article><h3 class="font-semibold t-ink">Konsep keamanan</h3><RichContent class="mt-2" :html="review.security_concept_html" /></article>
                    <article v-if="review.common_mistakes_html"><h3 class="font-semibold t-ink">Kesalahan umum</h3><RichContent class="mt-2" :html="review.common_mistakes_html" /></article>
                    <article><h3 class="font-semibold t-ink">Remediasi</h3><RichContent class="mt-2" :html="review.remediation_html" /></article>
                </div>
            </section>

            <Link :href="`${route('user.ctf.events.show', event.id)}#event-leaderboard`" class="btn btn-secondary min-h-11 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">Lihat leaderboard Event</Link>
        </main>
    </AppLayout>
</template>
