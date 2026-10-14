<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

const props = defineProps({
    active: { type: String, default: '' },
});

const page = usePage();
const currentPath = computed(() => page.url.split(/[?#]/, 1)[0]);
const links = [
    { key: 'catalog', label: 'Katalog Skenario', route: 'tenant.ttx.scenarios.index', prefix: '/tenant/ttx/scenarios' },
    { key: 'exercises', label: 'Exercise', route: 'tenant.ttx.exercises.index', prefix: '/tenant/ttx/exercises' },
    { key: 'playbooks', label: 'Playbook', route: 'tenant.ttx.index', prefix: '/tenant/ttx/playbooks' },
    { key: 'sessions', label: 'Sessions', route: 'tenant.ttx.sessions.index', prefix: '/tenant/ttx/sessions' },
];

const activeKey = computed(() => {
    if (props.active) return props.active;
    if (currentPath.value === '/tenant/ttx') return 'playbooks';

    return links.find((item) => currentPath.value === item.prefix || currentPath.value.startsWith(`${item.prefix}/`))?.key ?? '';
});
</script>

<template>
    <nav class="tabletop-nav mb-6 flex flex-wrap gap-2" aria-label="Navigasi Tabletop">
        <Link
            v-for="item in links"
            :key="item.key"
            :href="route(item.route)"
            class="chip inline-flex min-h-[44px] items-center transition-colors duration-150"
            :class="activeKey === item.key ? 'chip-active' : ''"
            :aria-current="activeKey === item.key ? 'page' : undefined"
        >
            {{ item.label }}
        </Link>
    </nav>
</template>

<style scoped>
.tabletop-nav .chip:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.tabletop-nav .chip:active{transform:translateY(1px)}
</style>
