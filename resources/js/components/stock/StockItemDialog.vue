<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { api } from '../../api';
import { toast } from '../../composables/feedback';
import { useForm } from '../../composables/useForm';
import { uuid } from '../../uuid';

/**
 * Create or edit a stock item. A new item may get its first count right away; otherwise it stays "not counted
 * yet". The unit of an existing item can only change within its kind (kg ↔ g), so its history stays right.
 */
const props = defineProps({ item: { type: Object, required: true }, units: { type: Object, required: true } });
const emit = defineEmits(['close', 'saved']);
const { t } = useI18n();
const { busy, errors, message, run } = useForm();
const isNew = !props.item.id;
const requestId = uuid();
const form = ref({
    name: props.item.name ?? '', unit: props.item.unit ?? 'kg', min_level: props.item.min_level ?? '', opening: '', active: props.item.active ?? true,
});
const unitChoices = computed(() => (isNew ? Object.keys(props.units) : props.item.units));

async function save() {
    const body = {
        name: form.value.name, unit: form.value.unit, min_level: form.value.min_level === '' ? null : String(form.value.min_level),
        ...(isNew ? { opening: form.value.opening === '' ? null : form.value.opening, client_uuid: requestId } : { active: form.value.active }),
    };
    const saved = await run(() => (isNew ? api.post('/stock/items', body) : api.patch(`/stock/items/${props.item.id}`, body)));
    if (saved) {
        toast(t('common.saved'));
        emit('saved', saved);
    }
}
</script>

<template>
    <BaseModal :title="isNew ? t('stock.newItem') : t('stock.editItem')" size="sm" @close="emit('close')">
        <form id="stock-item" class="space-y-4" novalidate @submit.prevent="save">
            <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>
            <div>
                <label for="si-name" class="label">{{ t('stock.name') }}</label>
                <input id="si-name" v-model.trim="form.name" class="field" maxlength="80" required data-test="si-name">
                <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
            </div>
            <div>
                <label for="si-unit" class="label">{{ t('stock.unit') }}</label>
                <select id="si-unit" v-model="form.unit" class="field" data-test="si-unit">
                    <option v-for="u in unitChoices" :key="u" :value="u">{{ t(`stock.unitNames.${u}`) }}</option>
                </select>
                <p v-if="errors.unit" class="error-text">{{ errors.unit }}</p>
            </div>
            <div>
                <label for="si-min" class="label">{{ t('stock.minLevel') }} ({{ t(`stock.units.${form.unit}`) }})</label>
                <input id="si-min" v-model.trim="form.min_level" class="field num" inputmode="decimal" autocomplete="off" data-test="si-min">
                <p class="hint">{{ t('stock.minLevelHint') }}</p>
                <p v-if="errors.min_level" class="error-text">{{ errors.min_level }}</p>
            </div>
            <div v-if="isNew">
                <label for="si-opening" class="label">{{ t('stock.opening') }} ({{ t(`stock.units.${form.unit}`) }})</label>
                <input id="si-opening" v-model.trim="form.opening" class="field num" inputmode="decimal" autocomplete="off" data-test="si-opening">
                <p class="hint">{{ t('stock.openingHint') }}</p>
                <p v-if="errors.quantity || errors.opening" class="error-text">{{ errors.quantity || errors.opening }}</p>
            </div>
            <label v-else class="flex items-center gap-2 text-sm">
                <input v-model="form.active" type="checkbox" class="check">
                <span>{{ t('stock.activeHint') }}</span>
            </label>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" form="stock-item" class="btn-primary" :disabled="busy || !form.name" data-test="si-save">{{ isNew ? t('common.create') : t('common.save') }}</button>
        </template>
    </BaseModal>
</template>
