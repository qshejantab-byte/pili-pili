<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';

/** How this device prints: cloud printing or the PC of a print station, and where its bills and receipts go. */
const { t } = useI18n();
const device = ref(undefined); // undefined: loading; null: not registered

onMounted(async () => {
    try {
        device.value = (await api.get('/devices/me')).device;
    } catch {
        device.value = null;
    }
});
</script>

<template>
    <div class="panel" data-test="this-device-panel">
        <div class="panel-head"><h2 class="section-title">{{ t('devices.here.title') }}</h2></div>
        <div class="space-y-1 p-4 sm:p-5">
            <template v-if="device">
                <p class="font-semibold">{{ device.name }}</p>
                <p>
                    <template v-if="device.print_mode === 'station' && device.station">
                        {{ t('devices.stationIs', { name: device.station.name }) }}
                        <span :class="device.station.online ? 'text-emerald-700' : 'text-amber-800'">· {{ device.station.online ? t('devices.online') : t('devices.offline') }}</span>
                    </template>
                    <template v-else>{{ t('devices.modes.cloud') }}: {{ t('devices.modeHint.cloud') }}</template>
                </p>
                <p>
                    {{ t('devices.receiptPrinter') }}
                    <strong>{{ !device.receipt_printer ? t('devices.receiptDefault') : device.receipt_printer.active ? device.receipt_printer.name : t('devices.receiptOff', { name: device.receipt_printer.name }) }}</strong>
                </p>
                <p class="hint">{{ t('devices.here.managed') }}</p>
            </template>
            <p v-else-if="device === null" class="text-stone-600">{{ t('devices.here.unknown') }}</p>
        </div>
    </div>
</template>
