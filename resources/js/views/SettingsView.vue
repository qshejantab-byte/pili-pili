<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
import { useAuthStore } from '../stores/auth';
import { useForm } from '../composables/useForm';

const { t } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const form = reactive({ venue_name: '', idle_timeout_minutes: 15, default_locale: 'en' });
const saved = ref(false);

onMounted(() => run(async () => Object.assign(form, await api.get('/settings'))));

async function save() {
    saved.value = false;
    const ok = await run(() => api.patch('/settings', { ...form, idle_timeout_minutes: Number(form.idle_timeout_minutes) }));
    if (ok) {
        saved.value = true;
        await auth.refresh();
    }
}
</script>

<template>
    <section class="max-w-xl space-y-4">
        <h1 class="text-2xl font-bold">{{ t('settings.title') }}</h1>
        <form class="card space-y-4" novalidate @submit.prevent="save">
            <div>
                <label for="sv" class="label">{{ t('settings.venueName') }}</label>
                <input id="sv" v-model.trim="form.venue_name" class="field" maxlength="120">
                <p v-if="errors.venue_name" class="error-text">{{ errors.venue_name }}</p>
            </div>
            <div>
                <label for="si" class="label">{{ t('settings.idle') }}</label>
                <input id="si" v-model="form.idle_timeout_minutes" type="number" min="1" max="480" inputmode="numeric" class="field">
                <p v-if="errors.idle_timeout_minutes" class="error-text">{{ errors.idle_timeout_minutes }}</p>
            </div>
            <div>
                <label for="sl" class="label">{{ t('settings.defaultLocale') }}</label>
                <select id="sl" v-model="form.default_locale" class="field">
                    <option value="en">{{ t('lang.en') }}</option>
                    <option value="fr">{{ t('lang.fr') }}</option>
                </select>
            </div>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <p v-if="saved" class="text-sm text-emerald-800" role="status">{{ t('common.saved') }}</p>
            <div class="flex justify-end"><button type="submit" class="btn-primary" :disabled="busy">{{ t('common.save') }}</button></div>
        </form>
    </section>
</template>
