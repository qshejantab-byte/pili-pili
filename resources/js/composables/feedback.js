import { reactive, ref } from 'vue';

/**
 * App-wide feedback: short toasts for completed actions, and an in-app confirmation dialog that states the
 * consequence before anything irreversible happens (it replaces window.confirm).
 */
export const toasts = reactive([]);
let nextId = 1;

/** @param {'ok'|'bad'|'info'} tone */
export function toast(text, tone = 'ok', ms = 3200) {
    const id = nextId++;
    toasts.push({ id, text, tone });
    setTimeout(() => dismissToast(id), ms);
}

export function dismissToast(id) {
    const i = toasts.findIndex((x) => x.id === id);
    if (i >= 0) toasts.splice(i, 1);
}

/** A dialog opens: finished "done" messages must not cover its text or its buttons. Errors stay. */
export function clearDoneToasts() {
    toasts.filter((x) => x.tone !== 'bad').forEach((x) => dismissToast(x.id));
}

export const confirmState = ref(null);

/**
 * Asks before a consequential action. Resolves true when confirmed.
 * @param {{ title: string, body?: string, confirm?: string, tone?: 'danger'|'brand'|'primary' }} options
 */
export function confirmAction(options) {
    return new Promise((resolve) => {
        confirmState.value?.resolve(false);
        confirmState.value = { tone: 'primary', ...options, resolve };
    });
}

export function settleConfirm(answer) {
    const current = confirmState.value;
    confirmState.value = null;
    current?.resolve(answer);
}
