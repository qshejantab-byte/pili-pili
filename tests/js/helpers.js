import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { i18n, setLocale } from '../../resources/js/i18n';
import { useAuthStore } from '../../resources/js/stores/auth';

/** Mounts a view with Pinia, i18n and a logged-in user holding `permissions`. */
export function mountAs(component, permissions, { locale = 'en', props = {} } = {}) {
    const pinia = createPinia();
    setActivePinia(pinia);
    setLocale(locale);
    const auth = useAuthStore();
    auth.user = { id: 1, name: 'Test', locale, is_owner: false, role: null };
    auth.permissions = permissions;
    auth.settings = { venue_name: 'Test', idle_timeout_minutes: 15, currency: 'RWF', logo_url: null };

    return mount(component, {
        props,
        global: { plugins: [pinia, i18n], stubs: { RouterLink: { template: '<a v-bind="$attrs"><slot /></a>' }, RouterView: true } },
        attachTo: document.body,
    });
}

export const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
