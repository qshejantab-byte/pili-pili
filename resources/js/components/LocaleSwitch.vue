<script setup>
import { useI18n } from 'vue-i18n';
import { SUPPORTED_LOCALES, setLocale } from '../i18n';
import { useAuthStore } from '../stores/auth';

defineProps({ dark: { type: Boolean, default: false } });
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
    <div role="group" :aria-label="t('lang.choose')" class="inline-flex w-full rounded-[0.625rem] p-1 sm:w-auto" :class="dark ? 'bg-night-800' : 'bg-stone-200/70'">
        <button
            v-for="l in SUPPORTED_LOCALES"
            :key="l"
            type="button"
            class="min-h-9 flex-1 rounded-lg px-3 text-sm font-semibold transition"
            :class="locale === l
                ? (dark ? 'bg-night-700 text-white' : 'bg-white text-stone-900 shadow-(--shadow-raise)')
                : (dark ? 'text-night-300 hover:text-white' : 'text-stone-600 hover:text-stone-900')"
            :aria-pressed="locale === l"
            @click="choose(l)"
        >
            {{ t(`lang.${l}`) }}
        </button>
    </div>
</template>
