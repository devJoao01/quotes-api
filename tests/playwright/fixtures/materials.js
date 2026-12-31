import { randomUUID } from 'node:crypto';
import { test as base, expect } from '@playwright/test';
import { makeClientData } from './clients.js';
import { testDatabase } from '../support/database.js';

async function cleanupOwnedQuote({ ownedRequest, baseURL, client, quote, quoteIdentity, allowQuoteSharing, allowQuoteDecision }) {
    if (allowQuoteSharing) {
        expect(testDatabase('cleanup-approval-quote', {
            client: { id: client.id, name: client.name, document: client.document, created_at: client.created_at },
            quote: quoteIdentity, allowDecision: allowQuoteDecision,
        }, baseURL).deleted).toBe(true);
        return;
    }

    expect((await ownedRequest.delete(`/api/v1/quotes/${quote.id}`)).status()).toBe(200);
}

export const test = base.extend({
    allowQuoteSharing: [false, { option: true }],
    allowQuoteDecision: [false, { option: true }],

    ownedRequest: async ({ playwright, baseURL }, use) => {
        const identity = testDatabase('provision-user', { runId: randomUUID(), password: randomUUID() + randomUUID() }, baseURL);
        let request;
        try {
            request = await playwright.request.newContext({
                baseURL, extraHTTPHeaders: { Accept: 'application/json', Authorization: `Bearer ${identity.token}` },
                storageState: { cookies: [], origins: [] }, httpCredentials: undefined, maxRedirects: 0,
            });
            await use(request);
        } finally {
            try {
                await request?.dispose();
            } finally {
                testDatabase('cleanup-user', { id: identity.id, runId: identity.runId, created_at: identity.created_at }, baseURL);
            }
        }
    },

    ownedQuote: async ({ ownedRequest, baseURL, allowQuoteSharing, allowQuoteDecision }, use) => {
        let client;
        let quote;
        let quoteIdentity;
        const materialIds = new Set();
        try {
            const clientResponse = await ownedRequest.post('/api/v1/clients', { data: {
                ...makeClientData(), name: `E2E Quote ${randomUUID()}`,
            } });
            expect(clientResponse.status()).toBe(201);
            client = (await clientResponse.json()).data;
            const quoteResponse = await ownedRequest.post('/api/v1/quotes', {
                data: { client_id: client.id, service_address: 'Local do teste de materiais', description: 'Serviço de teste', total_cents: 0 },
            });
            expect(quoteResponse.status()).toBe(201);
            quote = (await quoteResponse.json()).data;
            quoteIdentity = Object.freeze({
                id: quote.id, created_at: quote.created_at,
                version_id: quote.versions[0].id, version_created_at: quote.versions[0].created_at,
            });
            const path = `/api/v1/quotes/${quote.id}/materials`;
            const create = async options => {
                const response = await ownedRequest.post(path, options);
                expect(response.status()).toBe(201);
                const body = await response.json();
                materialIds.add(body.data.id);
                return body.data;
            };
            await use({ client, quote, path, create });
        } finally {
            if (quote) {
                for (const id of materialIds) {
                    const response = await ownedRequest.delete(`/api/v1/quotes/${quote.id}/materials/${id}`);
                    expect([200, 404], 'Limpar somente material criado nesta execução').toContain(response.status());
                }
                await cleanupOwnedQuote({ ownedRequest, baseURL, client, quote, quoteIdentity, allowQuoteSharing, allowQuoteDecision });
                expect((await ownedRequest.get(`/api/v1/quotes/${quote.id}`)).status()).toBe(404);
            }
            if (client) {
                expect((await ownedRequest.delete(`/api/v1/clients/${client.id}`)).status()).toBe(200);
                expect((await ownedRequest.get(`/api/v1/clients/${client.id}`)).status()).toBe(404);
            }
        }
    },
});

test.use({ extraHTTPHeaders: { Accept: 'application/json' }, storageState: { cookies: [], origins: [] }, httpCredentials: undefined });

export { expect };
