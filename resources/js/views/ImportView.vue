<script setup>
import { CircleCheck, Download, FileUp } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

/**
 * First set-up from the PILI templates (Phase 9, docs/SETUP.md): menu, then stock, then recipes. Each file is
 * checked first (every problem listed, nothing created); the import creates everything at once, or nothing.
 */
const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const KINDS = { menu: ['menu.manage', 'prices.manage'], stock: ['stock.manage'], recipes: ['stock.recipes'] };
const kinds = computed(() => Object.keys(KINDS).filter((k) => KINDS[k].every((p) => auth.can(p))));
const kind = ref(kinds.value[0]);
const file = ref(null);
const result = ref(null);
const input = ref(null);

function choose(k) {
    kind.value = k;
    file.value = null;
    result.value = null;
    if (input.value) input.value.value = '';
}

async function send(mode) {
    const body = new FormData();
    body.append('file', file.value);
    body.append('mode', mode);
    const data = await run(() => api.post(`/setup-import/${kind.value}`, body));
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

        <div class="mb-5 grid gap-3 sm:grid-cols-3">
            <button v-for="(k, i) in kinds" :key="k" type="button" class="panel p-4 text-left transition" :class="kind === k ? 'ring-2 ring-brand-500' : 'hover:ring-line-strong'" :data-test="`import-${k}`" @click="choose(k)">
                <span class="eyebrow">{{ i + 1 }}</span>
                <span class="block font-semibold">{{ t(`import.kinds.${k}`) }}</span>
                <span class="mt-1 block text-sm text-stone-600">{{ t(`import.kindHints.${k}`) }}</span>
            </button>
        </div>

        <div v-if="kind" class="panel space-y-4 p-4 sm:p-5">
            <a :href="`/templates/pili-${kind}.csv`" download class="btn-secondary btn-sm"><Download class="size-4" aria-hidden="true" />{{ t('import.template') }}</a>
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
