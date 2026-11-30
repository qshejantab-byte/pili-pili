import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import en from '../../resources/js/i18n/en';
import fr from '../../resources/js/i18n/fr';
import { i18n } from '../../resources/js/i18n';

function keys(obj, prefix = '') {
    return Object.entries(obj).flatMap(([k, v]) => (v && typeof v === 'object' ? keys(v, `${prefix}${k}.`) : [`${prefix}${k}`]));
}

// The server's permission catalogue is the source of truth.
const catalog = readFileSync(resolve(process.cwd(), 'app/Support/PermissionCatalog.php'), 'utf8');
const serverPermissions = [...new Set([...catalog.matchAll(/'([a-z_]+\.[a-z_]+)'/g)].map((m) => m[1]))];

describe('translations', () => {
    it('English and French have exactly the same keys', () => {
        expect(keys(fr).sort()).toEqual(keys(en).sort());
    });

    it('has no empty strings', () => {
        const values = (obj) => Object.values(obj).flatMap((v) => (v && typeof v === 'object' ? values(v) : [v]));
        for (const messages of [en, fr]) {
            values(messages).forEach((value) => expect(String(value).trim()).not.toBe(''));
        }
    });

    it.each(['en', 'fr'])('gives every server permission a readable label in %s', (locale) => {
        expect(serverPermissions.length).toBeGreaterThan(40);
        i18n.global.locale.value = locale;
        serverPermissions.forEach((key) => {
            const label = i18n.global.t(`perm.${key}`);
            expect(label, key).not.toBe(`perm.${key}`);
            expect(label).not.toContain('perm.');
        });
    });
});
