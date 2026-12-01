<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from './BaseModal.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const { busy, errors, message, run } = useForm();

const agents = ref([]);
const name = ref('');
const created = ref(null); // { agent, token, server_url } shown once
const copied = ref(false);

const configJson = computed(() => (created.value ? JSON.stringify({
    server_url: created.value.server_url,
    token: created.value.token,
}, null, 4) : ''));

async function load() {
    agents.value = (await api.get('/agents')).data;
}
onMounted(() => run(load));

async function add() {
    const data = await run(() => api.post('/agents', { name: name.value }));
    if (data) {
        created.value = data;
        copied.value = false;
        name.value = '';
        await run(load);
    }
}

async function copy() {
    try {
        await navigator.clipboard.writeText(configJson.value);
        copied.value = true;
    } catch {
        copied.value = false; // clipboard needs HTTPS or localhost; the text can still be selected by hand
    }
}

async function revoke(agent) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('agents.revokeConfirm', { name: agent.name }), confirm: t('common.confirm'), tone: 'danger' })) return;
    if (await run(() => api.post(`/agents/${agent.id}/revoke`))) await run(load);
}
</script>

<template>
    <div class="card space-y-3">
        <div>
            <h2 class="section-title text-lg">{{ t('agents.title') }}</h2>
            <p class="text-sm text-stone-600">{{ t('agents.intro') }}</p>
        </div>
        <ul class="divide-y divide-stone-100">
            <li v-for="a in agents" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="a.revoked && 'opacity-50'">
                <span>
                    <span class="font-medium">{{ a.name }}</span>
                    <span class="ml-2 text-sm" :class="a.revoked ? 'text-stone-500' : a.online ? 'text-emerald-700' : 'text-red-700'">
                        {{ a.revoked ? t('agents.revoked') : a.online ? t('printStatus.online') : t('printStatus.offline') }}
                    </span>
                    <span v-if="a.version" class="ml-2 text-xs text-stone-500">v{{ a.version }}</span>
                </span>
                <button v-if="!a.revoked" type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="revoke(a)">{{ t('agents.revoke') }}</button>
            </li>
        </ul>
        <form class="flex gap-2" novalidate @submit.prevent="add">
            <label for="aname" class="sr-only">{{ t('agents.name') }}</label>
            <input id="aname" v-model.trim="name" class="field" maxlength="60" :placeholder="t('agents.namePlaceholder')">
            <button type="submit" class="btn-primary shrink-0" :disabled="busy || !name">{{ t('agents.add') }}</button>
        </form>
        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>

        <BaseModal v-if="created" :title="t('agents.createdTitle', { name: created.agent.name })" @close="created = null">
            <div class="space-y-3">
                <p class="rounded-lg bg-amber-50 p-3 font-semibold text-amber-900">{{ t('agents.tokenOnce') }}</p>
                <p class="text-sm text-stone-600">{{ t('agents.configHelp') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-stone-900 p-3 font-mono text-xs text-stone-100 select-all">{{ configJson }}</pre>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <span v-if="copied" class="text-sm text-emerald-800" role="status">{{ t('agents.copied') }}</span>
                    <button type="button" class="btn-secondary" @click="copy">{{ t('agents.copy') }}</button>
                    <button type="button" class="btn-primary" @click="created = null">{{ t('agents.done') }}</button>
                </div>
            </div>
        </BaseModal>
    </div>
</template>
