<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
import { devicePrinters, pair, reconnectWithTap, support, unpair } from '../devicePrint';

/** Connects a Bluetooth or USB thermal printer to this phone or tablet, for the printers set up as "on a phone or tablet". */
const { t } = useI18n();

const printers = ref([]);
const busyId = ref(null);
const message = ref(null);

const supported = (p) => (p.transport === 'web_usb' ? support.usb : support.bluetooth);
const rows = computed(() => printers.value.map((p) => ({ ...p, here: devicePrinters[p.id] ?? null })));

async function load() {
    try {
        printers.value = (await api.get('/device-printers')).data;
    } catch (e) {
        message.value = e.message;
    }
}
onMounted(load);

async function connect(p) {
    message.value = null;
    busyId.value = p.id;
    try {
        await (devicePrinters[p.id]?.state === 'needs_tap' ? reconnectWithTap(p.id) : pair(p));
    } catch (e) {
        // Closing the browser's device picker is not an error.
        if (e?.name !== 'NotFoundError') message.value = t('devicePrinter.failed', { reason: e.message === 'unsupported' ? t('devicePrinter.unsupported') : e.message });
    } finally {
        busyId.value = null;
    }
}

function disconnect(p) {
    unpair(p.id);
}
</script>

<template>
    <div class="panel" data-test="device-printer-panel">
        <div class="panel-head">
            <h2 class="section-title">{{ t('devicePrinter.title') }}</h2>
        </div>
        <div class="space-y-3 p-4 sm:p-5">
            <p class="text-stone-600">{{ t('devicePrinter.intro') }}</p>
            <p v-if="!support.bluetooth && !support.usb" class="rounded-lg bg-amber-50 p-3 text-amber-900">{{ t('devicePrinter.unsupported') }}</p>
            <p v-if="!rows.length" class="text-stone-500">{{ t('devicePrinter.none') }}</p>
            <ul class="divide-y divide-line">
                <li v-for="p in rows" :key="p.id" class="flex flex-wrap items-center gap-3 py-3">
                    <div class="min-w-0 flex-1">
                        <div class="font-semibold">{{ p.name }}</div>
                        <div class="text-sm text-stone-600">
                            {{ t(`devicePrinter.kind.${p.transport}`) }}
                            <template v-if="p.here"> · {{ p.here.device }} · {{ t(`devicePrinter.state.${p.here.state}`) }}<template v-if="p.here.printed"> · {{ t('devicePrinter.printed', { n: p.here.printed }) }}</template></template>
                            <template v-else-if="p.waiting"> · {{ t('devicePrinter.waiting', { n: p.waiting }) }}</template>
                        </div>
                        <div v-if="p.here?.detail && p.here.state !== 'connected'" class="text-sm text-amber-800">{{ p.here.detail }}</div>
                    </div>
                    <button
                        v-if="!p.here || ['needs_tap', 'disconnected', 'error'].includes(p.here.state)"
                        type="button"
                        class="btn-primary btn-sm min-h-10"
                        :disabled="busyId !== null || !supported(p)"
                        @click="connect(p)"
                    >{{ p.here ? t('devicePrinter.reconnect') : t('devicePrinter.connect') }}</button>
                    <button v-if="p.here" type="button" class="btn-ghost btn-sm min-h-10" @click="disconnect(p)">{{ t('devicePrinter.disconnect') }}</button>
                </li>
            </ul>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <p class="hint">{{ t('devicePrinter.keepOpen') }}</p>
        </div>
    </div>
</template>
