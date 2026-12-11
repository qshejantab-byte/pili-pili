import { describe, expect, it, vi } from 'vitest';
import { mountAs } from './helpers';

const { api } = vi.hoisted(() => ({ api: { get: vi.fn(), post: vi.fn(async () => ({})) } }));
vi.mock('../../resources/js/api', () => ({ ApiError: Error, api }));

const { default: FoundPrinterPicker } = await import('../../resources/js/components/FoundPrinterPicker.vue');

const agent = (over = {}) => ({
    id: 1, name: 'Kitchen PC', online: true, revoked: false,
    devices: {
        printers: [{ name: 'POS58 Printer', driver: 'POS58ENG', port: 'USB001', via: 'usb', status: 'Normal' }],
        ports: [{ port: 'COM7', via: 'bluetooth', name: 'MPT-II_3054', address: '86677AA43054' }],
        found_at: '2026-12-09T14:00:00+00:00', looking: false,
    },
    ...over,
});

describe('picking a printer found on a PC', () => {
    it('lists installed printers and paired Bluetooth printers, and picks the connection with a paper guess', async () => {
        const w = mountAs(FoundPrinterPicker, ['printers.manage'], { props: { agents: [agent()], printers: [] } });
        expect(w.text()).toContain('POS58 Printer');
        expect(w.text()).toContain('USB, installed in Windows');
        expect(w.text()).toContain('MPT-II_3054');

        await w.get('[data-test="found-w:POS58 Printer"]').trigger('click');
        expect(w.emitted('pick')[0][0]).toEqual({ transport: 'usb_spooler', address: 'POS58 Printer', agent_id: 1, name: 'POS58 Printer', paper_mm: 58 });

        await w.get('[data-test="found-c:COM7"]').trigger('click');
        expect(w.emitted('pick')[1][0]).toMatchObject({ transport: 'bluetooth_serial', address: 'COM7', name: 'MPT-II_3054', paper_mm: null });
    });

    it('cannot pick a printer that is already added, except the one being edited', () => {
        const saved = [{ id: 9, name: 'Pastry', agent_id: 1, transport: 'usb_spooler', address: 'pos58 printer' }];
        const w = mountAs(FoundPrinterPicker, ['printers.manage'], { props: { agents: [agent()], printers: saved } });
        expect(w.get('[data-test="found-w:POS58 Printer"]').attributes('disabled')).toBeDefined();
        expect(w.text()).toContain('Already added as Pastry');

        const editing = mountAs(FoundPrinterPicker, ['printers.manage'], { props: { agents: [agent()], printers: saved, editingId: 9 } });
        expect(editing.get('[data-test="found-w:POS58 Printer"]').attributes('disabled')).toBeUndefined();
    });

    it('asks the print station to look again and shows the new list', async () => {
        vi.useFakeTimers();
        api.get.mockResolvedValueOnce({ data: [agent({ devices: { ...agent().devices, looking: true } })] })
            .mockResolvedValueOnce({ data: [agent()] });
        const w = mountAs(FoundPrinterPicker, ['printers.manage'], { props: { agents: [agent()], printers: [] } });

        await w.get('[data-test="find-1"]').trigger('click');
        await vi.advanceTimersByTimeAsync(0);
        expect(api.post).toHaveBeenCalledWith('/agents/1/find-devices');
        expect(w.text()).toContain('Looking');

        await vi.advanceTimersByTimeAsync(2000);
        expect(w.text()).toContain('Looking');
        await vi.advanceTimersByTimeAsync(2000);
        expect(w.emitted('agents')).toHaveLength(2);
        expect(w.text()).not.toContain('Looking');
        vi.useRealTimers();
    });

    it('explains what to do when a print station has not listed anything', () => {
        const w = mountAs(FoundPrinterPicker, ['printers.manage'], { props: { agents: [agent({ online: false, devices: { printers: [], ports: [], found_at: null, looking: false } })], printers: [] } });
        expect(w.text()).toContain('Start this print station on its PC');
        expect(w.get('[data-test="find-1"]').attributes('disabled')).toBeDefined();
    });
});
