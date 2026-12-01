<script setup>
import LocaleSwitch from '../LocaleSwitch.vue';

/** The frame of the login and first-setup screens: a brand panel on wide screens, the form on the right. */
defineProps({ venue: { type: String, default: null }, tagline: { type: String, default: null } });
</script>

<template>
    <div class="grid min-h-dvh lg:grid-cols-[minmax(0,1.05fr)_minmax(0,1fr)]">
        <aside class="relative hidden overflow-hidden bg-night-900 p-12 text-white lg:flex lg:flex-col">
            <div class="absolute -top-40 -right-32 size-[34rem] rounded-full bg-brand-600/25 blur-3xl" aria-hidden="true" />
            <div class="absolute -bottom-48 -left-24 size-[28rem] rounded-full bg-brand-500/10 blur-3xl" aria-hidden="true" />
            <div class="relative flex items-center gap-3">
                <span class="grid size-11 place-items-center rounded-xl bg-brand-600 text-lg font-bold">P</span>
                <span class="text-lg font-semibold tracking-tight">PILI POS</span>
            </div>
            <div class="relative mt-auto max-w-md">
                <p class="text-[2.5rem] leading-[1.1] font-semibold tracking-tight">{{ venue }}</p>
                <p v-if="tagline" class="mt-4 text-lg leading-relaxed text-night-300">{{ tagline }}</p>
            </div>
        </aside>
        <main class="flex min-h-dvh flex-col px-5 py-6 sm:px-10">
            <div class="flex items-center justify-between gap-4">
                <span class="flex items-center gap-2.5 lg:invisible">
                    <span class="grid size-9 place-items-center rounded-[0.625rem] bg-brand-600 font-bold text-white">P</span>
                    <span class="font-semibold">{{ venue || 'PILI POS' }}</span>
                </span>
                <div class="w-48"><LocaleSwitch /></div>
            </div>
            <div class="mx-auto flex w-full max-w-sm flex-1 flex-col justify-center py-8">
                <slot />
            </div>
        </main>
    </div>
</template>
