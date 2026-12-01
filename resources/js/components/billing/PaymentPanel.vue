<script setup>
import { Banknote, CreditCard, HandCoins, Plus, Smartphone } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatMoney } from '../../money';

const props = defineProps({
    bill: { type: Object, required: true },
    tipsEnabled: { type: Boolean, default: false },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    // Methods handled by a provider right now (MTN MoMo, Pesapal). Others are confirmed by hand as before.
    automatic: { type: Object, default: () => ({ momo: false, card: false }) },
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
const email = ref('');
const auto = computed(() => method.value !== 'cash' && Boolean(props.automatic?.[method.value]));

watch(() => props.bill.available, (value) => { amount.value = value; });

const money = (n) => formatMoney(n, props.currency, locale.value);
const amountNum = computed(() => Number(amount.value) || 0);
const tipNum = computed(() => (showTip.value ? Number(tip.value) || 0 : 0));
const tenderedNum = computed(() => (tendered.value === '' ? amountNum.value + tipNum.value : Number(tendered.value) || 0));
const change = computed(() => tenderedNum.value - amountNum.value - tipNum.value);
const valid = computed(() => Number.isInteger(amountNum.value) && amountNum.value >= 1 && amountNum.value <= props.bill.available
    && (method.value !== 'cash' || change.value >= 0)
    && (!auto.value || digits(phone.value) >= 9 || (method.value === 'card' && /@/.test(email.value))));
function digits(value) {
    return String(value).replace(/\D/g, '').length;
}
const partial = computed(() => amountNum.value > 0 && amountNum.value < props.bill.available);

/** Quick "cash received" buttons: exact, then the next round notes above the amount due. */
const quickCash = computed(() => {
    const due = amountNum.value + tipNum.value;
    const options = new Set([due]);
    [1000, 5000, 10000, 20000].forEach((step) => options.add(Math.ceil(due / step) * step));
    return [...options].filter((v) => v >= due).sort((a, b) => a - b).slice(0, 4);
});

const methods = [
    { key: 'cash', icon: Banknote },
    { key: 'momo', icon: Smartphone },
    { key: 'card', icon: CreditCard },
];

function submit() {
    if (!valid.value) return;
    const body = { method: method.value, amount: amountNum.value };
    if (tipNum.value > 0) body.tip = tipNum.value;
    if (method.value === 'cash') body.tendered = tenderedNum.value;
    if (method.value !== 'cash' && phone.value) body.payer_phone = phone.value;
    if (method.value === 'card' && auto.value && email.value) body.payer_email = email.value;
    if (method.value !== 'cash' && !auto.value && reference.value) body.provider_reference = reference.value;
    emit('pay', body, () => {
        tendered.value = '';
        tip.value = '';
        showTip.value = false;
        reference.value = '';
        phone.value = '';
        email.value = '';
    });
}
</script>

<template>
    <form class="space-y-4 rounded-(--radius-panel) border border-stone-200 bg-stone-50/80 p-4" novalidate @submit.prevent="submit">
        <div role="radiogroup" :aria-label="t('billing.method')" class="grid grid-cols-3 gap-2">
            <button
                v-for="m in methods"
                :key="m.key"
                type="button"
                role="radio"
                class="flex min-h-14 flex-col items-center justify-center gap-1 rounded-xl border px-1 text-sm font-semibold whitespace-nowrap transition xl:flex-row xl:gap-2 xl:text-[0.9375rem]"
                :class="method === m.key ? 'border-stone-900 bg-stone-900 text-white shadow-(--shadow-raise)' : 'border-stone-300 bg-white text-stone-700 hover:border-stone-400'"
                :aria-checked="method === m.key"
                @click="method = m.key"
            >
                <component :is="m.icon" class="size-5" aria-hidden="true" />{{ t(`billing.methods.${m.key}`) }}
            </button>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label :for="`pamount${bill.id}`" class="label">{{ t('billing.amount') }}</label>
                <input :id="`pamount${bill.id}`" v-model="amount" type="number" min="1" :max="bill.available" step="1" inputmode="numeric" class="field num min-h-13 text-xl font-semibold">
                <p v-if="partial" class="hint">{{ t('billing.partialHint', { left: money(bill.available - amountNum) }) }}</p>
                <p v-if="errors.amount" class="error-text">{{ errors.amount }}</p>
            </div>
            <div v-if="method === 'cash'">
                <label :for="`ptendered${bill.id}`" class="label">{{ t('billing.received') }}</label>
                <input :id="`ptendered${bill.id}`" v-model="tendered" type="number" min="0" step="1" inputmode="numeric" class="field num min-h-13 text-xl" :placeholder="String(amountNum + tipNum)">
                <p v-if="errors.tendered" class="error-text">{{ errors.tendered }}</p>
            </div>
            <div v-else-if="method === 'momo' || (method === 'card' && auto)">
                <label :for="`pphone${bill.id}`" class="label">{{ method === 'momo' ? (auto ? t('epay.momoNumber') : t('billing.phone')) : t('epay.cardContact') }}</label>
                <input :id="`pphone${bill.id}`" v-model.trim="phone" type="tel" class="field min-h-13" placeholder="+250 7xx xxx xxx">
                <p v-if="errors.payer_phone" class="error-text">{{ errors.payer_phone }}</p>
            </div>
            <div v-else>
                <label :for="`pref${bill.id}`" class="label">{{ t('billing.terminalRef') }}</label>
                <input :id="`pref${bill.id}`" v-model.trim="reference" class="field min-h-13 font-mono" maxlength="100" autocomplete="off">
                <p v-if="errors.provider_reference" class="error-text">{{ errors.provider_reference }}</p>
            </div>
        </div>

        <div v-if="method === 'card' && auto">
            <label :for="`pemail${bill.id}`" class="label">{{ t('epay.cardEmail') }}</label>
            <input :id="`pemail${bill.id}`" v-model.trim="email" type="email" class="field" maxlength="120" autocomplete="off">
            <p v-if="errors.payer_email" class="error-text">{{ errors.payer_email }}</p>
        </div>

        <div v-if="method === 'cash'" class="grid grid-cols-2 gap-2 xl:grid-cols-4">
            <button v-for="v in quickCash" :key="v" type="button" class="num min-h-11 rounded-[0.625rem] border bg-white px-2 text-sm font-semibold whitespace-nowrap transition sm:text-[0.9375rem]" :class="Number(tendered) === v ? 'border-stone-900 ring-2 ring-stone-900/10' : 'border-stone-300 hover:border-stone-400'" @click="tendered = v">{{ money(v) }}</button>
        </div>

        <div v-if="tipsEnabled">
            <button v-if="!showTip" type="button" class="btn-ghost btn-sm -ml-2" @click="showTip = true"><Plus class="size-4" aria-hidden="true" />{{ t('billing.addTip') }}</button>
            <div v-else class="max-w-xs">
                <label :for="`ptip${bill.id}`" class="label">{{ t('billing.tip') }}</label>
                <input :id="`ptip${bill.id}`" v-model="tip" type="number" min="0" step="1" inputmode="numeric" class="field num">
                <p v-if="errors.tip" class="error-text">{{ errors.tip }}</p>
            </div>
        </div>

        <p v-if="method === 'cash' && change > 0" class="flex items-center justify-between gap-3 rounded-xl bg-amber-100 px-4 py-3 text-amber-950" role="status">
            <span class="flex items-center gap-2 font-semibold"><HandCoins class="size-5" aria-hidden="true" />{{ t('billing.changeDue') }}: <span class="num text-2xl font-bold">{{ money(change) }}</span></span>
        </p>
        <p v-else-if="method === 'cash' && change < 0" class="error-text">{{ t('billing.notEnough', { missing: money(-change) }) }}</p>
        <p v-if="method !== 'cash'" class="alert-info text-sm">{{ auto ? t(method === 'momo' ? 'epay.momoHintAuto' : 'epay.cardHintAuto') : t(`billing.pendingHint.${method}`) }}</p>

        <button type="submit" class="btn-brand btn-lg w-full" :disabled="busy || !valid">
            {{ method === 'cash' ? t('billing.recordCash', { amount: money(amountNum) })
                : auto ? t(method === 'momo' ? 'epay.sendMomo' : 'epay.createCard', { amount: money(amountNum) })
                    : t('billing.recordPending', { amount: money(amountNum) }) }}
        </button>
    </form>
</template>
