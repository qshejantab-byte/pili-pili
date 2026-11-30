<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatMoney } from '../../money';

const props = defineProps({
    bill: { type: Object, required: true },
    tipsEnabled: { type: Boolean, default: false },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['pay']);
const { t, locale } = useI18n();

const method = ref('cash');
const amount = ref(props.bill.available);
const tendered = ref('');
const tip = ref('');
const showTip = ref(false);
const phone = ref('');
const reference = ref('');

watch(() => props.bill.available, (value) => { amount.value = value; });

const money = (n) => formatMoney(n, props.currency, locale.value);
const amountNum = computed(() => Number(amount.value) || 0);
const tipNum = computed(() => (showTip.value ? Number(tip.value) || 0 : 0));
const tenderedNum = computed(() => (tendered.value === '' ? amountNum.value + tipNum.value : Number(tendered.value) || 0));
const change = computed(() => tenderedNum.value - amountNum.value - tipNum.value);
const valid = computed(() => Number.isInteger(amountNum.value) && amountNum.value >= 1 && amountNum.value <= props.bill.available
    && (method.value !== 'cash' || change.value >= 0));

/** Quick "cash received" buttons: exact, then the next round notes above the amount due. */
const quickCash = computed(() => {
    const due = amountNum.value + tipNum.value;
    const options = new Set([due]);
    [1000, 5000, 10000, 20000].forEach((step) => options.add(Math.ceil(due / step) * step));
    return [...options].filter((v) => v >= due).sort((a, b) => a - b).slice(0, 4);
});

function submit() {
    if (!valid.value) return;
    const body = { method: method.value, amount: amountNum.value };
    if (tipNum.value > 0) body.tip = tipNum.value;
    if (method.value === 'cash') body.tendered = tenderedNum.value;
    if (method.value === 'momo' && phone.value) body.payer_phone = phone.value;
    if (method.value !== 'cash' && reference.value) body.provider_reference = reference.value;
    emit('pay', body, () => {
        tendered.value = '';
        tip.value = '';
        showTip.value = false;
        reference.value = '';
        phone.value = '';
    });
}
</script>

<template>
    <form class="space-y-3 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200" novalidate @submit.prevent="submit">
        <div role="radiogroup" :aria-label="t('billing.method')" class="grid grid-cols-3 gap-2">
            <button
                v-for="m in ['cash', 'momo', 'card']"
                :key="m"
                type="button"
                role="radio"
                class="min-h-12 rounded-lg font-semibold ring-1"
                :class="method === m ? 'bg-sky-700 text-white ring-sky-700' : 'bg-white ring-slate-300'"
                :aria-checked="method === m"
                @click="method = m"
            >
                {{ t(`billing.methods.${m}`) }}
            </button>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label :for="`pamount${bill.id}`" class="label">{{ t('billing.amount') }}</label>
                <input :id="`pamount${bill.id}`" v-model="amount" type="number" min="1" :max="bill.available" step="1" inputmode="numeric" class="field text-lg font-semibold">
                <p v-if="errors.amount" class="error-text">{{ errors.amount }}</p>
            </div>
            <div v-if="method === 'cash'">
                <label :for="`ptendered${bill.id}`" class="label">{{ t('billing.received') }}</label>
                <input :id="`ptendered${bill.id}`" v-model="tendered" type="number" min="0" step="1" inputmode="numeric" class="field text-lg" :placeholder="String(amountNum + tipNum)">
                <p v-if="errors.tendered" class="error-text">{{ errors.tendered }}</p>
            </div>
            <div v-else-if="method === 'momo'">
                <label :for="`pphone${bill.id}`" class="label">{{ t('billing.phone') }}</label>
                <input :id="`pphone${bill.id}`" v-model.trim="phone" type="tel" class="field" placeholder="+250 7xx xxx xxx">
                <p v-if="errors.payer_phone" class="error-text">{{ errors.payer_phone }}</p>
            </div>
            <div v-else>
                <label :for="`pref${bill.id}`" class="label">{{ t('billing.terminalRef') }}</label>
                <input :id="`pref${bill.id}`" v-model.trim="reference" class="field font-mono" maxlength="100" autocomplete="off">
                <p v-if="errors.provider_reference" class="error-text">{{ errors.provider_reference }}</p>
            </div>
        </div>

        <div v-if="method === 'cash'" class="flex flex-wrap gap-2">
            <button v-for="v in quickCash" :key="v" type="button" class="btn-secondary min-h-11 px-3 tabular-nums" @click="tendered = v">{{ money(v) }}</button>
        </div>

        <div v-if="tipsEnabled">
            <button v-if="!showTip" type="button" class="text-sm font-medium text-sky-700 underline" @click="showTip = true">+ {{ t('billing.addTip') }}</button>
            <div v-else class="max-w-xs">
                <label :for="`ptip${bill.id}`" class="label">{{ t('billing.tip') }}</label>
                <input :id="`ptip${bill.id}`" v-model="tip" type="number" min="0" step="1" inputmode="numeric" class="field">
                <p v-if="errors.tip" class="error-text">{{ errors.tip }}</p>
            </div>
        </div>

        <p v-if="method === 'cash' && change > 0" class="rounded-lg bg-amber-100 p-3 text-center text-2xl font-bold text-amber-950 tabular-nums" role="status">
            {{ t('billing.changeDue') }}: {{ money(change) }}
        </p>
        <p v-else-if="method === 'cash' && change < 0" class="error-text">{{ t('billing.notEnough', { missing: money(-change) }) }}</p>
        <p v-if="method !== 'cash'" class="text-sm text-slate-600">{{ t(`billing.pendingHint.${method}`) }}</p>

        <button type="submit" class="btn-primary w-full text-lg" :disabled="busy || !valid">
            {{ method === 'cash' ? t('billing.recordCash', { amount: money(amountNum) }) : t('billing.recordPending', { amount: money(amountNum) }) }}
        </button>
    </form>
</template>
