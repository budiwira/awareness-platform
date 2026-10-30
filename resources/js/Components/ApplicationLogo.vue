<script setup>
import logoUrl from '../../images/brand/securaware-official-logo.png';

defineOptions({ inheritAttrs: false });

defineProps({
    alt: { type: String, default: 'SecurAware' },
});
</script>

<template>
    <img
        :src="logoUrl"
        :alt="alt"
        width="1112"
        height="162"
        v-bind="$attrs"
    />
</template>
