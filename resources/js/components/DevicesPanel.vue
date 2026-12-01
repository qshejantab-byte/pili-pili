<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
import { confirmAction } from '../composables/feedback';
import { useForm } from '../composables/useForm';

/** Devices allowed to use the venue agent during an internet outage (Phase 7). */
const { t } = useI18n();
const { busy, message, run } = useForm();
const devices = ref([]);

async function load() {
    devices.value = (await api.get('/devices')).data;
}
onMounted(() => run(load));

async function revoke(device) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('devices.revokeConfirm', { name: device.name }), confirm: t('devices.revoke'), tone: 'danger' })) return;
    if (await run(() => api.post(`/devices/${device.id}/revoke`))) await run(load);
}
</script>

<template>
    <div class="card space-y-3">
        <div>
            <h2 class="section-title text-lg">{{ t('devices.title') }}</h2>
            <p class="text-sm text-stone-600">{{ t('devices.intro') }}</p>
        </div>
        <p v-if="!devices.length" class="text-sm text-stone-500">{{ t('devices.empty') }}</p>
        <ul class="divide-y divide-stone-100">
            <li v-for="dv in devices" :key="dv.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="!dv.active && 'opacity-50'">
                <span>
                    <span class="font-medium">{{ dv.name }}</span>
                    <span v-if="dv.registered_by" class="ml-2 text-sm text-stone-500">{{ t('devices.registeredBy', { name: dv.registered_by }) }}</span>
                    <span v-if="!dv.active" class="badge-neutral ml-2">{{ t('devices.revoked') }}</span>
                </span>
                <button v-if="dv.active" type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="revoke(dv)">{{ t('devices.revoke') }}</button>
            </li>
        </ul>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>
    </div>
</template>
