<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import RichContent from '@/Components/RichContent.vue';

const props = defineProps({ challenge: Object, review: { type: Object, default: null } });
const errors = computed(() => usePage().props.errors ?? {});
const flag = ref('');
const submitting = ref(false);
const revealing = ref(null);

const submitFlag = () => {
    submitting.value = true;
    router.post(route('user.ctf.submit', props.challenge.challenge_id), { flag: flag.value }, {
        preserveScroll: true,
        onError: () => { flag.value = ''; },
        onFinish: () => { submitting.value = false; },
    });
};
const reveal = (hint) => {
    revealing.value = hint.id;
    router.post(route('user.ctf.hints.reveal', [props.challenge.challenge_id, hint.id]), {
        challenge_version_id: props.challenge.challenge_version_id,
    }, { preserveScroll: true, onFinish: () => { revealing.value = null; } });
};
const difficultyBadge = (difficulty) => ({ beginner: 'success', intermediate: 'warning', advanced: 'danger' }[difficulty] ?? 'neutral');
const difficultyLabel = (difficulty) => ({ beginner: 'Pemula', intermediate: 'Menengah', advanced: 'Lanjutan' }[difficulty] ?? difficulty);
const hintMessage = (hint) => {
    if (hint.availability === 'sequence_locked') return 'Buka hint sebelumnya terlebih dahulu.';
    if (hint.availability === 'threshold_locked') return `Tersedia setelah ${hint.unlock_after_incorrect_attempts} percobaan salah.`;
    if (hint.availability === 'solved') return 'Challenge sudah diselesaikan.';
    return 'Hint siap dibuka.';
};
</script>

<template>
    <Head :title="challenge.title" />
    <AppLayout title="Detail Challenge CTF">
        <main class="fade-in mx-auto max-w-4xl space-y-6" aria-labelledby="ctf-title">
            <Link :href="route('user.ctf.index')" class="inline-flex min-h-11 items-center text-sm font-semibold t-muted transition hover:t-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" style="outline-color: var(--brand)">← Kembali ke katalog</Link>
            <section class="card p-5 sm:p-7">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div><p class="mb-2 text-sm t-muted">{{ challenge.category_label }}</p><h1 id="ctf-title" class="font-display text-2xl t-ink sm:text-3xl">{{ challenge.title }}</h1></div>
                    <BaseBadge :variant="difficultyBadge(challenge.difficulty)">{{ difficultyLabel(challenge.difficulty) }}</BaseBadge>
                </div>
                <p class="mt-4 t-muted">{{ challenge.description }}</p>
                <div class="mt-4 flex flex-wrap gap-4 text-sm font-semibold t-ink"><span>{{ challenge.solved ? challenge.awarded_points_snapshot : challenge.points }} poin</span><span>{{ challenge.attempt_count }} percobaan</span></div>
            </section>
            <section v-if="challenge.solved" class="card p-5 sm:p-7" aria-labelledby="solve-summary-title">
                <h2 id="solve-summary-title" class="font-display text-xl t-ink">Challenge selesai</h2>
                <p class="mt-2 t-muted">Hasil dan poin saat penyelesaian tersimpan sebagai bukti historis.</p>
            </section>
            <section v-else class="card p-5 sm:p-7" aria-labelledby="submit-title">
                <h2 id="submit-title" class="font-display text-xl t-ink">Kirim flag</h2>
                <p class="mt-2 text-sm t-muted">Flag diperiksa secara authoritative di server dan tidak disimpan dalam halaman ini.</p>
                <form class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-start" @submit.prevent="submitFlag">
                    <BaseInput v-model="flag" required placeholder="FLAG{...}" class="flex-1" :error="errors.flag" :disabled="submitting" autocomplete="off" />
                    <BaseButton type="submit" :loading="submitting">{{ submitting ? 'Memeriksa...' : 'Kirim flag' }}</BaseButton>
                </form>
            </section>
            <section class="card p-5 sm:p-7" aria-labelledby="hints-title">
                <h2 id="hints-title" class="font-display text-xl t-ink">Hint</h2>
                <p v-if="errors.hint" class="mt-3 rounded-xl p-3 text-sm" role="alert" style="background: var(--danger-bg); color: var(--danger)">{{ errors.hint }}</p>
                <p v-if="challenge.hints.length === 0" class="mt-3 t-muted">Challenge ini tidak memiliki hint.</p>
                <ol v-else class="mt-4 space-y-3">
                    <li v-for="hint in challenge.hints" :key="hint.id" class="rounded-2xl border p-4" style="border-color: var(--line)">
                        <div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-semibold t-ink">{{ hint.title || `Hint ${hint.position}` }}</h3><p class="mt-1 text-sm t-muted">{{ hintMessage(hint) }}</p></div><BaseBadge :variant="hint.unlocked ? 'success' : hint.availability === 'available' ? 'warning' : 'neutral'">{{ hint.unlocked ? 'Terbuka' : hint.availability === 'available' ? 'Tersedia' : 'Terkunci' }}</BaseBadge></div>
                        <RichContent v-if="hint.unlocked" :html="hint.body_html" class="mt-4" />
                        <BaseButton v-else-if="hint.availability === 'available'" class="mt-4" variant="secondary" :loading="revealing === hint.id" :disabled="revealing !== null" @click="reveal(hint)">{{ revealing === hint.id ? 'Membuka...' : 'Buka hint' }}</BaseButton>
                    </li>
                </ol>
            </section>
            <section v-if="challenge.solved" class="card p-5 sm:p-7" aria-labelledby="review-title">
                <h2 id="review-title" class="font-display text-xl t-ink">Review pembelajaran</h2>
                <p v-if="!review?.review_available" class="mt-3 t-muted">Review untuk versi historis ini belum tersedia.</p>
                <div v-else class="mt-5 space-y-6">
                    <div><h3 class="font-semibold t-ink">Penjelasan solusi</h3><RichContent class="mt-2" :html="review.solution_explanation_html" /></div>
                    <div><h3 class="font-semibold t-ink">Konsep keamanan</h3><RichContent class="mt-2" :html="review.security_concept_html" /></div>
                    <div v-if="review.common_mistakes_html"><h3 class="font-semibold t-ink">Kesalahan umum</h3><RichContent class="mt-2" :html="review.common_mistakes_html" /></div>
                    <div><h3 class="font-semibold t-ink">Remediasi</h3><RichContent class="mt-2" :html="review.remediation_html" /></div>
                </div>
            </section>
        </main>
    </AppLayout>
</template>
