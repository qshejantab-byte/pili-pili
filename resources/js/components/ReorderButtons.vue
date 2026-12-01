<script setup>
import { useI18n } from 'vue-i18n';

defineProps({
    first: { type: Boolean, default: false },
    last: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    label: { type: String, required: true },
});
const emit = defineEmits(['move']);
const { t } = useI18n();
</script>

<template>
    <div class="flex shrink-0 gap-1">
        <button type="button" class="btn-secondary btn-sm" :disabled="disabled || first" :aria-label="t('common.moveUp', { name: label })" @click="emit('move', -1)">↑</button>
        <button type="button" class="btn-secondary btn-sm" :disabled="disabled || last" :aria-label="t('common.moveDown', { name: label })" @click="emit('move', 1)">↓</button>
    </div>
</template>
