<script setup>
/** Nothing to show yet: what it is, why it is empty and (in the slot) the action that fills it. */
defineProps({
    icon: { type: [Object, Function], default: null },
    title: { type: String, required: true },
    text: { type: String, default: null },
});
</script>

<template>
    <div class="flex flex-col items-center rounded-(--radius-panel) border border-dashed border-line-strong bg-surface-2/70 px-6 py-12 text-center">
        <span v-if="icon" class="mb-4 grid size-14 place-items-center rounded-2xl bg-white text-stone-500 shadow-(--shadow-card) ring-1 ring-line">
            <component :is="icon" class="size-6" aria-hidden="true" />
        </span>
        <p class="text-[1.0625rem] font-semibold tracking-tight text-stone-800">{{ title }}</p>
        <p v-if="text" class="mt-1.5 max-w-sm text-sm leading-relaxed text-stone-500">{{ text }}</p>
        <div v-if="$slots.default" class="mt-5"><slot /></div>
    </div>
</template>
