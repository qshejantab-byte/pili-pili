<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from './BaseModal.vue';
import { api } from '../api';
import { confirmAction, toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { agent } from '../offline/agent';

/**
 * Devices and their print settings (like each till's own peripheral settings):
 * cloud printing (the device only talks to the cloud) or the PC of a print station, and where its bills and receipts print.
 */
const { t } = useI18n();
const { busy, errors, message, run } = useForm();
const devices = ref([]);
const stations = ref([]);
const printers = ref([]);
const editing = ref(null);

const thisDeviceId = computed(() => agent.device?.id ?? null);

async function load() {
    const res = await api.get('/devices');
    devices.value = res.data;
    stations.value = res.stations ?? [];
    printers.value = res.printers ?? [];
}
onMounted(() => run(load));

function edit(dv) {
    editing.value = { id: dv.id, name: dv.name, print_mode: dv.print_mode, agent_id: dv.station?.id ?? null, receipt_printer_id: dv.receipt_printer?.id ?? null };
}

async function save() {
    const e = editing.value;
    const body = { name: e.name, print_mode: e.print_mode, receipt_printer_id: e.receipt_printer_id };
    if (e.print_mode === 'station') body.agent_id = e.agent_id;
    if (await run(() => api.patch(`/devices/${e.id}`, body))) {
        editing.value = null;
        toast(t('devices.saved'));
        await run(load);
    }
}

async function revoke(device) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('devices.revokeConfirm', { name: device.name }), confirm: t('devices.revoke'), tone: 'danger' })) return;
    if (await run(() => api.post(`/devices/${device.id}/revoke`))) await run(load);
}

function receiptLabel(dv) {
    if (!dv.receipt_printer) return t('devices.receiptDefault');
    return dv.receipt_printer.active ? dv.receipt_printer.name : t('devices.receiptOff', { name: dv.receipt_printer.name });
}
</script>

<template>
    <div class="card space-y-3" data-test="devices-panel">
        <div>
            <h2 class="section-title text-lg">{{ t('devices.title') }}</h2>
            <p class="text-sm text-stone-600">{{ t('devices.intro') }}</p>
        </div>
        <p v-if="!devices.length" class="text-sm text-stone-500">{{ t('devices.empty') }}</p>
        <ul class="divide-y divide-line/70">
            <li v-for="dv in devices" :key="dv.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="!dv.active && 'opacity-50'" :data-test="`device-${dv.id}`">
                <div class="min-w-0">
                    <div>
                        <span class="font-medium">{{ dv.name }}</span>
                        <span v-if="dv.id === thisDeviceId" class="badge-neutral ml-2">{{ t('devices.thisDevice') }}</span>
                        <span v-if="!dv.active" class="badge-neutral ml-2">{{ t('devices.revoked') }}</span>
                    </div>
                    <div class="text-sm text-stone-600">
                        <template v-if="dv.print_mode === 'station' && dv.station">
                            {{ t('devices.stationIs', { name: dv.station.name }) }}
                            <span :class="dv.station.online ? 'text-emerald-700' : 'text-amber-800'">· {{ dv.station.online ? t('devices.online') : t('devices.offline') }}</span>
                        </template>
                        <template v-else>{{ t('devices.modes.cloud') }}</template>
                        · {{ t('devices.receiptPrinter') }} {{ receiptLabel(dv) }}
                    </div>
                    <div v-if="dv.registered_by" class="text-xs text-stone-500">{{ t('devices.registeredBy', { name: dv.registered_by }) }}</div>
                </div>
                <div v-if="dv.active" class="flex gap-2">
                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="edit(dv)">{{ t('devices.edit') }}</button>
                    <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="revoke(dv)">{{ t('devices.revoke') }}</button>
                </div>
            </li>
        </ul>
        <p v-if="message && !editing" class="error-text" role="alert">{{ message }}</p>

        <BaseModal v-if="editing" :title="t('devices.editTitle', { name: editing.name })" @close="editing = null">
            <form class="space-y-4" novalidate @submit.prevent="save">
                <div>
                    <label for="dname" class="label">{{ t('devices.name') }}</label>
                    <input id="dname" v-model.trim="editing.name" class="field" maxlength="60" />
                    <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                </div>
                <fieldset>
                    <legend class="label">{{ t('devices.mode') }}</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label v-for="m in ['cloud', 'station']" :key="m" class="flex cursor-pointer gap-2 rounded-lg border p-3" :class="editing.print_mode === m ? 'border-brand-500 bg-brand-50' : 'border-line'">
                            <input v-model="editing.print_mode" type="radio" name="dmode" :value="m" class="mt-1" :data-test="`mode-${m}`" />
                            <span>
                                <span class="block font-semibold">{{ t(`devices.modes.${m}`) }}</span>
                                <span class="block text-sm text-stone-600">{{ t(`devices.modeHint.${m}`) }}</span>
                            </span>
                        </label>
                    </div>
                </fieldset>
                <div v-if="editing.print_mode === 'station'">
                    <label for="dstation" class="label">{{ t('devices.station') }}</label>
                    <p v-if="!stations.length" class="text-sm text-amber-800">{{ t('devices.stationNone') }}</p>
                    <select v-else id="dstation" v-model="editing.agent_id" class="field">
                        <option :value="null" disabled>{{ t('devices.stationChoose') }}</option>
                        <option v-for="s in stations" :key="s.id" :value="s.id">{{ s.name }} ({{ s.online ? t('devices.online') : t('devices.offline') }})</option>
                    </select>
                    <p v-if="errors.agent_id" class="error-text">{{ errors.agent_id }}</p>
                </div>
                <div>
                    <label for="dreceipt" class="label">{{ t('devices.receiptPrinter') }}</label>
                    <select id="dreceipt" v-model="editing.receipt_printer_id" class="field">
                        <option :value="null">{{ t('devices.receiptDefault') }}</option>
                        <option v-for="p in printers" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <p class="hint">{{ t('devices.receiptHint') }}</p>
                    <p v-if="errors.receipt_printer_id" class="error-text">{{ errors.receipt_printer_id }}</p>
                </div>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !editing.name || (editing.print_mode === 'station' && !editing.agent_id)">{{ t('common.save') }}</button>
                </div>
            </form>
        </BaseModal>
    </div>
</template>
