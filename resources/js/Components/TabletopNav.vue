<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    active: { type: String, default: '' },
});
</script>

<template>
    <nav class="tabletop-nav mb-6 flex flex-wrap gap-2" aria-label="Navigasi Tabletop">
        <Link :href="route('tenant.ttx.sessions.index')" class="chip min-h-[44px]" :class="active === 'sessions' ? 'chip-active' : ''" :aria-current="active === 'sessions' ? 'page' : undefined">Sessions</Link>
    </nav>
</template>

<style scoped>
.tabletop-nav .chip:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.tabletop-nav .chip:active{transform:translateY(1px)}
</style>
