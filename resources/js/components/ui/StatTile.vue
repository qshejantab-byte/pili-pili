<script setup>
/** A headline figure: label, value, and a short supporting line. Optional link to the screen behind it. */
defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], required: true },
    hint: { type: String, default: null },
    icon: { type: [Object, Function], default: null },
    tone: { type: String, default: 'neutral' }, // neutral | brand | ok | warn | bad
    to: { type: [Object, String], default: null },
});
const tones = {
    neutral: 'bg-stone-900/[0.05] text-stone-600',
    brand: 'bg-brand-50 text-brand-700',
    ok: 'bg-emerald-50 text-emerald-700',
    warn: 'bg-amber-50 text-amber-700',
    bad: 'bg-red-50 text-red-700',
};
</script>

<template>
    <component :is="to ? 'RouterLink' : 'div'" :to="to" class="flex flex-col gap-3 p-4 sm:p-5" :class="to ? 'tile' : 'card'">
        <div class="flex items-center justify-between gap-3">
            <span class="text-sm font-medium text-stone-500">{{ label }}</span>
            <span v-if="icon" class="grid size-9 place-items-center rounded-xl" :class="tones[tone]">
                <component :is="icon" class="size-[1.125rem]" aria-hidden="true" />
            </span>
        </div>
        <span class="display-num text-stone-900">{{ value }}</span>
        <span v-if="hint || $slots.default" class="text-[0.8125rem] leading-snug text-stone-500"><slot>{{ hint }}</slot></span>
    </component>
</template>
