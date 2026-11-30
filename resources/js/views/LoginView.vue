<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import PinPad from '../components/PinPad.vue';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const { busy, errors, message, run } = useForm();

const username = ref('');
const pin = ref('');
const notice = computed(() => (auth.endedReason ? t(`login.ended.${auth.endedReason}`, t('login.ended.default')) : null));

onMounted(() => {
    try {
        username.value = localStorage.getItem('pos.last_username') || '';
    } catch {
        /* storage unavailable */
    }
});

async function submit() {
    if (!username.value || pin.value.length < 4 || busy.value) return;
    await run(() => auth.login(username.value, pin.value));
    pin.value = '';
    if (auth.isAuthenticated) router.replace({ name: auth.homeRoute() });
}
</script>

<template>
    <main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-4 py-8">
        <div class="mb-4 flex items-center justify-between">
            <span class="text-lg font-bold">{{ auth.settings.venue_name || t('app.name') }}</span>
            <LocaleSwitch />
        </div>
        <form class="card space-y-4" novalidate @submit.prevent="submit">
            <h1 class="text-2xl font-bold">{{ t('login.title') }}</h1>
            <p v-if="notice" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">{{ notice }}</p>
            <div>
                <label for="username" class="label">{{ t('login.username') }}</label>
                <input id="username" v-model.trim="username" class="field" autocomplete="username" autocapitalize="none" spellcheck="false" required>
            </div>
            <PinPad id="pin" v-model="pin" :label="t('login.pin')" :error="errors.pin" @submit="submit" />
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <button type="submit" class="btn-primary w-full" :disabled="busy || !username || pin.length < 4">{{ t('login.submit') }}</button>
        </form>
    </main>
</template>
