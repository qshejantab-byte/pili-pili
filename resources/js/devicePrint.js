import { reactive } from 'vue';
import { api } from './api';

/**
 * Printing on a thermal printer connected to THIS phone or tablet: Bluetooth (BLE, Web Bluetooth) or USB (WebUSB, Android OTG).
 *
 * The cloud keeps the queue exactly as for the venue print service: this device asks for the printer's next ticket,
 * receives ready-made ESC/POS bytes, writes them and confirms with the lease token. If the device stops, the ticket's
 * lease runs out and it is handed out again; a printer nobody reports for 90 s counts as down and new tickets go to
 * its backup printer.
 *
 * Browser support (stated plainly): Chrome or Edge on Android, Windows, macOS, ChromeOS. Not Safari / iPhone / iPad.
 * Bluetooth printers must offer BLE; "classic" Bluetooth-only printers (SPP) cannot be reached from a web page:
 * pair those with the venue PC instead (Bluetooth on the print service).
 */

const STORAGE_KEY = 'pili.devicePrinters';
const PRINTED_KEY = 'pili.devicePrinted';
const POLL_MS = 2000;
const OFFLINE_REPORT_MS = 30000;
const BLE_CHUNK = 100; // bytes per write: fits the usual BLE packet size of thermal printers
const USB_CHUNK = 16384;

/** GATT services used by common ESC/POS BLE printers (Xprinter, generic 58/80 mm, ISSC/Microchip modules). */
const BLE_SERVICES = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
    '0000ff00-0000-1000-8000-00805f9b34fb',
    '0000ffe0-0000-1000-8000-00805f9b34fb',
    '0000fee7-0000-1000-8000-00805f9b34fb',
];

export const support = {
    bluetooth: typeof navigator !== 'undefined' && !!navigator.bluetooth,
    usb: typeof navigator !== 'undefined' && !!navigator.usb,
};

/** printerId => { printerId, name, transport, device: label, state: 'connected'|'disconnected'|'needs_tap'|'printing'|'error', detail, printed } */
export const devicePrinters = reactive({});

const links = new Map(); // printerId => { write(bytes), close(), connected() }
let timer = null;
let busy = false;
const lastOfflineReport = new Map();

function readJson(key, fallback) {
    try {
        return JSON.parse(localStorage.getItem(key)) ?? fallback;
    } catch {
        return fallback;
    }
}

function writeJson(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        /* private mode: pairing lasts until the page is closed */
    }
}

function saved() {
    return readJson(STORAGE_KEY, {});
}

function remember(printerId, info) {
    writeJson(STORAGE_KEY, { ...saved(), [printerId]: info });
}

function setState(printerId, state, detail = null) {
    if (devicePrinters[printerId]) Object.assign(devicePrinters[printerId], { state, detail });
}

// ── Tickets already printed here (a lost confirmation must not print the ticket twice) ──

function printedJobs() {
    return readJson(PRINTED_KEY, []);
}

function markPrinted(jobId) {
    writeJson(PRINTED_KEY, [jobId, ...printedJobs().filter((id) => id !== jobId)].slice(0, 300));
}

// ── Bluetooth (BLE) ──

async function findWritable(server) {
    const services = await server.getPrimaryServices();
    for (const service of services) {
        for (const ch of await service.getCharacteristics()) {
            if (ch.properties.write || ch.properties.writeWithoutResponse) return ch;
        }
    }
    throw new Error('this Bluetooth device has no printer channel (is it a BLE printer?)');
}

async function bleLink(device) {
    const server = device.gatt.connected ? device.gatt : await device.gatt.connect();
    const ch = await findWritable(server);
    return {
        connected: () => device.gatt.connected,
        async write(bytes) {
            for (let i = 0; i < bytes.length; i += BLE_CHUNK) {
                const part = bytes.subarray(i, i + BLE_CHUNK);
                if (ch.properties.write) {
                    await ch.writeValueWithResponse(part); // the printer confirms each part: no overflow
                } else {
                    await ch.writeValueWithoutResponse(part);
                    await new Promise((r) => setTimeout(r, 20)); // let a slow printer keep up
                }
            }
        },
        close: () => device.gatt.connected && device.gatt.disconnect(),
    };
}

// ── USB ──

async function usbLink(device) {
    if (!device.opened) await device.open();
    if (device.configuration === null) await device.selectConfiguration(1);
    let found = null;
    for (const iface of device.configuration.interfaces) {
        for (const alt of iface.alternates) {
            const out = alt.endpoints.find((e) => e.direction === 'out' && e.type === 'bulk');
            if (out && (!found || alt.interfaceClass === 7)) found = { iface: iface.interfaceNumber, endpoint: out.endpointNumber };
        }
    }
    if (!found) throw new Error('this USB device has no printer output');
    await device.claimInterface(found.iface);
    return {
        connected: () => device.opened,
        async write(bytes) {
            for (let i = 0; i < bytes.length; i += USB_CHUNK) {
                const r = await device.transferOut(found.endpoint, bytes.subarray(i, i + USB_CHUNK));
                if (r.status !== 'ok') throw new Error(`USB transfer ${r.status}`);
            }
        },
        close: () => device.opened && device.close(),
    };
}

// ── Pairing (needs a tap: browsers only show the device picker after a user gesture) ──

