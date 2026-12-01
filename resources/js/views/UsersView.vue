<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import PinPad from '../components/PinPad.vue';
import { api } from '../api';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const users = ref([]);
const roles = ref([]);
const catalog = ref({});
const mode = ref(null); // 'create' | 'edit'
const current = ref(null);
const form = reactive({ name: '', username: '', role_id: null, locale: 'en', pin: '', pin_confirmation: '' });
const overrides = reactive({}); // key -> 'grant' | 'deny'
const pinReset = reactive({ pin: '', pin_confirmation: '' });
const notice = ref(null);

const isSelf = computed(() => current.value && current.value.id === auth.user?.id);
const roleKeys = computed(() => new Set(roles.value.find((r) => r.id === form.role_id)?.permissions ?? []));

async function load() {
    const [u, r] = await Promise.all([api.get('/users'), api.get('/roles')]);
    users.value = u.data;
    roles.value = r.data;
}
onMounted(() => run(async () => {
    await load();
    catalog.value = (await api.get('/permissions')).data;
}));

function reset(target) {
    Object.assign(form, { name: '', username: '', role_id: null, locale: locale.value, pin: '', pin_confirmation: '' }, target);
    Object.keys(overrides).forEach((k) => delete overrides[k]);
    Object.assign(pinReset, { pin: '', pin_confirmation: '' });
    notice.value = null;
}

function openCreate() {
    reset({});
    current.value = null;
    mode.value = 'create';
}

function openEdit(u) {
    reset({ name: u.name, username: u.username, role_id: u.role?.id ?? null, locale: u.locale });
    u.overrides.forEach((o) => { overrides[o.key] = o.effect; });
    current.value = u;
    mode.value = 'edit';
}

function close() {
    mode.value = null;
    current.value = null;
}

async function create() {
    const ok = await run(() => api.post('/users', { ...form }));
    if (ok) { close(); await load(); }
}

async function saveDetails() {
    const body = { name: form.name, username: form.username, locale: form.locale };
    if (!isSelf.value && !current.value.is_owner) body.role_id = form.role_id;
    const ok = await run(() => api.patch(`/users/${current.value.id}`, body));
    if (ok) { current.value = ok; notice.value = t('common.saved'); await load(); }
}

async function saveOverrides() {
    const list = Object.entries(overrides).filter(([, e]) => e).map(([key, effect]) => ({ key, effect }));
    const ok = await run(() => api.put(`/users/${current.value.id}/permissions`, { overrides: list }));
    if (ok) { current.value = ok; notice.value = t('common.saved'); await load(); }
}

async function toggleActive() {
    const ok = await run(() => api.patch(`/users/${current.value.id}`, { active: !current.value.active }));
    if (ok) { current.value = ok; await load(); }
}

async function unlock() {
    const ok = await run(() => api.post(`/users/${current.value.id}/unlock`));
    if (ok) { current.value = ok; await load(); }
}

async function resetPin() {
    await run(async () => {
        await api.put(`/users/${current.value.id}/pin`, { ...pinReset });
        Object.assign(pinReset, { pin: '', pin_confirmation: '' });
        notice.value = t('users.pinResetDone');
    });
}

