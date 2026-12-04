<script setup>
import { CircleAlert, CircleCheck, Info, X } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';
import { dismissToast, toasts } from '../../composables/feedback';

const { t } = useI18n();
const icon = { ok: CircleCheck, bad: CircleAlert, info: Info };
const tone = { ok: 'text-emerald-400', bad: 'text-red-400', info: 'text-sky-300' };
</script>

<template>
    <div class="pointer-events-none fixed inset-x-0 bottom-[calc(6.5rem+env(safe-area-inset-bottom))] z-[60] flex flex-col items-center gap-2 px-4 md:bottom-6 md:items-end md:pr-6" aria-live="polite" role="status">
        <TransitionGroup enter-from-class="translate-y-2 opacity-0" enter-active-class="transition duration-200" leave-to-class="opacity-0" leave-active-class="transition duration-150">
            <div v-for="x in toasts" :key="x.id" class="surface-night pointer-events-auto flex w-full max-w-sm items-center gap-3 rounded-2xl py-2.5 pr-2 pl-4 text-[0.9375rem] font-medium shadow-(--shadow-float) ring-1 ring-white/10">
                <component :is="icon[x.tone] || Info" class="size-5 shrink-0" :class="tone[x.tone]" aria-hidden="true" />
                <span class="min-w-0 flex-1">{{ x.text }}</span>
                <button type="button" class="grid size-10 shrink-0 place-items-center rounded-xl text-night-300 hover:bg-white/10" :aria-label="t('common.close')" @click="dismissToast(x.id)">
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
        </TransitionGroup>
    </div>
</template>
