<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from '../components/BaseModal.vue';
import { api } from '../api';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const roles = ref([]);
const catalog = ref({});
const editing = ref(null); // { id?, name, description, permissions: Set }

async function load() {
    const [r, p] = await Promise.all([api.get('/roles'), api.get('/permissions')]);
    roles.value = r.data;
    catalog.value = p.data;
}
onMounted(() => run(load));

function open(role = null) {
    editing.value = {
        id: role?.id ?? null,
        name: role?.name ?? '',
        description: role?.description ?? '',
        permissions: new Set(role?.permissions ?? []),
    };
}

function toggle(key) {
    const s = editing.value.permissions;
    s.has(key) ? s.delete(key) : s.add(key);
}

function setModule(keys, on) {
    keys.forEach((k) => (on && auth.can(k) ? editing.value.permissions.add(k) : !on && auth.can(k) && editing.value.permissions.delete(k)));
}

async function save() {
    const e = editing.value;
    const body = { name: e.name, description: e.description || null, permissions: [...e.permissions] };
    const ok = await run(() => (e.id ? api.patch(`/roles/${e.id}`, body) : api.post('/roles', body)));
    if (ok) {
        editing.value = null;
        await load();
    }
}

async function remove(role) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.confirm'), tone: 'danger' })) return;
    await run(async () => {
        await api.delete(`/roles/${role.id}`);
        editing.value = null;
        await load();
    });
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('roles.title') }}</h1>
            <button type="button" class="btn-primary" @click="open()">+ {{ t('roles.add') }}</button>
        </div>
        <p v-if="message && !editing" class="error-text" role="alert">{{ message }}</p>

        <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <li v-for="r in roles" :key="r.id">
                <button type="button" class="card w-full text-left transition hover:border-stone-300 hover:shadow-(--shadow-raise)" @click="open(r)">
                    <div class="font-semibold">{{ r.name }}</div>
                    <div v-if="r.description" class="text-sm text-stone-600">{{ r.description }}</div>
                    <div class="mt-2 text-sm text-stone-500">{{ t('roles.users', r.users_count) }} · {{ r.permissions.length }} {{ t('roles.permissions').toLowerCase() }}</div>
                </button>
            </li>
        </ul>

        <BaseModal v-if="editing" :title="editing.id ? editing.name : t('roles.add')" @close="editing = null">
            <form class="space-y-4" novalidate @submit.prevent="save">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="rname" class="label">{{ t('roles.name') }}</label>
                        <input id="rname" v-model.trim="editing.name" class="field" maxlength="60" required>
                        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                    </div>
                    <div>
                        <label for="rdesc" class="label">{{ t('roles.description') }}</label>
                        <input id="rdesc" v-model.trim="editing.description" class="field" maxlength="255">
                    </div>
                </div>

                <fieldset v-for="(keys, module) in catalog" :key="module" class="rounded-lg border border-stone-200 p-3">
                    <legend class="flex w-full items-center justify-between gap-2 px-1">
                        <span class="font-semibold">{{ t(`modules.${module}`) }}</span>
                    </legend>
                    <div class="mb-2 flex gap-2 text-sm">
                        <button type="button" class="text-brand-700 underline" @click="setModule(keys, true)">{{ t('roles.selectAll') }}</button>
                        <button type="button" class="text-brand-700 underline" @click="setModule(keys, false)">{{ t('roles.selectNone') }}</button>
                    </div>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <!-- Only permissions you hold yourself can be changed (server enforces the same). -->
                        <label v-for="k in keys" :key="k" class="flex min-h-11 items-center gap-3 rounded px-2 hover:bg-stone-50" :class="!auth.can(k) && 'opacity-50'">
                            <input type="checkbox" class="check" :checked="editing.permissions.has(k)" :disabled="!auth.can(k)" @change="toggle(k)">
                            <span>{{ t(`perm.${k}`) }}</span>
                        </label>
                    </div>
                </fieldset>
                <p v-if="errors.permissions" class="error-text">{{ errors.permissions }}</p>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>

                <div class="flex flex-wrap justify-between gap-2">
                    <button v-if="editing.id" type="button" class="btn-danger" :disabled="busy" @click="remove(editing)">{{ t('common.delete') }}</button>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                        <button type="submit" class="btn-primary" :disabled="busy || !editing.name">{{ t('common.save') }}</button>
                    </div>
                </div>
            </form>
        </BaseModal>
    </section>
</template>
