<script setup>
import { ArrowRightLeft } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import LoadingSpinner from '../ui/LoadingSpinner.vue';
import { api } from '../../api';
import { useForm } from '../../composables/useForm';
import { naturalCompare } from '../../money';
import { uuid } from '../../uuid';

/**
 * Move an order to another table (orders.transfer). Only free tables the person may serve are offered; the server
 * refuses an occupied table again (another device may have taken it meanwhile). Orders are never merged.
 */
const props = defineProps({ order: { type: Object, required: true } });
const emit = defineEmits(['close', 'moved']);
const { t } = useI18n();
const QUICK = ['moved', 'bigger', 'reservation'];
const { busy, errors, message, run } = useForm();
const tables = ref(null);
const target = ref(null);
const reason = ref('');
const requestId = uuid(); // the same id if the person presses Move again after a lost answer

onMounted(async () => {
    const data = await run(() => api.get('/pos/tables'));
    tables.value = (data?.data ?? []).filter((x) => !x.order && x.status === 'free' && x.id !== props.order.table.id);
});
const areas = computed(() => {
    const groups = {};
    for (const x of [...(tables.value ?? [])].sort((a, b) => naturalCompare(a.name, b.name))) (groups[x.area || ''] ??= []).push(x);
    return Object.entries(groups);
});
const chosen = computed(() => tables.value?.find((x) => x.id === target.value));

async function move() {
    const order = await run(() => api.post(`/orders/${props.order.id}/transfer`, { table_id: target.value, reason: reason.value, client_uuid: requestId }));
    if (order) emit('moved', order);
    else if (message.value) tables.value = (await api.get('/pos/tables')).data.filter((x) => !x.order && x.status === 'free' && x.id !== props.order.table.id);
}
</script>

<template>
    <BaseModal :title="t('transfer.title', { table: order.table.name })" :description="t('transfer.note')" size="md" @close="emit('close')">
        <form id="transfer-form" class="space-y-5" novalidate @submit.prevent="move">
            <p v-if="message" class="alert-bad" role="alert" data-test="transfer-error">{{ message }}</p>
            <LoadingSpinner v-if="tables === null" :label="t('app.loading')" />
            <p v-else-if="!tables.length" class="alert-neutral">{{ t('transfer.none') }}</p>
            <fieldset v-else>
                <legend class="label">{{ t('transfer.pick') }}</legend>
                <div v-for="[area, list] in areas" :key="area" class="mb-3">
                    <p v-if="area" class="eyebrow mb-1.5">{{ area }}</p>
                    <div class="grid grid-cols-3 gap-2 sm:grid-cols-4" role="radiogroup">
                        <button
                            v-for="x in list" :key="x.id" type="button" role="radio" :aria-checked="target === x.id" :data-test="`transfer-to-${x.name}`"
                            class="min-h-14 rounded-xl text-lg font-semibold tracking-tight transition-[transform,box-shadow] active:scale-[0.97]"
                            :class="target === x.id ? 'surface-night shadow-(--shadow-raise)' : 'bg-white ring-1 ring-line-strong hover:ring-stone-400'"
                            @click="target = x.id"
                        >
                            {{ x.name }}
                        </button>
                    </div>
                </div>
            </fieldset>
            <div>
                <label for="transfer-reason" class="label">{{ t('transfer.reason') }}</label>
                <input id="transfer-reason" v-model.trim="reason" class="field" maxlength="255" :placeholder="t('transfer.reasonPlaceholder')" data-test="transfer-reason">
                <div class="scroll-row mt-2">
                    <button v-for="q in QUICK" :key="q" type="button" class="chip min-h-10 text-[0.8125rem]" :aria-pressed="reason === t(`transfer.quick.${q}`)" @click="reason = t(`transfer.quick.${q}`)">{{ t(`transfer.quick.${q}`) }}</button>
                </div>
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" form="transfer-form" class="btn-brand" :disabled="busy || !target || reason.length < 3" data-test="transfer-confirm">
                <ArrowRightLeft class="size-5" aria-hidden="true" />{{ chosen ? t('transfer.confirm', { table: chosen.name }) : t('transfer.choose') }}
            </button>
        </template>
    </BaseModal>
</template>
