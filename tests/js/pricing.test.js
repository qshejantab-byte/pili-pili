import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api } = vi.hoisted(() => {
    const rule = {
        id: 1, name: 'Happy hour', item_id: null, category_id: 10, event_id: null, days: 31, start_time: '17:00', end_time: '19:00',
        valid_from: null, valid_until: null, type: 'percent', value: 2000, sponsor_id: null, priority: 0, active: true, version: 3,
        target: { type: 'category', name: 'Beer' }, event: null, sponsor: null, status: 'active', next: null, uses: 12,
    };
    const preview = {
        status: 'scheduled', applies_now: false, next: [{ from: '2026-12-04T18:00:00+02:00', to: '2026-12-04T20:00:00+02:00' }],
        items: [{ id: 100, name: 'Primus', active: true, base_price: 1500, price: 1312, sponsor_share: 0, warning: null }],
        conflicts: [{ rule: { id: 1, name: 'Happy hour' }, items: ['Primus'], items_count: 1, overlap_from: '2026-12-04T18:00:00+02:00', overlap_to: '2026-12-04T19:00:00+02:00', winner: 'other', reason: 'item_beats_category' }],
    };
    const responses = {
        '/price-rules': { data: [rule, { ...rule, id: 2, name: 'Old deal', status: 'disabled', active: false, uses: 0 }] },
        '/price-rules/targets': { categories: [{ id: 10, name: 'Beer', active: true, items_count: 1, menu: { name: 'Drinks' } }], items: [{ id: 100, category_id: 10, name: 'Primus', base_price: 1500, active: true }] },
        '/events': { data: [] },
        '/sponsors': { data: [{ id: 7, name: 'Brewery', contact: null, active: true }] },
        '/reports/sponsors': {
            from: '2026-12-04', to: '2026-12-04', total_absorbed: 900, units: 2,
            rules: [{ rule_id: 1, rule: 'Match beer', event: 'Match night', sponsor: 'Brewery', units: 2, sales: 2100, absorbed: 900,
                lines: [{ rule_id: 1, rule: 'Match beer', event: 'Match night', sponsor: 'Brewery', item: 'Primus', units: 2, orders: 1, base_price: 1500, unit_price: 1050, sales: 2100, absorbed: 900 }] }],
            corrections: [{ kind: 'sponsor_not_receivable', business_date: '2026-12-04', summary: 'x', details: { legacy_sponsor_total: 1500, lines: 1 } }],
        },
    };
    const api = {
        get: vi.fn(async (url) => structuredClone(responses[url.split('?')[0]] ?? { rule, preview, history: [] })),
        post: vi.fn(async (url) => (url === '/price-rules/preview' ? structuredClone(preview) : { id: 9 })),
        patch: vi.fn(async () => ({ ...rule, active: false })),
        put: vi.fn(),
        delete: vi.fn(),
    };
    return { api };
});
vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));

const { default: PricingView } = await import('../../resources/js/views/PricingView.vue');
const { default: SponsorReportView } = await import('../../resources/js/views/SponsorReportView.vue');
const { default: ConfirmHost } = await import('../../resources/js/components/ui/ConfirmHost.vue');
const settle = async () => { for (let i = 0; i < 6; i += 1) await flush(); };
const inDialog = (text) => [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.includes(text));

beforeEach(() => vi.clearAllMocks());

describe('PricingView', () => {
    it('lists rules with their status, effect and use, and filters them', async () => {
        const wrapper = mountAs(PricingView, ['prices.manage', 'events.manage', 'sponsors.manage']);
        await settle();
        expect(wrapper.text()).toContain('Happy hour');
        expect(wrapper.text()).toContain('Category: Beer');
        expect(wrapper.text()).toContain('Mon–Fri · 17:00–19:00');
        expect(wrapper.text()).toContain('−20 %');
        expect(wrapper.text()).toContain('Used on 12 lines');

        await wrapper.findAll('button').find((b) => b.text().startsWith('Off')).trigger('click');
        expect(wrapper.text()).toContain('Old deal');
        expect(wrapper.text()).not.toContain('Used on 12 lines');
        wrapper.unmount();
    });

    it('builds a rule step by step, previews it on the server and warns before saving over a winning rule', async () => {
        const wrapper = mountAs(PricingView, ['prices.manage']);
        await settle();
        const host = mountAs(ConfirmHost, ['prices.manage']);
        await wrapper.findAll('button').find((b) => b.text().includes('New price rule')).trigger('click');
        await settle();

        const set = (selector, value) => { const el = document.querySelector(selector); el.value = value; el.dispatchEvent(new Event('input')); };
        set('#rname', 'Primus deal');
        [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.trim().startsWith('Primus')).click();
        set('#rpercent', '12.5');
        await new Promise((r) => setTimeout(r, 400));
        await settle();

        expect(api.post).toHaveBeenCalledWith('/price-rules/preview', expect.objectContaining({ item_id: 100, type: 'percent', value: 1250, days: 127 }));
        expect(document.body.textContent).toContain('1 item affected');
        expect(document.body.textContent).toContain('1,312 RWF');
        expect(document.body.textContent).toContain('"Happy hour" wins');
        expect(document.body.textContent).toContain('item rules beat category rules');

        inDialog('Save rule').click();
        await settle();
        expect(document.body.textContent).toContain('Another rule wins for some items');
        expect(api.post).not.toHaveBeenCalledWith('/price-rules', expect.anything());
        inDialog('Save anyway').click();
        await settle();
        expect(api.post).toHaveBeenCalledWith('/price-rules', expect.objectContaining({ name: 'Primus deal', item_id: 100, category_id: null, value: 1250, event_id: null }));
        wrapper.unmount();
        host.unmount();
    });

    it('asks before switching a rule off and sends the version it saw', async () => {
        const wrapper = mountAs(PricingView, ['prices.manage']);
        await settle();
        const host = mountAs(ConfirmHost, ['prices.manage']);
        await wrapper.find('[aria-label="Switch off"]').trigger('click');
        await settle();
        expect(document.body.textContent).toContain('Orders already taken keep the price they were given.');
        inDialog('Switch off').click();
        await settle();
        expect(api.patch).toHaveBeenCalledWith('/price-rules/1', { version: 3, active: false });
        wrapper.unmount();
        host.unmount();
    });

    it('shows only the tabs the user may manage', async () => {
        const wrapper = mountAs(PricingView, ['sponsors.manage']);
        await settle();
        expect(wrapper.text()).toContain('Brewery');
        expect(wrapper.find('[role=tablist]').exists()).toBe(false);
        expect(api.get).not.toHaveBeenCalledWith('/price-rules');
        wrapper.unmount();
    });
});

describe('SponsorReportView (promotions)', () => {
    it('shows what promotions cost the venue, sponsors as attribution, and documented corrections', async () => {
        const wrapper = mountAs(SponsorReportView, ['reports.sponsors'], { locale: 'fr' });
        await settle();
        expect(wrapper.text()).toContain('Brewery');
        expect(wrapper.text()).toMatch(/900\s?RWF/);
        expect(wrapper.text()).toContain('Match beer');
        expect(wrapper.text()).toContain('Match night');
        expect(wrapper.text()).toContain("Absorbé par l'établissement");
        expect(wrapper.text()).toContain('Présenté avec Brewery');
        expect(wrapper.text()).toContain("n'a jamais été due");
        expect(wrapper.text()).not.toContain('Total dû');
        wrapper.unmount();
    });
});
