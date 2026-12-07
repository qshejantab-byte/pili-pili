<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

/**
 * Phase 7: offline operations the cloud could not apply on its own. A manager tries again, applies anyway
 * (only for checks that may be overridden, with a reason) or dismisses (with a reason). Nothing is lost.
 */
const { t, te, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const agents = ref([]);
const operations = ref([]);
const deciding = ref(null); // { op, action: 'apply'|'dismiss' }
const note = ref('');

const open = computed(() => operations.value.filter((o) => o.status === 'conflict'));
const history = computed(() => operations.value.filter((o) => o.status !== 'conflict'));
const canDecide = computed(() => auth.can('dayclose.approve'));
const time = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });
const typeLabel = (type) => t(`sync.types.${type.replace('.', '_')}`);
const reason = (op) => (op.conflict?.startsWith('pos_') && !te(`sync.conflicts.${op.conflict}`) ? t('sync.conflicts.pos') : t(`sync.conflicts.${op.conflict}`, op.conflict ?? ''));
const summary = (op) => {
    const p = op.payload ?? {};
    return [p.table_name && `→ ${p.table_name}`, p.item_name && `${p.qty ?? ''} × ${p.item_name}`, p.total !== undefined && `${p.total} RWF`, p.amount !== undefined && `${p.amount} RWF`]
        .filter(Boolean).join(' · ');
};

async function load() {
    const data = await api.get('/sync/operations');
    agents.value = data.agents;
    operations.value = data.operations;
}
onMounted(() => run(load));

async function retry(op) {
    const done = await run(() => api.post(`/sync/operations/${op.id}/resolve`, {}));
    if (done) {
        toast(done.status === 'applied' ? t('sync.retried') : t('sync.stillConflict', { reason: done.message }), done.status === 'applied' ? 'ok' : 'bad', 5000);
        await run(load);
    }
}

function decide(op, action) {
    deciding.value = { op, action };
    note.value = '';
}

async function confirmDecision() {
    const { op, action } = deciding.value;
    const done = await run(() => (action === 'apply'
        ? api.post(`/sync/operations/${op.id}/resolve`, { force: true, note: note.value })
        : api.post(`/sync/operations/${op.id}/dismiss`, { note: note.value })));
    if (done) {
        deciding.value = null;
        if (done.status === 'conflict') toast(t('sync.stillConflict', { reason: done.message }), 'bad', 5000);
        await run(load);
    }
}
</script>

<template>
    <section class="space-y-5">
        <PageHeader :title="t('sync.title')" :subtitle="t('sync.intro')" />
        <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>

        <div class="card">
            <h2 class="section-title mb-2">{{ t('sync.agents') }}</h2>
            <ul class="divide-y divide-line/70 text-sm">
                <li v-for="a in agents" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span class="font-medium">{{ a.name }}</span>
                    <span :class="a.pending ? 'text-amber-800' : 'text-stone-600'">{{ a.pending ? t('sync.waiting', { n: a.pending }) : t('sync.nothingWaiting') }}</span>
                    <span class="text-stone-500">{{ a.last_sync_at ? t('sync.lastSync', { time: time(a.last_sync_at) }) : t('sync.never') }}</span>
                </li>
            </ul>
        </div>

        <div>
            <h2 class="section-title mb-2">{{ t('sync.open') }} <span class="badge-bad ml-1">{{ open.length }}</span></h2>
            <EmptyState v-if="!open.length" :title="t('sync.empty')" />
            <ul class="space-y-3">
                <li v-for="op in open" :key="op.id" class="card space-y-2" :data-test="`conflict-${op.id}`">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold">{{ typeLabel(op.type) }} <span class="font-normal text-stone-600">{{ summary(op) }}</span></p>
                        <span class="badge-bad">{{ reason(op) }}</span>
                    </div>
                    <p class="text-sm text-stone-700">{{ op.message }}</p>
                    <p class="text-xs text-stone-500">{{ t('sync.by', { name: op.user ?? '—', time: time(op.occurred_at) }) }} · {{ t('sync.at', { time: time(op.occurred_at), date: op.business_date }) }}</p>
                    <div v-if="canDecide" class="flex flex-wrap gap-2">
                        <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="retry(op)">{{ t('sync.retry') }}</button>
                        <button v-if="op.forceable" type="button" class="btn-primary btn-sm" :disabled="busy" @click="decide(op, 'apply')">{{ t('sync.applyAnyway') }}</button>
                        <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="decide(op, 'dismiss')">{{ t('sync.dismiss') }}</button>
                    </div>
                </li>
            </ul>
        </div>

        <div v-if="history.length">
            <h2 class="section-title mb-2">{{ t('sync.history') }}</h2>
            <ul class="card divide-y divide-line/70 text-sm">
                <li v-for="op in history" :key="op.id" class="py-2">
                    <p><span class="font-medium">{{ typeLabel(op.type) }}</span> <span class="text-stone-600">{{ summary(op) }}</span> · <span class="badge-neutral">{{ t(`sync.statuses.${op.status}`) }}</span></p>
                    <p v-if="op.resolved_by" class="text-stone-600">{{ t('sync.resolved', { status: t(`sync.statuses.${op.status}`), name: op.resolved_by, note: op.resolution_note }) }}</p>
                    <p v-for="n in op.notes ?? []" :key="n" class="text-stone-600">{{ n }}</p>
                    <p v-if="op.status === 'rejected'" class="text-red-700">{{ op.message }}</p>
                </li>
            </ul>
        </div>

        <BaseModal v-if="deciding" :title="deciding.action === 'apply' ? t('sync.applyTitle') : t('sync.dismissTitle')" size="sm" @close="deciding = null">
            <form id="sync-decide" class="space-y-3" novalidate @submit.prevent="confirmDecision">
                <p class="text-sm text-stone-700">{{ deciding.action === 'apply' ? t('sync.applyBody') : t('sync.dismissBody') }}</p>
                <div>
                    <label for="sync-note" class="label">{{ t('sync.note') }}</label>
                    <textarea id="sync-note" v-model.trim="note" rows="3" maxlength="255" class="field" required />
                    <p v-if="errors.note" class="error-text">{{ errors.note }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="deciding = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="sync-decide" :class="deciding.action === 'apply' ? 'btn-primary' : 'btn-danger'" :disabled="busy || note.length < 3">
                    {{ deciding.action === 'apply' ? t('sync.applyAnyway') : t('sync.dismiss') }}
                </button>
            </template>
        </BaseModal>
    </section>
</template>
