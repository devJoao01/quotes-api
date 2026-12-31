import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { makeClientData } from '../../fixtures/clients.js';
import { testDatabase } from '../../support/database.js';

test('profissionais acessam somente seus clientes, orçamentos e materiais', {
    tag: ['@api', '@clients', '@ownership'],
}, async ({ playwright, baseURL }) => {
    const identities = [];
    const contexts = [];
    let client;
    let quote;
    let material;

    try {
        for (let index = 0; index < 2; index++) {
            const identity = testDatabase('provision-user', {
                runId: randomUUID(), password: randomUUID() + randomUUID(),
            }, baseURL);
            identities.push(identity);
            contexts.push(await playwright.request.newContext({
                baseURL, extraHTTPHeaders: { Accept: 'application/json', Authorization: `Bearer ${identity.token}` },
                storageState: { cookies: [], origins: [] }, maxRedirects: 0,
            }));
        }
        const [owner, other] = contexts;
        const marker = `João teste ${randomUUID()}`;
        const creation = await owner.post('/api/v1/clients', {
            data: { ...makeClientData(), name: marker, user_id: identities[1].id },
        });
        expect(creation.status()).toBe(201);
        client = (await creation.json()).data;
        expect((await owner.get(`/api/v1/clients/${client.id}`)).status()).toBe(200);

        const listing = await other.get('/api/v1/clients', { params: { query: marker } });
        expect(listing.status()).toBe(200);
        expect((await listing.json()).meta.total).toBe(0);
        expect((await other.get(`/api/v1/clients/${client.id}`)).status()).toBe(404);
        expect((await other.patch(`/api/v1/clients/${client.id}`, { data: { name: 'Alteração proibida' } })).status()).toBe(404);
        expect((await other.delete(`/api/v1/clients/${client.id}`)).status()).toBe(404);

        const quoteResponse = await owner.post('/api/v1/quotes', { data: {
            client_id: client.id, service_address: 'Rua de teste, 123', description: marker, total_cents: 0,
        } });
        expect(quoteResponse.status()).toBe(201);
        quote = (await quoteResponse.json()).data;
        const materialResponse = await owner.post(`/api/v1/quotes/${quote.id}/materials`, {
            data: { name: 'Pincel', quantity: 2 },
        });
        expect(materialResponse.status()).toBe(201);
        material = (await materialResponse.json()).data;

        for (const path of [
            `/api/v1/clients/${client.id}/quotes`,
            `/api/v1/quotes/${quote.id}`,
            `/api/v1/quotes/${quote.id}/pdf`,
            `/api/v1/quotes/${quote.id}/materials`,
            `/api/v1/quotes/${quote.id}/materials/${material.id}`,
            `/api/v1/quotes/${quote.id}/materials/pdf`,
        ]) {
            expect((await other.get(path)).status(), path).toBe(404);
        }
        expect((await owner.get(`/api/v1/clients/${client.id}`)).status()).toBe(200);
    } finally {
        try {
            const owner = contexts[0];
            if (material) {
                expect((await owner.delete(`/api/v1/quotes/${quote.id}/materials/${material.id}`)).status()).toBe(200);
            }
            if (quote) {
                expect((await owner.delete(`/api/v1/quotes/${quote.id}`)).status()).toBe(200);
            }
            if (client) {
                expect((await owner.delete(`/api/v1/clients/${client.id}`)).status()).toBe(200);
            }
        } finally {
            for (const context of contexts) {
                await context.dispose();
            }
            for (const identity of identities) {
                testDatabase('cleanup-user', {
                    id: identity.id, runId: identity.runId, created_at: identity.created_at,
                }, baseURL);
            }
        }
    }
});