/** Asks the user to choose the printer and links it to the POS printer `printer` ({ id, name, transport }). */
export async function pair(printer) {
    let link;
    let info;
    if (printer.transport === 'web_usb') {
        if (!support.usb) throw new Error('unsupported');
        const device = await navigator.usb.requestDevice({ filters: [] });
        link = await usbLink(device);
        info = { transport: 'web_usb', label: device.productName || 'USB printer', vendorId: device.vendorId, productId: device.productId, serialNumber: device.serialNumber || null };
    } else {
        if (!support.bluetooth) throw new Error('unsupported');
        const device = await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: BLE_SERVICES });
        link = await bleLink(device);
        device.addEventListener('gattserverdisconnected', () => setState(printer.id, 'disconnected'));
        info = { transport: 'web_bluetooth', label: device.name || 'Bluetooth printer', deviceId: device.id };
    }
    links.get(printer.id)?.close();
    links.set(printer.id, link);
    remember(printer.id, { ...info, name: printer.name });
    devicePrinters[printer.id] = { printerId: printer.id, name: printer.name, transport: info.transport, device: info.label, state: 'connected', detail: null, printed: 0 };
    start();
}

export function unpair(printerId) {
    links.get(printerId)?.close();
    links.delete(printerId);
    const all = saved();
    delete all[printerId];
    writeJson(STORAGE_KEY, all);
    delete devicePrinters[printerId];
    // Tell the cloud at once, so new tickets go to the backup printer.
    api.post(`/device-printers/${printerId}/lease`, { state: 'offline', detail: 'unpaired from this device' }).catch(() => {});
}

/** Reconnects saved printers without a tap where the browser allows it (USB always, Bluetooth on recent Chrome). */
async function reconnect(printerId, info) {
    if (info.transport === 'web_usb' && support.usb) {
        const device = (await navigator.usb.getDevices()).find((d) => d.vendorId === info.vendorId && d.productId === info.productId
            && (!info.serialNumber || d.serialNumber === info.serialNumber));
        if (!device) return setState(printerId, 'disconnected', 'plug the printer in');
        links.set(printerId, await usbLink(device));
        return setState(printerId, 'connected');
    }
    if (info.transport === 'web_bluetooth' && support.bluetooth && navigator.bluetooth.getDevices) {
        const device = (await navigator.bluetooth.getDevices()).find((d) => d.id === info.deviceId);
        if (device) {
            device.addEventListener('gattserverdisconnected', () => setState(printerId, 'disconnected'));
            links.set(printerId, await bleLink(device));
            return setState(printerId, 'connected');
        }
    }
    setState(printerId, 'needs_tap', 'tap Reconnect');
}

// ── The print loop ──

function base64ToBytes(b64) {
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return bytes;
}

async function serve(printerId) {
    const entry = devicePrinters[printerId];
    const link = links.get(printerId);
    if (!link || !link.connected()) {
        if (entry.state === 'connected' || entry.state === 'printing') setState(printerId, 'disconnected');
        if (entry.state === 'disconnected') {
            try {
                await reconnect(printerId, saved()[printerId]);
            } catch (e) {
                setState(printerId, 'disconnected', e.message);
            }
        }
        // Say so now and then: the cloud then sends new tickets to the backup printer.
        if (Date.now() - (lastOfflineReport.get(printerId) ?? 0) > OFFLINE_REPORT_MS && !links.get(printerId)?.connected()) {
            lastOfflineReport.set(printerId, Date.now());
            await api.post(`/device-printers/${printerId}/lease`, { state: 'offline', detail: entry.detail || 'not connected to the phone/tablet' }).catch(() => {});
        }
        return;
    }

    const { job } = await api.post(`/device-printers/${printerId}/lease`, { state: 'online' });
    if (!job) return;
    const ack = (body) => api.post(`/device-printers/${printerId}/jobs/${job.id}/ack`, { lease_token: job.lease_token, ...body });

    if (printedJobs().includes(job.id)) {
        await ack({ result: 'printed' }); // printed earlier, the confirmation was lost: confirm again, never print twice
        return;
    }
    setState(printerId, 'printing');
    try {
        await link.write(base64ToBytes(job.bytes));
        markPrinted(job.id);
        entry.printed++;
        setState(printerId, 'connected');
    } catch (e) {
        setState(printerId, link.connected() ? 'error' : 'disconnected', e.message);
        await ack({ result: 'failed', error: `phone/tablet: ${e.message}`.slice(0, 250), retryable: true });
        return;
    }
    await ack({ result: 'printed' });
}

async function tick() {
    if (busy || document.visibilityState === 'hidden') return;
    busy = true;
    try {
        for (const id of Object.keys(devicePrinters)) {
            try {
                await serve(Number(id));
            } catch {
                /* the cloud is unreachable or the lease was lost: the ticket stays safe in the queue */
            }
        }
    } finally {
        busy = false;
    }
}

/** Starts printing for the printers paired with this device (called once the user is signed in with printers.device). */
export function start() {
    for (const [id, info] of Object.entries(saved())) {
        devicePrinters[id] ??= { printerId: Number(id), name: info.name, transport: info.transport, device: info.label, state: links.has(Number(id)) ? 'connected' : 'disconnected', detail: null, printed: 0 };
    }
    if (!timer && Object.keys(devicePrinters).length) timer = setInterval(tick, POLL_MS);
}

export function stop() {
    clearInterval(timer);
    timer = null;
}

/** Tap-to-reconnect for a Bluetooth printer the browser will not reconnect by itself. */
export async function reconnectWithTap(printerId) {
    const info = saved()[printerId];
    await pair({ id: printerId, name: info?.name ?? '', transport: info?.transport ?? 'web_bluetooth' });
}
