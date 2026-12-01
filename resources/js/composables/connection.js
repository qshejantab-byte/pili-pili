import { ref } from 'vue';

/**
 * Whether the server can be reached. The browser's own flag is a hint; a failed or successful request is
 * the truth (a venue Wi-Fi can be "connected" with no route to the server).
 */
export const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine);
export const lastFailure = ref(null);

export function markReachable() {
    online.value = true;
}

export function markUnreachable() {
    online.value = false;
    lastFailure.value = Date.now();
}

if (typeof window !== 'undefined') {
    window.addEventListener('offline', markUnreachable);
    window.addEventListener('online', markReachable);
}
