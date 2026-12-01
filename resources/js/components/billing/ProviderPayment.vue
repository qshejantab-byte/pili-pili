<script setup>
import { CircleAlert, Copy, ExternalLink, FlaskConical, RefreshCw, Smartphone, X } from 'lucide-vue-next';
import QRCode from 'qrcode';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import LoadingSpinner from '../ui/LoadingSpinner.vue';
import { toast } from '../../composables/feedback';

/**
 * A MoMo / card payment handled by MTN MoMo or Pesapal while it is in flight. It never shows "paid": the bill
 * screen shows the payment as confirmed only after the server has verified it with the provider.
 */
const props = defineProps({
    payment: { type: Object, required: true },
    busy: { type: Boolean, default: false },
    canCancel: { type: Boolean, default: false },
});
const emit = defineEmits(['check', 'cancel']);
const { t, locale } = useI18n();
const qr = ref(null);

const p = computed(() => props.payment.provider);
const isCard = computed(() => p.value.name === 'pesapal');
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit', timeZone: 'Africa/Kigali' }) : '');

async function drawQr() {
    qr.value = p.value.redirect_url ? await QRCode.toDataURL(p.value.redirect_url, { margin: 1, width: 360, errorCorrectionLevel: 'M' }) : null;
}
onMounted(drawQr);
watch(() => p.value.redirect_url, drawQr);

async function copy() {
    try {
        await navigator.clipboard.writeText(p.value.redirect_url);
        toast(t('epay.copied'));
    } catch {
        /* clipboard blocked: the link is still visible to open */
    }
}
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-violet-200 bg-violet-50/60" role="status" aria-live="polite">
        <div class="flex items-start gap-3 p-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-violet-700 ring-1 ring-violet-200">
                <LoadingSpinner v-if="['created', 'submitted', 'pending', 'error'].includes(p.state)" />
                <CircleAlert v-else class="size-5" aria-hidden="true" />
            </span>
            <div class="min-w-0 flex-1">
                <p class="font-semibold text-violet-950">
                    {{ p.state === 'error' || p.state === 'created' ? t('epay.verifying') : isCard ? t('epay.waitingCard') : t('epay.waitingMomo') }}
                </p>
                <p class="mt-0.5 text-sm text-violet-900/80">
                    {{ t(`epay.providers.${p.name}`) }}<template v-if="payment.payer_phone"> · {{ payment.payer_phone }}</template>
                    <template v-if="p.last_checked_at"> · {{ t('epay.lastChecked', { time: time(p.last_checked_at) }) }}</template>
                </p>
                <p class="mt-1 text-xs text-violet-900/70">{{ t('epay.onlyVerified') }}</p>
                <p v-if="p.last_error" class="mt-2 flex items-center gap-1.5 text-sm font-medium text-amber-800"><CircleAlert class="size-4" aria-hidden="true" />{{ t('epay.unreachable') }}</p>
                <p v-if="p.state === 'mismatch'" class="mt-2 text-sm font-medium text-red-800">{{ t('epay.incident.amount_mismatch') }} — {{ t('epay.incidentHelp.amount_mismatch') }}</p>
            </div>
            <span v-if="p.environment === 'sandbox'" class="badge-warn shrink-0"><FlaskConical class="size-3" aria-hidden="true" />{{ t('epay.sandbox') }}</span>
        </div>

        <div v-if="isCard && p.redirect_url" class="flex flex-col items-center gap-3 border-t border-violet-200 bg-white p-4 sm:flex-row sm:items-start">
            <img v-if="qr" :src="qr" :alt="t('epay.scan')" class="size-40 rounded-lg border border-stone-200">
            <div class="flex w-full flex-col gap-2 sm:w-auto">
                <p class="text-sm font-medium text-stone-700"><Smartphone class="mr-1 inline size-4" aria-hidden="true" />{{ t('epay.scan') }}</p>
                <a :href="p.redirect_url" target="_blank" rel="noopener noreferrer" class="btn-primary btn-sm"><ExternalLink class="size-4" aria-hidden="true" />{{ t('epay.openPage') }}</a>
                <button type="button" class="btn-secondary btn-sm" @click="copy"><Copy class="size-4" aria-hidden="true" />{{ t('epay.copyLink') }}</button>
            </div>
        </div>

        <div class="flex flex-wrap gap-2 border-t border-violet-200 bg-white/70 px-3 py-2.5">
            <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="emit('check')"><RefreshCw class="size-4" aria-hidden="true" />{{ t('epay.checkNow') }}</button>
            <button v-if="canCancel" type="button" class="btn-danger-soft btn-sm ml-auto" :disabled="busy" @click="emit('cancel')"><X class="size-4" aria-hidden="true" />{{ t('epay.cancelRequest') }}</button>
        </div>
    </div>
</template>
