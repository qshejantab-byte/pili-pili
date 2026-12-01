<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import ReorderButtons from './ReorderButtons.vue';
import { api } from '../api';
import { moveInList } from '../composables/reorder';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const { busy, errors, message, run } = useForm();

const reasons = ref([]);
const newName = ref('');
const editingId = ref(null);
const editName = ref('');

async function load() {
    reasons.value = (await api.get('/void-reasons')).data;
}
onMounted(() => run(load));

async function add() {
    if (!newName.value) return;
    if (await run(() => api.post('/void-reasons', { name: newName.value }))) {
        newName.value = '';
        await run(load);
    }
}

function startEdit(r) {
    editingId.value = r.id;
    editName.value = r.name;
}

async function rename(r) {
    if (await run(() => api.patch(`/void-reasons/${r.id}`, { name: editName.value }))) {
        editingId.value = null;
        await run(load);
    }
}

async function toggle(r) {
    if (await run(() => api.patch(`/void-reasons/${r.id}`, { active: !r.active }))) await run(load);
}

async function remove(r) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.confirm'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/void-reasons/${r.id}`).then(() => true))) await run(load);
}
</script>

<template>
    <div class="card space-y-3">
        <div>
            <h2 class="section-title text-lg">{{ t('voidReasons.title') }}</h2>
            <p class="text-sm text-stone-600">{{ t('voidReasons.intro') }}</p>
        </div>

        <form class="flex gap-2" novalidate @submit.prevent="add">
            <label for="vnew" class="sr-only">{{ t('voidReasons.new') }}</label>
            <input id="vnew" v-model.trim="newName" class="field" maxlength="80" :placeholder="t('voidReasons.placeholder')">
            <button type="submit" class="btn-primary shrink-0" :disabled="busy || !newName">{{ t('common.add') }}</button>
        </form>
        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>

        <p v-if="!reasons.length" class="text-stone-600">{{ t('voidReasons.empty') }}</p>
        <ul class="divide-y divide-stone-100">
            <li v-for="(r, index) in reasons" :key="r.id" class="flex flex-wrap items-center gap-2 py-2">
                <form v-if="editingId === r.id" class="flex flex-1 gap-2" novalidate @submit.prevent="rename(r)">
                    <label :for="`vr${r.id}`" class="sr-only">{{ t('voidReasons.new') }}</label>
                    <input :id="`vr${r.id}`" v-model.trim="editName" class="field" maxlength="80">
                    <button type="submit" class="btn-primary shrink-0" :disabled="busy || !editName">{{ t('common.save') }}</button>
                    <button type="button" class="btn-secondary shrink-0" @click="editingId = null">{{ t('common.cancel') }}</button>
                </form>
                <template v-else>
                    <button type="button" class="min-h-11 min-w-0 flex-1 rounded-lg px-2 text-left break-words hover:bg-stone-50" :class="!r.active && 'text-stone-400 line-through'" @click="startEdit(r)">
                        {{ r.name }}
                    </button>
                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="toggle(r)">
                        {{ r.active ? t('voidReasons.turnOff') : t('voidReasons.turnOn') }}
                    </button>
                    <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" :aria-label="`${t('common.delete')}: ${r.name}`" @click="remove(r)">✕</button>
                    <ReorderButtons
                        :label="r.name"
                        :first="index === 0"
                        :last="index === reasons.length - 1"
                        :disabled="busy"
                        @move="moveInList(reasons, index, $event, '/void-reasons/order', run)"
                    />
                </template>
            </li>
        </ul>
    </div>
</template>
