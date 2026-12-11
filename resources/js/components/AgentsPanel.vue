<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from './BaseModal.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';

/**
 * Print stations: the venue PCs that print. Adding one (or "Install on a PC") shows a pairing code: the installer on the
 * PC asks for it and fetches the station's key itself. The key, for a manual install, stays behind "Install by hand".
 */
const { t, locale } = useI18n();
const { busy, errors, message, run } = useForm();

const agents = ref([]);
const installerUrl = ref(null);
const serverUrl = ref('');
const name = ref('');
// { agent, pairing_code, pairing_expires_at, server_url, token? } shown once
const pairing = ref(null);
const copied = ref(false);

const configJson = computed(() => (pairing.value?.token ? JSON.stringify({ server_url: pairing.value.server_url, token: pairing.value.token }, null, 4) : ''));
const expiresAt = computed(() => (pairing.value
    ? new Date(pairing.value.pairing_expires_at).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' })
    : ''));

async function load() {
    const res = await api.get('/agents');
    agents.value = res.data;
    installerUrl.value = res.installer_url ?? null;
    serverUrl.value = res.server_url ?? window.location.origin;
}
onMounted(() => run(load));

async function add() {
    const data = await run(() => api.post('/agents', { name: name.value }));
    if (data) {
        pairing.value = data;
        copied.value = false;
        name.value = '';
        await run(load);
    }
}

async function newCode(agent) {
    if (agent.paired_at && !await confirmAction({ title: t('agents.moveTitle', { name: agent.name }), body: t('agents.moveBody'), confirm: t('agents.newCode') })) return;
    const data = await run(() => api.post(`/agents/${agent.id}/pairing-code`));
    if (data) {
        pairing.value = { ...data, agent };
        copied.value = false;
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
    <div class="card space-y-3" data-test="agents-panel">
        <div>
            <h2 class="section-title text-lg">{{ t('agents.title') }}</h2>
            <p class="text-sm text-stone-600">{{ t('agents.intro') }}</p>
        </div>
        <ul class="divide-y divide-line/70">
            <li v-for="a in agents" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="a.revoked && 'opacity-50'">
                <span>
                    <span class="font-medium">{{ a.name }}</span>
                    <span class="ml-2 text-sm" :class="a.revoked ? 'text-stone-500' : a.online ? 'text-emerald-700' : 'text-red-700'">
                        {{ a.revoked ? t('agents.revoked') : a.online ? t('printStatus.online') : (a.last_seen_at || a.paired_at) ? t('printStatus.offline') : t('agents.notInstalled') }}
                    </span>
                    <span v-if="a.version" class="ml-2 text-xs text-stone-500">v{{ a.version }}</span>
                </span>
                <span v-if="!a.revoked" class="flex gap-2">
                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="newCode(a)">{{ t('agents.installOnPc') }}</button>
                    <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="revoke(a)">{{ t('agents.revoke') }}</button>
                </span>
            </li>
        </ul>
        <form class="flex gap-2" novalidate @submit.prevent="add">
            <label for="aname" class="sr-only">{{ t('agents.name') }}</label>
            <input id="aname" v-model.trim="name" class="field" maxlength="60" :placeholder="t('agents.namePlaceholder')">
            <button type="submit" class="btn-primary shrink-0" :disabled="busy || !name">{{ t('agents.add') }}</button>
        </form>
        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
        <p v-if="message && !pairing" class="error-text" role="alert">{{ message }}</p>

        <BaseModal v-if="pairing" :title="t('agents.installTitle', { name: pairing.agent.name })" @close="pairing = null">
            <div class="space-y-4" data-test="pairing">
                <ol class="list-decimal space-y-3 pl-5">
                    <li>
                        {{ t('agents.step1') }}
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <a v-if="installerUrl" :href="installerUrl" class="btn-secondary btn-sm" download>{{ t('agents.download') }}</a>
                            <span v-else class="text-sm text-amber-800">{{ t('agents.noInstaller') }}</span>
                            <code v-if="installerUrl" class="break-all text-xs text-stone-500">{{ installerUrl }}</code>
                        </div>
                    </li>
                    <li>
                        {{ t('agents.step2') }}
                        <div class="mt-1 rounded-lg bg-surface-2 p-2 font-mono text-sm break-all">{{ pairing.server_url || serverUrl }}</div>
                    </li>
                    <li>
                        {{ t('agents.step3') }}
                        <div class="mt-2 rounded-xl border-2 border-brand-500 bg-brand-50 py-3 text-center font-mono text-3xl font-bold tracking-[0.2em]" data-test="pairing-code">{{ pairing.pairing_code }}</div>
                        <p class="hint">{{ t('agents.codeExpires', { time: expiresAt }) }}</p>
                    </li>
                    <li>{{ t('agents.step4') }}</li>
                </ol>

                <details v-if="pairing.token" class="rounded-lg border border-line p-3 text-sm">
                    <summary class="cursor-pointer font-medium">{{ t('agents.manual') }}</summary>
                    <div class="mt-2 space-y-2">
                        <p class="rounded-lg bg-amber-50 p-2 text-amber-900">{{ t('agents.tokenOnce') }}</p>
                        <p class="text-stone-600">{{ t('agents.configHelp') }}</p>
                        <pre class="overflow-x-auto rounded-lg bg-stone-900 p-3 font-mono text-xs text-stone-100 select-all">{{ configJson }}</pre>
                        <div class="flex items-center justify-end gap-2">
                            <span v-if="copied" class="text-sm text-emerald-800" role="status">{{ t('agents.copied') }}</span>
                            <button type="button" class="btn-secondary btn-sm" @click="copy">{{ t('agents.copy') }}</button>
                        </div>
                    </div>
                </details>
                <div class="flex justify-end">
                    <button type="button" class="btn-primary" @click="pairing = null">{{ t('agents.done') }}</button>
                </div>
            </div>
        </BaseModal>
    </div>
</template>
