<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
import { useForm } from '../composables/useForm';

const { t, locale } = useI18n();
const { busy, message, run } = useForm();

const filters = reactive({ action: '', from: '', to: '' });
const page = ref({ data: [], current_page: 1, last_page: 1 });
const expanded = ref(null);

async function load(n = 1) {
    const q = new URLSearchParams({ page: String(n) });
    Object.entries(filters).forEach(([k, v]) => v && q.set(k, v));
    await run(async () => { page.value = await api.get(`/audit?${q}`); });
}
onMounted(() => load());

const fmt = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' });
const detail = (e) => JSON.stringify({ before: e.before, after: e.after, context: e.context, ip: e.ip }, null, 2);
</script>

<template>
    <section class="space-y-4">
        <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('audit.title') }}</h1>

        <form class="card grid gap-3 sm:grid-cols-4" @submit.prevent="load(1)">
            <div><label for="fa" class="label">{{ t('audit.filterAction') }}</label><input id="fa" v-model.trim="filters.action" class="field" placeholder="auth."></div>
            <div><label for="ff" class="label">{{ t('audit.from') }}</label><input id="ff" v-model="filters.from" type="date" class="field"></div>
            <div><label for="ft" class="label">{{ t('audit.to') }}</label><input id="ft" v-model="filters.to" type="date" class="field"></div>
            <div class="flex items-end"><button type="submit" class="btn-primary w-full" :disabled="busy">{{ t('common.search') }}</button></div>
        </form>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>

        <div class="card overflow-x-auto p-0 sm:p-0">
            <table class="w-full text-left text-sm">
                <thead class="bg-stone-50 text-stone-600">
                    <tr><th class="p-3">{{ t('audit.when') }}</th><th class="p-3">{{ t('audit.who') }}</th><th class="p-3">{{ t('audit.action') }}</th><th class="p-3">{{ t('audit.details') }}</th></tr>
                </thead>
                <tbody>
                    <tr v-if="!page.data.length"><td colspan="4" class="p-3 text-stone-500">{{ t('audit.empty') }}</td></tr>
                    <template v-for="e in page.data" :key="e.id">
                        <tr class="border-t border-stone-100 align-top">
                            <td class="whitespace-nowrap p-3">{{ fmt(e.created_at) }}</td>
                            <td class="p-3">{{ e.user?.name || t('audit.system') }}</td>
                            <td class="p-3 font-mono">{{ e.action }}<span v-if="e.entity_type" class="text-stone-500"> · {{ e.entity_type }} #{{ e.entity_id }}</span></td>
                            <td class="p-3">
                                <button type="button" class="text-brand-700 underline" :aria-expanded="expanded === e.id" @click="expanded = expanded === e.id ? null : e.id">{{ t('audit.details') }}</button>
                            </td>
                        </tr>
                        <tr v-if="expanded === e.id"><td colspan="4" class="bg-stone-50 p-3"><pre class="overflow-x-auto text-xs whitespace-pre-wrap">{{ detail(e) }}</pre></td></tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between">
            <button type="button" class="btn-secondary" :disabled="busy || page.current_page <= 1" @click="load(page.current_page - 1)">{{ t('common.previous') }}</button>
            <span class="text-sm text-stone-600">{{ t('common.page', { page: page.current_page, last: page.last_page }) }}</span>
            <button type="button" class="btn-secondary" :disabled="busy || page.current_page >= page.last_page" @click="load(page.current_page + 1)">{{ t('common.next') }}</button>
        </div>
    </section>
</template>
