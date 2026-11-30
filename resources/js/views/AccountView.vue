<script setup>
import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PinPad from '../components/PinPad.vue';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const { busy, errors, message, run } = useForm();
const form = reactive({ current_pin: '', pin: '', pin_confirmation: '' });
const done = ref(false);

async function save() {
    done.value = false;
    await run(async () => {
        await api.put('/auth/pin', { ...form });
        Object.assign(form, { current_pin: '', pin: '', pin_confirmation: '' });
        done.value = true;
    });
}
</script>

<template>
    <section class="max-w-3xl space-y-4">
        <h1 class="text-2xl font-bold">{{ t('account.title') }}</h1>
        <div class="card flex items-center justify-between gap-4">
            <span class="font-semibold">{{ t('lang.choose') }}</span>
            <LocaleSwitch />
        </div>
        <form class="card space-y-4" novalidate @submit.prevent="save">
            <h2 class="font-semibold">{{ t('account.changePin') }}</h2>
            <div class="grid gap-4 md:grid-cols-3">
                <PinPad id="cp" v-model="form.current_pin" :label="t('account.currentPin')" :error="errors.current_pin" />
                <PinPad id="np" v-model="form.pin" :label="t('account.newPin')" :error="errors.pin" />
                <PinPad id="np2" v-model="form.pin_confirmation" :label="t('account.confirmPin')" :error="errors.pin_confirmation" />
            </div>
            <p class="text-sm text-slate-500">{{ t('pin.weakHint') }}</p>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <p v-if="done" class="text-sm text-emerald-800" role="status">{{ t('account.pinChanged') }}</p>
            <div class="flex justify-end"><button type="submit" class="btn-primary" :disabled="busy || form.pin.length < 4">{{ t('common.save') }}</button></div>
        </form>
    </section>
</template>
