<script setup>
import { useI18n } from 'vue-i18n';
import { SUPPORTED_LOCALES, setLocale } from '../i18n';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();

async function choose(next) {
    if (auth.isAuthenticated) {
        await auth.changeLocale(next); // saved on the user, follows them to any device
    } else {
        setLocale(next);
    }
}
</script>

<template>
    <div role="group" :aria-label="t('lang.choose')" class="inline-flex overflow-hidden rounded-lg ring-1 ring-slate-300">
        <button
            v-for="l in SUPPORTED_LOCALES"
            :key="l"
            type="button"
            class="min-h-10 px-3 text-sm font-semibold"
            :class="locale === l ? 'bg-slate-800 text-white' : 'bg-white text-slate-700'"
            :aria-pressed="locale === l"
            @click="choose(l)"
        >
            {{ t(`lang.${l}`) }}
        </button>
    </div>
</template>
