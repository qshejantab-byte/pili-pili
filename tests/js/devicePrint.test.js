import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** Printing on a USB/Bluetooth printer connected to this phone or tablet (resources/js/devicePrint.js). */

const { api, queue } = vi.hoisted(() => {
    const queue = [];
    const api = {
        get: vi.fn(async () => ({ data: [] })),
        post: vi.fn(async (url) => (url.endsWith('/lease') ? { job: queue.shift() ?? null } : { status: 'printed' })),
    };
    return { api, queue };
});
vi.mock('../../resources/js/api', () => ({ api }));

function fakeUsbPrinter() {
    const written = [];
    const device = {
        opened: false, vendorId: 0x0416, productId: 0x5011, serialNumber: 'X1', productName: 'XP-58', configuration: null,
        open: vi.fn(async () => { device.opened = true; }),
        selectConfiguration: vi.fn(async () => {
            device.configuration = { interfaces: [{ interfaceNumber: 0, alternates: [{ interfaceClass: 7, endpoints: [{ direction: 'out', type: 'bulk', endpointNumber: 2 }] }] }] };
        }),
        claimInterface: vi.fn(async () => {}),
        transferOut: vi.fn(async (endpoint, data) => { written.push(...data); return { status: 'ok' }; }),
        close: vi.fn(async () => { device.opened = false; }),
    };
    return { device, written };
}

const job = (id, text) => ({ id, lease_token: `token-${id}`, bytes: btoa(text) });

describe('device printing', () => {
    let mod;
    let usb;

    beforeEach(async () => {
        vi.useFakeTimers();
        localStorage.clear();
        queue.length = 0;
        usb = fakeUsbPrinter();
        Object.defineProperty(navigator, 'usb', { configurable: true, value: { requestDevice: vi.fn(async () => usb.device), getDevices: vi.fn(async () => [usb.device]) } });
        vi.resetModules();
        mod = await import('../../resources/js/devicePrint.js');
    });

    afterEach(() => {
        mod.stop();
        vi.useRealTimers();
    });

    it('prints the next ticket and confirms it with the lease token', async () => {
        await mod.pair({ id: 7, name: 'Tablet printer', transport: 'web_usb' });
        queue.push(job(41, '\x1B@Kitchen'));

        await vi.advanceTimersByTimeAsync(2100);

        expect(String.fromCharCode(...usb.written)).toBe('\x1B@Kitchen');
        expect(api.post).toHaveBeenCalledWith('/device-printers/7/lease', { state: 'online' });
        expect(api.post).toHaveBeenCalledWith('/device-printers/7/jobs/41/ack', { lease_token: 'token-41', result: 'printed' });
        expect(mod.devicePrinters[7]).toMatchObject({ state: 'connected', printed: 1, device: 'XP-58' });
    });

    it('never prints a ticket twice when its confirmation was lost', async () => {
        await mod.pair({ id: 7, name: 'Tablet printer', transport: 'web_usb' });
        queue.push(job(41, 'A'));
        await vi.advanceTimersByTimeAsync(2100);
        queue.push({ ...job(41, 'A'), lease_token: 'token-again' }); // handed out again after the lease ran out

        await vi.advanceTimersByTimeAsync(2000);

        expect(usb.written).toHaveLength(1);
        expect(api.post).toHaveBeenCalledWith('/device-printers/7/jobs/41/ack', { lease_token: 'token-again', result: 'printed' });
    });

    it('reports a failed write so the ticket is retried', async () => {
        await mod.pair({ id: 7, name: 'Tablet printer', transport: 'web_usb' });
        usb.device.transferOut.mockResolvedValueOnce({ status: 'stall' });
        queue.push(job(42, 'B'));

        await vi.advanceTimersByTimeAsync(2100);

        expect(api.post).toHaveBeenCalledWith('/device-printers/7/jobs/42/ack', expect.objectContaining({ result: 'failed', retryable: true, error: 'phone/tablet: USB transfer stall' }));
        expect(mod.devicePrinters[7].state).toBe('error');
    });

    it('reconnects a saved USB printer after a reload, without a tap', async () => {
        await mod.pair({ id: 7, name: 'Tablet printer', transport: 'web_usb' });
        mod.stop();
        usb.device.opened = false;
        vi.resetModules();
        mod = await import('../../resources/js/devicePrint.js');

        mod.start();
        await vi.advanceTimersByTimeAsync(2100);

        expect(navigator.usb.getDevices).toHaveBeenCalled();
        expect(mod.devicePrinters[7].state).toBe('connected');
    });

    it('tells the cloud a disconnected printer is offline, so tickets go to the backup', async () => {
        await mod.pair({ id: 7, name: 'Tablet printer', transport: 'web_usb' });
        navigator.usb.getDevices.mockResolvedValue([]);
        usb.device.opened = false;

        await vi.advanceTimersByTimeAsync(2100);

        expect(api.post).toHaveBeenCalledWith('/device-printers/7/lease', { state: 'offline', detail: 'plug the printer in' });
        expect(usb.written).toHaveLength(0);
    });
});
