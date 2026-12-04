<script setup>
import { ArrowLeft } from 'lucide-vue-next';

/** Screen title (the login headline style) with an optional back link, a context line and actions on the right. */
defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: null },
    back: { type: [Object, String], default: null },
    backLabel: { type: String, default: null },
});
</script>

<template>
    <header class="mb-6 flex flex-wrap items-center gap-x-4 gap-y-3 sm:mb-7">
        <RouterLink v-if="back" :to="back" class="btn-secondary btn-icon size-11 shrink-0 rounded-full" :aria-label="backLabel">
            <ArrowLeft class="size-5" aria-hidden="true" />
        </RouterLink>
        <div class="min-w-0 flex-1">
            <p v-if="$slots.eyebrow" class="eyebrow mb-1.5"><slot name="eyebrow" /></p>
            <h1 class="page-title truncate">{{ title }}<slot name="title-after" /></h1>
            <p v-if="subtitle || $slots.subtitle" class="mt-1.5 max-w-3xl text-[0.9375rem] text-stone-600"><slot name="subtitle">{{ subtitle }}</slot></p>
        </div>
        <div v-if="$slots.actions" class="flex w-full flex-wrap items-center gap-2 sm:w-auto"><slot name="actions" /></div>
    </header>
</template>
