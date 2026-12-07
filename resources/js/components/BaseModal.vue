<script setup>
import { X } from 'lucide-vue-next';
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { clearDoneToasts } from '../composables/feedback';

/**
 * Dialog: a bottom sheet on phones, a centred panel from tablets up. Escape and the backdrop close it, focus
 * moves inside and stays there, and the page behind does not scroll. Footer actions go in the #footer slot.
 */
const props = defineProps({
    title: { type: String, required: true },
    description: { type: String, default: null },
    size: { type: String, default: 'md' }, // sm | md | lg | xl
    dismissible: { type: Boolean, default: true },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const dialog = ref(null);
const titleId = `dlg-${Math.random().toString(36).slice(2, 8)}`;
const width = computed(() => ({ sm: 'sm:max-w-md', md: 'sm:max-w-xl', lg: 'sm:max-w-3xl', xl: 'sm:max-w-5xl' })[props.size] ?? 'sm:max-w-xl');
let previous = null;

function close() {
    if (props.dismissible) emit('close');
}

function focusables() {
    return [...(dialog.value?.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? [])];
}

function onKey(e) {
    if (e.key === 'Escape') {
        e.stopPropagation();
        close();
        return;
    }
    if (e.key !== 'Tab') return;
    const items = focusables();
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
    }
}

onMounted(async () => {
    clearDoneToasts();
    previous = document.activeElement;
    document.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
    await nextTick();
    const target = dialog.value?.querySelector('[autofocus], input:not([type=hidden]), select, textarea')
        ?? dialog.value?.querySelector('.dialog-body button, .dialog-foot button')
        ?? dialog.value?.querySelector('button');
    target?.focus();
});
onUnmounted(() => {
    document.removeEventListener('keydown', onKey);
    document.body.style.overflow = '';
    previous?.focus?.();
});
</script>

<template>
    <Teleport to="body" :disabled="false">
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-night-950/55 backdrop-blur-[2px] animate-fade sm:items-center sm:p-6" @click.self="close">
            <div
                ref="dialog"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="titleId"
                :aria-label="title"
                class="flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-[1.5rem] bg-white shadow-(--shadow-float) ring-1 ring-night-950/10 animate-sheet sm:rounded-[1.375rem]"
                :class="width"
            >
                <div class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-full bg-stone-300 sm:hidden" aria-hidden="true" />
                <header class="flex shrink-0 items-start justify-between gap-4 px-5 pt-3 pb-3 sm:px-6 sm:pt-5">
                    <div class="min-w-0">
                        <h2 :id="titleId" class="text-lg leading-snug font-semibold tracking-tight sm:text-[1.3125rem]">{{ title }}</h2>
                        <p v-if="description" class="mt-1 text-sm text-stone-600">{{ description }}</p>
                    </div>
                    <button v-if="dismissible" type="button" class="btn-ghost btn-icon -mr-2 rounded-full text-stone-500" :aria-label="t('common.close')" @click="emit('close')">
                        <X class="size-5" aria-hidden="true" />
                    </button>
                </header>
                <div class="dialog-body min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-5 sm:px-6 sm:pb-6">
                    <slot />
                </div>
                <footer v-if="$slots.footer" class="dialog-foot flex shrink-0 flex-wrap items-center justify-end gap-2 border-t border-line bg-surface-2/70 px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6">
                    <slot name="footer" />
                </footer>
            </div>
        </div>
    </Teleport>
</template>
