<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Back office "Voids" (owner decision, 2026-12-09). A void takes effect at once (the kitchen gets the CANCEL ticket,
 * the item leaves the bill); then someone with "Approve voids" approves or rejects it. Nobody reviews their own void.
 * A rejection puts the item back on the order if it is still open or billed; otherwise it is recorded as not recovered.
 */
const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const pending = ref([]);
const decided = ref([]);
const tab = ref('pending');
const deciding = ref(null); // { void, action: 'approve'|'reject' }
const text = ref('');

const money = (n) => formatMoney(n, auth.settings?.currency ?? 'RWF', locale.value);
const time = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' }) : '');
const where = (v) => [v.order.table && t('voidReview.table', { name: v.order.table }), t('voidReview.order', { n: v.order.number })].filter(Boolean).join(' · ');
const outcome = (v) => {
    if (v.review_status === 'approved') return v.automatic ? t('voidReview.autoApproved') : t('voidReview.approvedBy', { name: v.reviewed_by });
    return t(v.reinstated ? 'voidReview.rejectedBack' : 'voidReview.rejectedLost', { name: v.reviewed_by });
};
const list = computed(() => (tab.value === 'pending' ? pending.value : decided.value));

async function load() {
    const data = await api.get('/voids/review');
    pending.value = data.pending;
    decided.value = data.decided;
}
onMounted(() => run(load));

function decide(v, action) {
    deciding.value = { void: v, action };
    text.value = '';
}

async function confirmDecision() {
    const { void: v, action } = deciding.value;
    const done = await run(() => (action === 'approve'
        ? api.post(`/voids/${v.id}/approve`, { note: text.value || null })
        : api.post(`/voids/${v.id}/reject`, { reason: text.value })));
    if (done) {
        deciding.value = null;
        toast(action === 'approve' ? t('voidReview.approved') : t(done.reinstated ? 'voidReview.putBack' : 'voidReview.notRecovered'));
        await run(load);
    }
}
</script>

<template>
    <section class="space-y-5">
        <PageHeader :title="t('voidReview.title')" :subtitle="t('voidReview.intro')" />
        <p v-if="message && !deciding" class="alert-bad" role="alert">{{ message }}</p>

        <div class="flex gap-2" role="tablist">
            <button type="button" role="tab" class="btn-sm" :class="tab === 'pending' ? 'btn-primary' : 'btn-secondary'" :aria-selected="tab === 'pending'" data-test="tab-pending" @click="tab = 'pending'">
                {{ t('voidReview.waiting') }} <span class="ml-1 tabular-nums">{{ pending.length }}</span>
            </button>
            <button type="button" role="tab" class="btn-sm" :class="tab === 'decided' ? 'btn-primary' : 'btn-secondary'" :aria-selected="tab === 'decided'" data-test="tab-decided" @click="tab = 'decided'">
                {{ t('voidReview.decided') }}
            </button>
        </div>

        <EmptyState v-if="!list.length" :title="tab === 'pending' ? t('voidReview.nothingWaiting') : t('voidReview.nothingDecided')" />
        <ul class="space-y-3">
            <li v-for="v in list" :key="v.id" class="card space-y-2" :data-test="`void-${v.id}`">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-semibold">{{ v.qty }} × {{ v.item_name }} <span class="font-normal text-stone-600">· {{ money(v.amount) }}</span></p>
                    <span class="text-sm text-stone-600">{{ where(v) }}</span>
                </div>
                <p class="text-sm"><span class="font-semibold">{{ t('voidReview.voidedBy', { name: v.voided_by }) }}</span> · {{ time(v.created_at) }}</p>
                <p class="text-sm text-stone-700">{{ t('voidReview.reason') }}: {{ v.reason }}<template v-if="v.note"> — {{ v.note }}</template></p>
                <p class="text-sm text-stone-600">{{ t('voidReview.stock') }}: {{ t(`reports.values.${v.disposition}`) }}</p>

                <template v-if="v.review_status === 'pending'">
                    <p v-if="v.own" class="text-sm text-amber-800">{{ t('voidReview.own') }}</p>
                    <div v-else class="flex flex-wrap gap-2">
                        <button type="button" class="btn-primary btn-sm" :disabled="busy" @click="decide(v, 'approve')">{{ t('voidReview.approve') }}</button>
                        <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="decide(v, 'reject')">{{ t('voidReview.reject') }}</button>
                    </div>
                </template>
                <template v-else>
                    <p class="text-sm" :class="v.review_status === 'approved' ? 'text-emerald-800' : 'text-red-700'">
                        {{ outcome(v) }} <span v-if="v.reviewed_at" class="text-stone-500">· {{ time(v.reviewed_at) }}</span>
                    </p>
                    <p v-if="v.review_note && !v.automatic" class="text-sm text-stone-600">{{ v.review_note }}</p>
                </template>
            </li>
        </ul>

        <BaseModal v-if="deciding" :title="deciding.action === 'approve' ? t('voidReview.approveTitle') : t('voidReview.rejectTitle')" size="sm" @close="deciding = null">
            <form id="void-decide" class="space-y-3" novalidate @submit.prevent="confirmDecision">
                <p class="text-sm font-medium">{{ deciding.void.qty }} × {{ deciding.void.item_name }} · {{ money(deciding.void.amount) }} · {{ t('voidReview.voidedBy', { name: deciding.void.voided_by }) }}</p>
                <p class="text-sm text-stone-700" data-test="decide-effect">
                    <template v-if="deciding.action === 'approve'">{{ t('voidReview.approveBody') }}</template>
                    <template v-else>{{ deciding.void.recoverable ? t('voidReview.rejectBack') : t('voidReview.rejectLost') }}</template>
                </p>
                <div>
                    <label for="void-decide-text" class="label">{{ deciding.action === 'approve' ? t('voidReview.note') : t('voidReview.rejectReason') }}</label>
                    <textarea id="void-decide-text" v-model.trim="text" rows="3" maxlength="255" class="field" :required="deciding.action === 'reject'" />
                    <p v-if="errors.reason || errors.note" class="error-text">{{ errors.reason || errors.note }}</p>
                </div>
                <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="deciding = null">{{ t('common.cancel') }}</button>
                <button
                    type="submit"
                    form="void-decide"
                    :class="deciding.action === 'approve' ? 'btn-primary' : 'btn-danger'"
                    :disabled="busy || (deciding.action === 'reject' && text.length < 3)"
                >
                    {{ deciding.action === 'approve' ? t('voidReview.approve') : t('voidReview.reject') }}
                </button>
            </template>
        </BaseModal>
    </section>
</template>
