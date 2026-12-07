<script setup>
import { BriefcaseBusiness, UtensilsCrossed } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';

/**
 * Front office ↔ back office. Shown only to people with "Access back office". Switching opens the first screen of
 * the other office: the front office's landing (usually Tables), or the back office's Overview.
 */
const props = defineProps({
    office: { type: String, required: true }, // front | back
    dark: { type: Boolean, default: false },
    compact: { type: Boolean, default: false },
});
const { t } = useI18n();
const auth = useAuthStore();
const router = useRouter();

function go(target) {
    if (target === props.office) return;
    router.push({ name: target === 'back' ? 'home' : auth.homeRoute() });
}
const options = [
    { key: 'front', icon: UtensilsCrossed },
    { key: 'back', icon: BriefcaseBusiness },
];
</script>

<template>
    <div v-if="auth.can('backoffice.access')" role="group" :aria-label="t('nav.office.label')" class="inline-flex shrink-0 rounded-xl p-1" :class="dark ? 'bg-white/10 ring-1 ring-white/10' : 'bg-stone-900/[0.06]'" data-test="office-switch">
        <button
            v-for="o in options" :key="o.key" type="button" :aria-pressed="office === o.key" :data-test="`office-${o.key}`"
            class="flex min-h-10 items-center gap-1.5 rounded-[0.5625rem] font-semibold whitespace-nowrap transition-colors"
            :class="[
                compact ? 'px-2.5 text-xs' : 'px-3.5 text-sm',
                office === o.key
                    ? (dark ? 'bg-white text-night-900' : 'surface-night shadow-(--shadow-raise)')
                    : (dark ? 'text-night-300 hover:text-white' : 'text-stone-600 hover:text-stone-900'),
            ]"
            @click="go(o.key)"
        >
            <component :is="o.icon" class="size-4 shrink-0" :class="office === o.key && !dark && 'text-brand-400'" aria-hidden="true" />
            <span :class="compact && office !== o.key && 'sr-only'">{{ t(`nav.office.${o.key}`) }}</span>
        </button>
    </div>
</template>
