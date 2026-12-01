<script setup>
import { ArrowLeft } from 'lucide-vue-next';

/** Screen title with an optional back link, a short context line and actions on the right. */
defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: null },
    back: { type: [Object, String], default: null },
    backLabel: { type: String, default: null },
});
</script>

<template>
    <header class="mb-5 flex flex-wrap items-center gap-x-4 gap-y-3 sm:mb-6">
        <RouterLink v-if="back" :to="back" class="btn-secondary btn-icon size-11 shrink-0" :aria-label="backLabel">
            <ArrowLeft class="size-5" aria-hidden="true" />
        </RouterLink>
        <div class="min-w-0 flex-1">
            <p v-if="$slots.eyebrow" class="eyebrow mb-1"><slot name="eyebrow" /></p>
            <h1 class="truncate text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ title }}<slot name="title-after" /></h1>
            <p v-if="subtitle || $slots.subtitle" class="mt-1 text-sm text-stone-600"><slot name="subtitle">{{ subtitle }}</slot></p>
        </div>
        <div v-if="$slots.actions" class="flex w-full flex-wrap items-center gap-2 sm:w-auto"><slot name="actions" /></div>
    </header>
</template>
