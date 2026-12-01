<script setup>
/** A headline figure: label, value, and a short supporting line. */
defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], required: true },
    hint: { type: String, default: null },
    icon: { type: [Object, Function], default: null },
    tone: { type: String, default: 'neutral' }, // neutral | brand | ok | warn | bad
    to: { type: [Object, String], default: null },
});
const tones = {
    neutral: 'bg-stone-100 text-stone-600',
    brand: 'bg-brand-50 text-brand-700',
    ok: 'bg-emerald-50 text-emerald-700',
    warn: 'bg-amber-50 text-amber-700',
    bad: 'bg-red-50 text-red-700',
};
</script>

<template>
    <component :is="to ? 'RouterLink' : 'div'" :to="to" class="card flex flex-col gap-3 transition" :class="to && 'hover:border-stone-300 hover:shadow-(--shadow-raise)'">
        <div class="flex items-center justify-between gap-3">
            <span class="text-sm font-medium text-stone-600">{{ label }}</span>
            <span v-if="icon" class="grid size-8 place-items-center rounded-lg" :class="tones[tone]">
                <component :is="icon" class="size-4" aria-hidden="true" />
            </span>
        </div>
        <span class="num text-2xl leading-none font-semibold tracking-tight text-stone-900 sm:text-[1.75rem]">{{ value }}</span>
        <span v-if="hint || $slots.default" class="text-[0.8125rem] text-stone-500"><slot>{{ hint }}</slot></span>
    </component>
</template>
