<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    label: { type: String, required: true },
    id: { type: String, required: true },
    max: { type: Number, default: 6 },
    error: { type: String, default: null },
});
const emit = defineEmits(['submit']);
const { t } = useI18n();

const dots = computed(() => Array.from({ length: props.max }, (_, i) => i < model.value.length));

function press(d) {
    if (model.value.length < props.max) model.value += d;
}
function back() {
    model.value = model.value.slice(0, -1);
}
function onInput(e) {
    model.value = e.target.value.replace(/\D/g, '').slice(0, props.max);
}
</script>

<template>
    <div>
        <label :for="id" class="label">{{ label }}</label>
        <!-- Real input for keyboards and screen readers; the pad is for touch. -->
        <input
            :id="id"
            :value="model"
            type="password"
            inputmode="numeric"
            autocomplete="off"
            :maxlength="max"
            class="field text-center text-2xl tracking-[0.5em]"
            :aria-invalid="!!error"
            :aria-describedby="error ? `${id}-error` : undefined"
            @input="onInput"
            @keydown.enter.prevent="emit('submit')"
        >
        <div class="mt-2 flex justify-center gap-2" aria-hidden="true">
            <span v-for="(on, i) in dots" :key="i" class="size-3 rounded-full" :class="on ? 'bg-slate-800' : 'bg-slate-300'" />
        </div>
        <p v-if="error" :id="`${id}-error`" class="error-text text-center" role="alert">{{ error }}</p>
        <div class="mt-3 grid grid-cols-3 gap-2">
            <button v-for="d in ['1','2','3','4','5','6','7','8','9']" :key="d" type="button" class="btn-secondary h-14 text-xl" @click="press(d)">{{ d }}</button>
            <button type="button" class="btn-secondary h-14 text-sm" @click="model = ''">{{ t('pin.clear') }}</button>
            <button type="button" class="btn-secondary h-14 text-xl" @click="press('0')">0</button>
            <button type="button" class="btn-secondary h-14 text-xl" :aria-label="t('pin.del')" @click="back">⌫</button>
        </div>
    </div>
</template>
