import { markReachable, markUnreachable } from './composables/connection';
import { deviceHeader } from './deviceIdentity';

/**
 * Thin JSON client for the same-origin Laravel API (Sanctum SPA cookie auth).
 * All authorisation happens on the server; the client only reacts to answers.
 */

export class ApiError extends Error {
    constructor(status, body) {
        super(body?.message || `HTTP ${status}`);
        this.status = status;
        this.body = body || {};
        this.errors = body?.errors || {};
        this.code = body?.code || null;
    }

    /** First validation message for a field, if any. */
    field(name) {
        return this.errors[name]?.[0] ?? null;
    }
}

let csrfReady = false;
const listeners = { unauthorized: [] };

export function onUnauthorized(fn) {
    listeners.unauthorized.push(fn);
}

function readCookie(name) {
    const match = document.cookie.split('; ').find((c) => c.startsWith(`${name}=`));
    return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : null;
}

async function ensureCsrf() {
    if (csrfReady && readCookie('XSRF-TOKEN')) return;
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
    csrfReady = true;
}

export async function request(method, url, body, { retryCsrf = true } = {}) {
    const unsafe = method !== 'GET';
    if (unsafe) await ensureCsrf();

    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        // Server messages before login follow the language chosen on this device.
        'Accept-Language': document.documentElement.lang || 'en',
    };
    const isForm = body instanceof FormData;
    if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';
    const xsrf = readCookie('XSRF-TOKEN');
    if (unsafe && xsrf) headers['X-XSRF-TOKEN'] = xsrf;
    const device = deviceHeader();
    if (device) headers['X-Pili-Device'] = device;

    let response;
    try {
        response = await fetch(`/api${url}`, {
            method,
            headers,
            credentials: 'same-origin',
            body: body === undefined || isForm ? body : JSON.stringify(body),
        });
    } catch (error) {
        markUnreachable(); // no answer at all: the outcome of an unsafe request is unknown
        throw error;
    }
    markReachable();

    // CSRF token expired (e.g. after a session ended): refresh once and retry.
    if (response.status === 419 && retryCsrf) {
        csrfReady = false;
        return request(method, url, body, { retryCsrf: false });
    }

    const text = await response.text();
    const data = text ? JSON.parse(text) : null;

    if (!response.ok) {
        const error = new ApiError(response.status, data);
        if (response.status === 401) listeners.unauthorized.forEach((fn) => fn(error));
        throw error;
    }

    return data;
}

export const api = {
    get: (url) => request('GET', url),
    post: (url, body = {}) => request('POST', url, body),
    put: (url, body = {}) => request('PUT', url, body),
    patch: (url, body = {}) => request('PATCH', url, body),
    delete: (url) => request('DELETE', url),
    /** Multipart upload (e.g. the venue logo). The browser sets the boundary header. */
    upload: (url, formData) => request('POST', url, formData),
};
