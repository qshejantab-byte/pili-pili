<script setup>
defineProps({ label: { type: String, default: null } });
</script>

<template>
    <span class="inline-flex items-center gap-2 text-sm text-stone-500" role="status">
        <span class="size-4 animate-spin rounded-full border-2 border-stone-300 border-t-stone-700 motion-reduce:animate-none" aria-hidden="true" />
        <span v-if="label">{{ label }}</span>
    </span>
</template>