function fmt(iso) {
    return iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : t('users.never');
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('users.title') }}</h1>
            <button type="button" class="btn-primary" @click="openCreate">+ {{ t('users.add') }}</button>
        </div>
        <p v-if="message && !mode" class="error-text" role="alert">{{ message }}</p>

        <div class="card overflow-x-auto p-0 sm:p-0">
            <table class="w-full text-left text-sm">
                <thead class="bg-stone-50 text-stone-600">
                    <tr>
                        <th class="p-3">{{ t('users.name') }}</th>
                        <th class="p-3">{{ t('users.role') }}</th>
                        <th class="hidden p-3 sm:table-cell">{{ t('users.status') }}</th>
                        <th class="hidden p-3 md:table-cell">{{ t('users.lastLogin') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="u in users" :key="u.id" class="cursor-pointer border-t border-stone-100 hover:bg-stone-50" tabindex="0" @click="openEdit(u)" @keydown.enter="openEdit(u)">
                        <td class="p-3"><div class="font-medium">{{ u.name }}</div><div class="text-stone-500">{{ u.username }}</div></td>
                        <td class="p-3">{{ u.is_owner ? t('users.owner') : (u.role?.name || '—') }}</td>
                        <td class="hidden p-3 sm:table-cell">
                            <span v-if="u.locked_until" class="rounded bg-red-100 px-2 py-0.5 text-red-800">{{ t('users.locked') }}</span>
                            <span v-else-if="!u.active" class="rounded bg-stone-200 px-2 py-0.5">{{ t('common.inactive') }}</span>
                            <span v-else class="rounded bg-emerald-100 px-2 py-0.5 text-emerald-800">{{ t('common.active') }}</span>
                        </td>
                        <td class="hidden p-3 md:table-cell">{{ fmt(u.last_login_at) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <BaseModal v-if="mode" :title="mode === 'create' ? t('users.add') : current.name" @close="close">
            <div class="space-y-6">
                <p v-if="notice" class="alert-ok sm " role="status">{{ notice }}</p>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>

                <form class="space-y-3" novalidate @submit.prevent="mode === 'create' ? create() : saveDetails()">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="uname" class="label">{{ t('users.name') }}</label>
                            <input id="uname" v-model.trim="form.name" class="field" maxlength="80" :disabled="current?.is_owner && !auth.user.is_owner">
                            <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                        </div>
                        <div>
                            <label for="uuser" class="label">{{ t('users.username') }}</label>
                            <input id="uuser" v-model.trim="form.username" class="field" maxlength="40" autocapitalize="none" spellcheck="false" :disabled="current?.is_owner && !auth.user.is_owner">
                            <p v-if="errors.username" class="error-text">{{ errors.username }}</p>
                        </div>
                        <div v-if="!current?.is_owner">
                            <label for="urole" class="label">{{ t('users.role') }}</label>
                            <select id="urole" v-model="form.role_id" class="field" :disabled="isSelf">
                                <option :value="null">{{ t('common.none') }}</option>
                                <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
                            </select>
                            <p v-if="errors.role_id" class="error-text">{{ errors.role_id }}</p>
                        </div>
                        <div>
                            <label for="ulocale" class="label">{{ t('users.language') }}</label>
                            <select id="ulocale" v-model="form.locale" class="field">
                                <option value="en">{{ t('lang.en') }}</option>
                                <option value="fr">{{ t('lang.fr') }}</option>
                            </select>
                        </div>
                    </div>
                    <template v-if="mode === 'create'">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <PinPad id="npin" v-model="form.pin" :label="t('users.newPin')" :error="errors.pin" />
                            <PinPad id="npin2" v-model="form.pin_confirmation" :label="t('setup.pinConfirm')" :error="errors.pin_confirmation" />
                        </div>
                        <p class="text-sm text-stone-500">{{ t('pin.weakHint') }}</p>
                    </template>
                    <div class="flex justify-end">
                        <button type="submit" class="btn-primary" :disabled="busy">{{ mode === 'create' ? t('common.create') : t('common.save') }}</button>
                    </div>
                </form>

                <template v-if="mode === 'edit' && !(current.is_owner && !auth.user.is_owner)">
                    <div v-if="!current.is_owner && !isSelf" class="flex flex-wrap gap-2 border-t pt-4">
                        <button v-if="current.locked_until" type="button" class="btn-secondary" :disabled="busy" @click="unlock">{{ t('users.unlock') }}</button>
                        <button type="button" :class="current.active ? 'btn-danger' : 'btn-secondary'" :disabled="busy" @click="toggleActive">
                            {{ current.active ? t('users.deactivate') : t('users.activate') }}
                        </button>
                    </div>

                    <form class="space-y-3 border-t pt-4" novalidate @submit.prevent="resetPin">
                        <h3 class="font-semibold">{{ t('users.resetPin') }}</h3>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <PinPad id="rpin" v-model="pinReset.pin" :label="t('users.newPin')" :error="errors.pin" />
                            <PinPad id="rpin2" v-model="pinReset.pin_confirmation" :label="t('setup.pinConfirm')" :error="errors.pin_confirmation" />
                        </div>
                        <div class="flex justify-end"><button type="submit" class="btn-secondary" :disabled="busy || pinReset.pin.length < 4">{{ t('users.resetPin') }}</button></div>
                    </form>

                    <form v-if="!current.is_owner && !isSelf" class="space-y-3 border-t pt-4" novalidate @submit.prevent="saveOverrides">
                        <h3 class="font-semibold">{{ t('users.permissions') }}</h3>
                        <p class="text-sm text-stone-600">{{ t('users.overridesIntro') }}</p>
                        <fieldset v-for="(keys, module) in catalog" :key="module" class="rounded-lg border border-stone-200 p-3">
                            <legend class="px-1 font-semibold">{{ t(`modules.${module}`) }}</legend>
                            <div v-for="k in keys" :key="k" class="flex flex-wrap items-center justify-between gap-2 py-1" :class="!auth.can(k) && 'opacity-50'">
                                <span class="text-sm">
                                    {{ t(`perm.${k}`) }}
                                    <span v-if="roleKeys.has(k)" class="ml-1 rounded bg-stone-100 px-1.5 text-xs text-stone-600">{{ t('users.fromRole') }}</span>
                                </span>
                                <select v-model="overrides[k]" class="field min-h-10 w-auto py-1 text-sm" :disabled="!auth.can(k)" :aria-label="t(`perm.${k}`)">
                                    <option :value="undefined">{{ t('users.inherit') }}</option>
                                    <option value="grant">{{ t('users.grant') }}</option>
                                    <option value="deny">{{ t('users.deny') }}</option>
                                </select>
                            </div>
                        </fieldset>
                        <p v-if="errors.overrides" class="error-text">{{ errors.overrides }}</p>
                        <div class="flex justify-end"><button type="submit" class="btn-primary" :disabled="busy">{{ t('common.save') }}</button></div>
                    </form>
                </template>
            </div>
        </BaseModal>
    </section>
</template>
