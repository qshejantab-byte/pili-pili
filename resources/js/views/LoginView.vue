<script setup>
import { CloudOff } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import PinPad from '../components/PinPad.vue';
import AuthShell from '../components/ui/AuthShell.vue';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';
import { online } from '../composables/connection';
import { agent } from '../offline/agent';
import { watchConnection } from '../offline/monitor';

const { t } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const { busy, errors, message, run } = useForm();

const username = ref('');
const pin = ref('');
const notice = computed(() => (auth.endedReason ? t(`login.ended.${auth.endedReason}`, t('login.ended.default')) : null));

let stopWatching = null;
onUnmounted(() => stopWatching?.());
onMounted(() => {
    stopWatching = watchConnection();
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
    <AuthShell :venue="auth.settings.venue_name || t('app.name')" :tagline="t('login.tagline')">
        <form class="space-y-5" novalidate @submit.prevent="submit">
            <div>
                <h1 class="text-[1.75rem] font-semibold">{{ t('login.title') }}</h1>
                <p class="mt-1 text-stone-600">{{ t('login.subtitle') }}</p>
            </div>
            <p v-if="notice" class="alert-warn text-sm" role="status">{{ notice }}</p>
            <div v-if="!online && agent.reachable" class="alert-warn flex-col items-stretch gap-2 text-sm" role="alert">
                <p class="flex items-center gap-2 font-medium"><CloudOff class="size-4 shrink-0" aria-hidden="true" />{{ t('offline.workHint') }}</p>
                <RouterLink :to="{ name: 'offline' }" class="btn-brand" data-test="work-offline">{{ t('offline.work') }}</RouterLink>
            </div>
            <div>
                <label for="username" class="label">{{ t('login.username') }}</label>
                <input id="username" v-model.trim="username" class="field" autocomplete="username" autocapitalize="none" spellcheck="false" required>
            </div>
            <PinPad id="pin" v-model="pin" :label="t('login.pin')" :error="errors.pin" @submit="submit" />
            <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            <button type="submit" class="btn-brand btn-lg w-full" :disabled="busy || !username || pin.length < 4">{{ t('login.submit') }}</button>
        </form>
    </AuthShell>
</template>
