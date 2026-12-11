<script setup>
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import DevicePrinterPanel from '../components/DevicePrinterPanel.vue';
import ThisDevicePanel from '../components/ThisDevicePanel.vue';
import PinPad from '../components/PinPad.vue';
import LocaleSwitch from '../components/LocaleSwitch.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const form = reactive({ current_pin: '', pin: '', pin_confirmation: '' });
const perms = computed(() => auth.permissions.map((k) => t(`perm.${k}`)));

async function save() {
    await run(async () => {
        await api.put('/auth/pin', { ...form });
        Object.assign(form, { current_pin: '', pin: '', pin_confirmation: '' });
        toast(t('account.pinChanged'));
    });
}
</script>

<template>
    <section class="max-w-4xl">
        <PageHeader :title="t('account.title')" :subtitle="`${auth.user?.name} · ${auth.user?.is_owner ? t('home.owner') : (auth.user?.role?.name || t('home.noRole'))}`" />

        <div class="space-y-5">
            <div class="panel">
                <div class="panel-head">
                    <h2 class="section-title">{{ t('lang.choose') }}</h2>
                    <div class="w-full sm:w-56"><LocaleSwitch /></div>
                </div>
            </div>

            <form class="panel" novalidate @submit.prevent="save">
                <div class="panel-head"><h2 class="section-title">{{ t('account.changePin') }}</h2></div>
                <div class="grid gap-6 p-4 sm:p-5 md:grid-cols-3">
                    <PinPad id="cp" v-model="form.current_pin" :label="t('account.currentPin')" :error="errors.current_pin" compact />
                    <PinPad id="np" v-model="form.pin" :label="t('account.newPin')" :error="errors.pin" compact />
                    <PinPad id="np2" v-model="form.pin_confirmation" :label="t('account.confirmPin')" :error="errors.pin_confirmation" compact />
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3 sm:px-5">
                    <p class="hint mt-0">{{ t('pin.weakHint') }}</p>
                    <p v-if="message" class="error-text mt-0" role="alert">{{ message }}</p>
                    <button type="submit" class="btn-primary" :disabled="busy || form.pin.length < 4">{{ t('common.save') }}</button>
                </div>
            </form>

            <ThisDevicePanel />

            <DevicePrinterPanel v-if="auth.can('printers.device')" />

            <div class="panel">
                <div class="panel-head"><h2 class="section-title">{{ t('home.yourPermissions') }}</h2></div>
                <div class="p-4 sm:p-5">
                    <p v-if="!perms.length" class="text-stone-600">{{ t('home.nothing') }}</p>
                    <ul v-else class="flex flex-wrap gap-2">
                        <li v-for="p in perms" :key="p" class="badge-neutral px-2.5 py-1 text-[0.8125rem] font-medium">{{ p }}</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</template>
