<script setup>
/** One group of settings: what it is about on the left (wide screens), the fields on the right. */
defineProps({ title: { type: String, required: true }, description: { type: String, default: null } });
</script>

<template>
    <section class="card lg:grid lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-x-10 lg:p-7">
        <div class="mb-5 lg:mb-0">
            <h2 class="section-title">{{ title }}</h2>
            <p v-if="description" class="mt-1.5 text-sm leading-relaxed text-stone-500">{{ description }}</p>
        </div>
        <div class="min-w-0 space-y-4"><slot /></div>
    </section>
</template>
