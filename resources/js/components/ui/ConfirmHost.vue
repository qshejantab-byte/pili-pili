<script setup>
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { confirmState, settleConfirm } from '../../composables/feedback';

const { t } = useI18n();
const toneClass = { danger: 'btn-danger', brand: 'btn-brand', primary: 'btn-primary' };
</script>

<template>
    <BaseModal v-if="confirmState" :title="confirmState.title" size="sm" @close="settleConfirm(false)">
        <p v-if="confirmState.body" class="text-[0.9375rem] leading-relaxed text-stone-700">{{ confirmState.body }}</p>
        <template #footer>
            <button type="button" class="btn-secondary" @click="settleConfirm(false)">{{ confirmState.cancel || t('common.cancel') }}</button>
            <button type="button" :class="toneClass[confirmState.tone] || 'btn-primary'" data-confirm @click="settleConfirm(true)">{{ confirmState.confirm || t('common.confirm') }}</button>
        </template>
    </BaseModal>
</template>
