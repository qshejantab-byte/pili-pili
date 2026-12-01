<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import DevicesPanel from '../components/DevicesPanel.vue';
import VoidReasonsPanel from '../components/VoidReasonsPanel.vue';
import { api } from '../api';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const logoForm = useForm();

const form = reactive({
    venue_name: '', phone: '', receipt_footer: '', idle_timeout_minutes: 15, day_starts_hour: 5, default_locale: 'en', ticket_locale: 'en',
    service_charge_enabled: false, service_charge_percent: 0, service_charge_optional: false, tips_enabled: true, agent_lan_url: '',
});
const logoUrl = ref(null);
const currency = ref('RWF');
const saved = ref(false);
const fileInput = ref(null);

function apply(data) {
    Object.keys(form).forEach((k) => { form[k] = data[k] ?? (typeof form[k] === 'string' ? '' : form[k]); });
    logoUrl.value = data.logo_url;
    currency.value = data.currency;
}

onMounted(() => run(async () => apply(await api.get('/settings'))));

async function save() {
    saved.value = false;
    const body = {
        ...form,
        phone: form.phone || null,
        receipt_footer: form.receipt_footer || null,
        agent_lan_url: form.agent_lan_url || null,
        idle_timeout_minutes: Number(form.idle_timeout_minutes),
        day_starts_hour: Number(form.day_starts_hour),
        service_charge_percent: Number(form.service_charge_percent),
    };
    const data = await run(() => api.patch('/settings', body));
    if (data) {
        apply(data);
        saved.value = true;
        await auth.refresh();
    }
}

async function uploadLogo(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('logo', file);
    const data = await logoForm.run(() => api.upload('/settings/logo', body));
    event.target.value = '';
    if (data) {
        logoUrl.value = data.logo_url;
        await auth.refresh();
    }
}

async function removeLogo() {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('settings.logoRemoveConfirm'), confirm: t('common.confirm'), tone: 'danger' })) return;
    const data = await logoForm.run(() => api.delete('/settings/logo'));
    if (data) {
        logoUrl.value = null;
        await auth.refresh();
    }
}
</script>

