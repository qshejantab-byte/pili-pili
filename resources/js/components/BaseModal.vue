<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps({ title: { type: String, required: true } });
const emit = defineEmits(['close']);
const { t } = useI18n();
const dialog = ref(null);

function onKey(e) {
    if (e.key === 'Escape') emit('close');
}
onMounted(() => {
    document.addEventListener('keydown', onKey);
    dialog.value?.querySelector('input, select, button')?.focus();
});
onUnmounted(() => document.removeEventListener('keydown', onKey));
</script>

<template>
    <div class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 sm:items-center sm:p-4" @click.self="emit('close')">
        <div ref="dialog" role="dialog" aria-modal="true" :aria-label="title" class="max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:max-w-2xl sm:rounded-2xl sm:p-6">
            <div class="mb-4 flex items-center justify-between gap-4">
                <h2 class="text-xl font-bold">{{ title }}</h2>
                <button type="button" class="btn-secondary min-h-10 px-3" :aria-label="t('common.close')" @click="emit('close')">✕</button>
            </div>
            <slot />
        </div>
    </div>
</template>
