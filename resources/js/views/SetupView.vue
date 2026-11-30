<script setup>
import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import PinPad from '../components/PinPad.vue';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t, locale } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const { busy, errors, message, run } = useForm();

const form = reactive({ venue_name: '', owner_name: '', username: '', pin: '', pin_confirmation: '' });
const step = ref(1);

function nextStep() {
    if (form.pin.length >= 4) step.value = 2;
}

async function submit() {
    if (form.pin !== form.pin_confirmation) {
        errors.pin_confirmation = t('setup.pinMismatch');
        return;
    }
    const ok = await run(() => auth.setup({ ...form, locale: locale.value }));
    if (ok !== undefined || auth.isAuthenticated) router.replace({ name: auth.homeRoute() });
    else if (errors.pin) { step.value = 1; form.pin = ''; form.pin_confirmation = ''; }
}
</script>

<template>
    <main class="mx-auto flex min-h-dvh max-w-lg flex-col justify-center px-4 py-8">
        <div class="mb-4 flex justify-end"><LocaleSwitch /></div>
        <form class="card space-y-4" novalidate @submit.prevent="submit">
            <h1 class="text-2xl font-bold">{{ t('setup.title') }}</h1>
            <p class="text-slate-600">{{ t('setup.intro') }}</p>

            <div>
                <label for="venue" class="label">{{ t('setup.venueName') }}</label>
                <input id="venue" v-model.trim="form.venue_name" class="field" maxlength="120" required autocomplete="organization">
                <p v-if="errors.venue_name" class="error-text">{{ errors.venue_name }}</p>
            </div>
            <div>
                <label for="owner" class="label">{{ t('setup.ownerName') }}</label>
                <input id="owner" v-model.trim="form.owner_name" class="field" maxlength="80" required autocomplete="name">
                <p v-if="errors.owner_name" class="error-text">{{ errors.owner_name }}</p>
            </div>
            <div>
                <label for="username" class="label">{{ t('setup.username') }}</label>
                <input id="username" v-model.trim="form.username" class="field" maxlength="40" required autocomplete="username" autocapitalize="none" spellcheck="false">
                <p class="mt-1 text-sm text-slate-500">{{ t('setup.usernameHint') }}</p>
                <p v-if="errors.username" class="error-text">{{ errors.username }}</p>
            </div>

            <PinPad v-if="step === 1" id="pin" v-model="form.pin" :label="t('setup.pin')" :error="errors.pin" @submit="nextStep" />
            <PinPad v-else id="pin2" v-model="form.pin_confirmation" :label="t('setup.pinConfirm')" :error="errors.pin_confirmation" @submit="submit" />
            <p class="text-sm text-slate-500">{{ t('pin.hint') }}. {{ t('pin.weakHint') }}</p>

            <p v-if="message" class="error-text" role="alert">{{ message }}</p>

            <div class="flex gap-2">
                <button v-if="step === 2" type="button" class="btn-secondary flex-1" @click="step = 1; form.pin_confirmation = ''">{{ t('common.back') }}</button>
                <button v-if="step === 1" type="button" class="btn-primary flex-1" :disabled="form.pin.length < 4" @click="nextStep">{{ t('common.next') }}</button>
                <button v-else type="submit" class="btn-primary flex-1" :disabled="busy || form.pin_confirmation.length < 4">{{ t('setup.submit') }}</button>
            </div>
        </form>
    </main>
</template>