<template>
    <section class="max-w-3xl space-y-4">
        <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('settings.title') }}</h1>

        <form class="space-y-4" novalidate @submit.prevent="save">
            <!-- Venue -->
            <div class="card space-y-4">
                <h2 class="section-title text-lg">{{ t('settings.venue') }}</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="sv" class="label">{{ t('settings.venueName') }}</label>
                        <input id="sv" v-model.trim="form.venue_name" class="field" maxlength="120">
                        <p v-if="errors.venue_name" class="error-text">{{ errors.venue_name }}</p>
                    </div>
                    <div>
                        <label for="sp" class="label">{{ t('settings.phone') }}</label>
                        <input id="sp" v-model.trim="form.phone" type="tel" class="field" maxlength="30" placeholder="+250 7xx xxx xxx">
                        <p v-if="errors.phone" class="error-text">{{ errors.phone }}</p>
                    </div>
                </div>
                <div>
                    <label for="sf" class="label">{{ t('settings.footer') }}</label>
                    <textarea id="sf" v-model="form.receipt_footer" class="field min-h-20 py-2" rows="2" maxlength="255" :placeholder="t('settings.footerPlaceholder')" />
                    <p v-if="errors.receipt_footer" class="error-text">{{ errors.receipt_footer }}</p>
                </div>

                <div>
                    <span class="label">{{ t('settings.logo') }}</span>
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex h-20 w-40 items-center justify-center overflow-hidden rounded-lg border border-stone-200 bg-white">
                            <img v-if="logoUrl" :src="logoUrl" :alt="t('settings.logo')" class="max-h-full max-w-full object-contain">
                            <span v-else class="text-sm text-stone-400">{{ t('settings.noLogo') }}</span>
                        </div>
                        <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" :aria-label="t('settings.logoUpload')" @change="uploadLogo">
                        <button type="button" class="btn-secondary" :disabled="logoForm.busy.value" @click="fileInput.click()">{{ t('settings.logoUpload') }}</button>
                        <button v-if="logoUrl" type="button" class="btn-secondary" :disabled="logoForm.busy.value" @click="removeLogo">{{ t('settings.logoRemove') }}</button>
                    </div>
                    <p class="hint">{{ t('settings.logoHint') }}</p>
                    <p v-if="logoForm.errors.logo || logoForm.message.value" class="error-text" role="alert">{{ logoForm.errors.logo || logoForm.message.value }}</p>
                </div>
            </div>

            <!-- Bills -->
            <div class="card space-y-4">
                <h2 class="section-title text-lg">{{ t('settings.bills') }}</h2>
                <p class="text-sm text-stone-600">{{ t('settings.currency', { currency }) }}</p>
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="form.service_charge_enabled" type="checkbox" class="check">
                    <span>{{ t('settings.serviceCharge') }}</span>
                </label>
                <div v-if="form.service_charge_enabled" class="grid gap-3 border-l-4 border-brand-200 pl-4 sm:grid-cols-2">
                    <div>
                        <label for="sc" class="label">{{ t('settings.serviceChargePercent') }}</label>
                        <input id="sc" v-model="form.service_charge_percent" type="number" min="0" max="30" step="0.5" inputmode="decimal" class="field">
                        <p v-if="errors.service_charge_percent" class="error-text">{{ errors.service_charge_percent }}</p>
                    </div>
                    <label class="flex min-h-11 items-center gap-3 sm:mt-6">
                        <input v-model="form.service_charge_optional" type="checkbox" class="check">
                        <span>{{ t('settings.serviceChargeOptional') }}</span>
                    </label>
                </div>
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="form.tips_enabled" type="checkbox" class="check">
                    <span>{{ t('settings.tips') }}</span>
                </label>
            </div>

            <!-- Language and security -->
            <div class="card space-y-4">
                <h2 class="section-title text-lg">{{ t('settings.languageAndSecurity') }}</h2>
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label for="sl" class="label">{{ t('settings.defaultLocale') }}</label>
                        <select id="sl" v-model="form.default_locale" class="field">
                            <option value="en">{{ t('lang.en') }}</option>
                            <option value="fr">{{ t('lang.fr') }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="st" class="label">{{ t('settings.ticketLocale') }}</label>
                        <select id="st" v-model="form.ticket_locale" class="field">
                            <option value="en">{{ t('lang.en') }}</option>
                            <option value="fr">{{ t('lang.fr') }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="sday" class="label">{{ t('settings.dayStarts') }}</label>
                        <select id="sday" v-model="form.day_starts_hour" class="field">
                            <option v-for="h in 13" :key="h - 1" :value="h - 1">{{ String(h - 1).padStart(2, '0') }}:00</option>
                        </select>
                        <p class="mt-1 text-xs text-stone-500">{{ t('settings.dayStartsHint') }}</p>
                    </div>
                    <div>
                        <label for="si" class="label">{{ t('settings.idle') }}</label>
                        <input id="si" v-model="form.idle_timeout_minutes" type="number" min="1" max="480" inputmode="numeric" class="field">
                        <p v-if="errors.idle_timeout_minutes" class="error-text">{{ errors.idle_timeout_minutes }}</p>
                    </div>
                </div>
                <div>
                    <label for="sagent" class="label">{{ t('settings.agentUrl') }}</label>
                    <input id="sagent" v-model.trim="form.agent_lan_url" type="url" maxlength="200" class="field" placeholder="https://pos-agent.venue.lan:8443" autocapitalize="none" spellcheck="false">
                    <p class="mt-1 text-xs text-stone-500">{{ t('settings.agentUrlHint') }}</p>
                    <p v-if="errors.agent_lan_url" class="error-text">{{ errors.agent_lan_url }}</p>
                </div>
            </div>

            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <div class="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-10 -mx-4 flex items-center justify-end gap-3 border-t border-stone-200 bg-canvas/95 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl sm:border md:bottom-4">
                <p v-if="saved" class="text-sm text-emerald-800" role="status">{{ t('common.saved') }}</p>
                <button type="submit" class="btn-primary" :disabled="busy">{{ t('common.save') }}</button>
            </div>
        </form>

        <VoidReasonsPanel />
        <DevicesPanel />
    </section>
</template>
