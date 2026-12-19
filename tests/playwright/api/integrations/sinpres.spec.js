import { randomUUID } from 'node:crypto';
import { test as base, expect } from '@playwright/test';
import { testDatabase } from '../../support/database.js';

const test = base.extend({
    ownedUser: async ({ baseURL }, use) => {
        const password = randomUUID() + randomUUID();
        const identity = testDatabase('provision-user', { runId: randomUUID(), password }, baseURL);

        try {
            await use({ headers: { Authorization: `Bearer ${identity.token}` } });
        } finally {
            testDatabase('cleanup-user', {
                id: identity.id, runId: identity.runId, created_at: identity.created_at,
            }, baseURL);
        }
    },
});

test.use({
    extraHTTPHeaders: { Accept: 'application/json' },
    storageState: { cookies: [], origins: [] },
    httpCredentials: undefined,
});

test.beforeEach(async ({ baseURL }) => {
    const target = new URL(baseURL);
    expect(['localhost', '127.0.0.1', '[::1]']).toContain(target.hostname);
    expect(target.href).toBe(`${target.origin}/`);
});

function expectSuggestion(suggestion) {
    expect(Object.keys(suggestion).sort()).toEqual(['code', 'image_url', 'name', 'unit']);
    expect(Number.isInteger(suggestion.code)).toBe(true);
    expect(suggestion.name).toEqual(expect.any(String));
    expect(suggestion.name.trim().length).toBeGreaterThan(0);
    expect(suggestion.unit).toEqual(expect.any(String));
    expect(suggestion.unit.trim().length).toBeGreaterThan(0);
    if (suggestion.image_url !== null) {
        expect(suggestion.image_url).toEqual(expect.any(String));
    }
}

function expectSearch(body, page) {
    expect(body.message).toEqual(expect.any(String));
    expect(Array.isArray(body.data)).toBe(true);
    expect(body.data.length).toBeGreaterThan(0);
    expect(body.data.length).toBeLessThanOrEqual(2);
    body.data.forEach(expectSuggestion);
    expect(body.meta).toMatchObject({ page, per_page: 2 });
    expect(Number.isInteger(body.meta.total)).toBe(true);
    expect(body.meta.total).toBeGreaterThanOrEqual((page - 1) * 2 + body.data.length);
    expect(body.meta.total_pages).toBe(Math.ceil(body.meta.total / 2));
    expect(body.meta.has_next_page).toBe(page < body.meta.total_pages);
}

test('consultas SINPRES exigem autenticação', {
    tag: ['@api', '@integration', '@sinpres', '@auth'],
}, async ({ request }) => {
    for (const path of [
        '/api/v1/materials/suggestions?query=cimento&per_page=2&page=1',
        '/api/v1/materials/suggestions/1',
        '/api/v1/materials/units',
    ]) {
        expect((await request.get(path)).status()).toBe(401);
    }
});

test.describe('consulta SINPRES real pela API local', () => {
    test.skip(process.env.PLAYWRIGHT_REAL_SINPRES !== 'true',
        'Integração externa desativada. Defina PLAYWRIGHT_REAL_SINPRES=true para consultar o SINPRES real.');

    test('consulta unidades, sugestões paginadas, detalhe e filtro por unidade sem expor preços', {
        tag: ['@api', '@integration', '@sinpres', '@e2e'],
    }, async ({ request, ownedUser }) => {
        test.setTimeout(180_000);
        const { headers } = ownedUser;

        const unitsResponse = await request.get('/api/v1/materials/units', { headers });
        expect(unitsResponse.status()).toBe(200);
        const units = await unitsResponse.json();
        expect(units.message).toEqual(expect.any(String));
        expect(Array.isArray(units.data)).toBe(true);
        expect(units.data).toEqual(expect.arrayContaining(['KG', 'UN']));
        for (const unit of units.data) {
            expect(unit).toEqual(expect.any(String));
        }

        const searchResponse = await request.get('/api/v1/materials/suggestions', {
            headers, params: { query: 'cimento', per_page: 2, page: 1 },
        });
        expect(searchResponse.status()).toBe(200);
        const search = await searchResponse.json();
        expectSearch(search, 1);

        const selected = search.data[0];
        const detailResponse = await request.get(`/api/v1/materials/suggestions/${selected.code}`, { headers });
        expect(detailResponse.status()).toBe(200);
        const detail = await detailResponse.json();
        expect(detail.message).toEqual(expect.any(String));
        expectSuggestion(detail.data);
        expect(detail.data.code).toBe(selected.code);
        expect(detail.data.unit).toBe(selected.unit);

        const filteredResponse = await request.get('/api/v1/materials/suggestions', {
            headers, params: { query: 'cimento', unit: 'KG', per_page: 2, page: 1 },
        });
        expect(filteredResponse.status()).toBe(200);
        const filtered = await filteredResponse.json();
        expectSearch(filtered, 1);
        for (const suggestion of filtered.data) {
            expect(suggestion.unit).toBe('KG');
        }

        if (search.meta.has_next_page) {
            const nextResponse = await request.get('/api/v1/materials/suggestions', {
                headers, params: { query: 'cimento', per_page: 2, page: 2 },
            });
            expect(nextResponse.status()).toBe(200);
            expectSearch(await nextResponse.json(), 2);
        }
    });
});
