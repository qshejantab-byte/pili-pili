<script setup>
import { CircleCheck, Download, FileUp } from 'lucide-vue-next';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

/**
 * First set-up from the PILI products template (docs/SETUP.md): families, items, prices and, for items sold as they
 * are, their stock. The file is checked first (every problem listed, nothing created); the import creates
 * everything at once, or nothing.
 */
const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const allowed = ['menu.manage', 'prices.manage', 'stock.manage'].every((p) => auth.can(p));
const file = ref(null);
const result = ref(null);
const input = ref(null);

async function send(mode) {
    const body = new FormData();
    body.append('file', file.value);
    body.append('mode', mode);
    const data = await run(() => api.post('/setup-import/menu', body));
    if (!data) return;
    result.value = data;
    if (data.imported) {
        toast(t('import.done', { n: data.rows }));
        file.value = null;
        input.value.value = '';
    }
}
</script>

<template>
    <section class="max-w-4xl">
        <PageHeader :title="t('import.title')" :subtitle="t('import.intro')" />

        <p v-if="!allowed" class="alert-warn mb-4" data-test="import-locked">{{ t('import.locked') }}</p>

        <div v-else class="panel space-y-4 p-4 sm:p-5">
            <p class="text-sm text-stone-600">{{ t('import.columns') }}</p>
            <a href="/templates/pili-menu.csv" download class="btn-secondary btn-sm"><Download class="size-4" aria-hidden="true" />{{ t('import.template') }}</a>
            <div>
                <label for="import-file" class="label">{{ t('import.file') }}</label>
                <input id="import-file" ref="input" type="file" accept=".csv,text/csv" class="field" data-test="import-file" @change="file = $event.target.files[0] ?? null; result = null">
                <p v-if="errors.file" class="error-text">{{ errors.file }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn-primary" :disabled="!file || busy" data-test="import-check" @click="send('check')"><FileUp class="size-5" aria-hidden="true" />{{ t('import.check') }}</button>
                <button v-if="result?.valid && !result.imported" type="button" class="btn-brand" :disabled="busy" data-test="import-go" @click="send('import')">{{ t('import.import', { n: result.rows }) }}</button>
            </div>
            <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>

            <template v-if="result">
                <p v-if="result.imported" class="alert-ok" data-test="import-done"><CircleCheck class="size-5" aria-hidden="true" />{{ t('import.done', { n: result.rows }) }}</p>
                <p v-else-if="result.valid" class="alert-ok" data-test="import-ok">{{ t('import.ok', { n: result.rows }) }}</p>
                <div v-else class="alert-bad block" data-test="import-errors">
                    <p class="font-semibold">{{ t('import.problems') }}</p>
                    <ul class="mt-1 list-disc pl-5 text-sm">
                        <li v-for="(e, i) in result.errors" :key="i">{{ t('import.row', { row: e.row }) }}<template v-if="e.column"> · {{ e.column }}</template>: {{ e.message }}</li>
                    </ul>
                </div>
                <div v-if="result.warnings.length" class="alert-warn block">
                    <p class="font-semibold">{{ t('import.warnings') }}</p>
                    <ul class="mt-1 list-disc pl-5 text-sm"><li v-for="w in result.warnings" :key="w">{{ w }}</li></ul>
                </div>
                <div v-if="!result.imported && result.preview.length" class="overflow-x-auto">
                    <p class="label">{{ t('import.preview') }}</p>
                    <table class="data-table">
                        <thead><tr><th v-for="c in Object.keys(result.preview[0])" :key="c">{{ c }}</th></tr></thead>
                        <tbody><tr v-for="(r, i) in result.preview" :key="i"><td v-for="c in Object.keys(r)" :key="c">{{ r[c] }}</td></tr></tbody>
                    </table>
                </div>
            </template>
        </div>
        <p class="hint mt-4"><a href="/templates/pili-staff-planning.csv" download class="underline">{{ t('import.staffTemplate') }}</a></p>
    </section>
</template>
