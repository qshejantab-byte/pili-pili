import { createI18n } from 'vue-i18n';
import en from './en';
import fr from './fr';

export const SUPPORTED_LOCALES = ['en', 'fr'];

/**
 * Permission keys contain dots ("orders.send"), which vue-i18n reads as nested paths.
 * Nest the flat `perm` map so t(`perm.${key}`) resolves.
 */
export function nestPermissions(messages) {
    const nested = {};
    Object.entries(messages.perm || {}).forEach(([key, label]) => {
        const [module, action] = key.split('.');
        (nested[module] ??= {})[action] = label;
    });
    return { ...messages, perm: nested };
}

function initialLocale() {
    try {
        const saved = localStorage.getItem('pos.locale');
        if (SUPPORTED_LOCALES.includes(saved)) return saved;
    } catch {
        /* storage unavailable */
    }
    return navigator.language?.toLowerCase().startsWith('fr') ? 'fr' : 'en';
}

export const i18n = createI18n({
    legacy: false,
    locale: initialLocale(),
    fallbackLocale: 'en',
    messages: { en: nestPermissions(en), fr: nestPermissions(fr) },
});

export function setLocale(locale) {
    if (!SUPPORTED_LOCALES.includes(locale)) return;
    i18n.global.locale.value = locale;
    document.documentElement.lang = locale;
    try {
        localStorage.setItem('pos.locale', locale);
    } catch {
        /* storage unavailable */
    }
}
