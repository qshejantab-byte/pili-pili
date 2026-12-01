<script setup>
defineProps({
    icon: { type: [Object, Function], default: null },
    title: { type: String, required: true },
    text: { type: String, default: null },
});
</script>

<template>
    <div class="flex flex-col items-center rounded-(--radius-panel) border border-dashed border-stone-300 bg-white/60 px-6 py-10 text-center">
        <span v-if="icon" class="mb-3 grid size-12 place-items-center rounded-full bg-stone-100 text-stone-500">
            <component :is="icon" class="size-6" aria-hidden="true" />
        </span>
        <p class="font-semibold text-stone-800">{{ title }}</p>
        <p v-if="text" class="mt-1 max-w-sm text-sm text-stone-600">{{ text }}</p>
        <div v-if="$slots.default" class="mt-4"><slot /></div>
    </div>
</template>
