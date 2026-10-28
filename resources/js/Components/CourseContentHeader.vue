<script setup>
defineProps({
    type: { type: String, required: true },
    title: { type: String, required: true },
    description: { type: String, default: '' },
});
</script>

<template>
    <header class="content-header" :class="`content-header-${type}`">
        <div class="content-header-copy">
            <p class="content-kicker">
                <span class="content-kicker-mark" aria-hidden="true" />
                <slot name="label" />
            </p>
            <h1 class="font-display content-title t-ink">{{ title }}</h1>
            <p v-if="description" class="content-description t-muted">{{ description }}</p>
            <slot name="meta" />
        </div>
        <div class="content-header-state"><slot name="state" /></div>
    </header>
</template>

<style scoped>
.content-header{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;padding:1.5rem 1.5rem 1.25rem}
.content-header-copy{min-width:0;max-width:52rem}.content-kicker{display:flex;align-items:center;gap:.55rem;color:var(--muted);font-size:.72rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase}.content-kicker-mark{width:1.5rem;height:.18rem;border-radius:999px;background:var(--brand)}
.content-title{margin-top:.65rem;font-size:clamp(1.45rem,3.5vw,2.1rem);font-weight:750;line-height:1.15;letter-spacing:-.02em}.content-description{margin-top:.75rem;max-width:44rem;font-size:.95rem;line-height:1.65}.content-header-state{flex:none}
.content-header-video .content-kicker-mark{background:var(--ok)}.content-header-quiz .content-kicker-mark{background:var(--brand)}.content-header-case-study .content-kicker-mark{background:var(--warn)}
@media(min-width:640px){.content-header{padding:2rem 2rem 1.5rem}}
@media(max-width:480px){.content-header{flex-direction:column}.content-header-state{order:-1;align-self:flex-end;margin-bottom:-2.1rem}.content-title{padding-right:1rem}}
</style>

