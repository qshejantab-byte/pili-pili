import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ApiError } from '../api';

/** Tracks busy state, field errors and a general message for one form. */
export function useForm() {
    const { t } = useI18n();
    const busy = ref(false);
    const errors = reactive({});
    const message = ref(null);

    async function run(fn) {
        busy.value = true;
        message.value = null;
        Object.keys(errors).forEach((k) => delete errors[k]);
        try {
            return await fn();
        } catch (error) {
            if (error instanceof ApiError) {
                Object.entries(error.errors).forEach(([k, v]) => { errors[k] = v[0]; });
                if (!Object.keys(error.errors).length) {
                    message.value = error.status === 403 && !error.body?.message ? t('errors.forbidden') : (error.body?.message || t('errors.generic'));
                }
            } else {
                message.value = t('app.offline');
            }
            return undefined;
        } finally {
            busy.value = false;
        }
    }

    return { busy, errors, message, run };
}
