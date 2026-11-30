<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAuthStore } from '../stores/auth';

const { t } = useI18n();
const auth = useAuthStore();
const perms = computed(() => auth.permissions.map((k) => t(`perm.${k}`)));
</script>

<template>
    <section class="space-y-4">
        <h1 class="text-2xl font-bold">{{ t('home.hello', { name: auth.user?.name }) }}</h1>
        <p class="text-slate-600">{{ t('home.intro') }}</p>
        <div class="card">
            <h2 class="mb-3 font-semibold">{{ t('home.yourPermissions') }}</h2>
            <p v-if="!perms.length" class="text-slate-600">{{ t('home.nothing') }}</p>
            <ul v-else class="flex flex-wrap gap-2">
                <li v-for="p in perms" :key="p" class="rounded-full bg-slate-100 px-3 py-1 text-sm">{{ p }}</li>
            </ul>
        </div>
    </section>
</template>
