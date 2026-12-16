import { randomUUID } from 'node:crypto';
import { test as base, expect } from './clients.js';
import { testDatabase } from '../support/database.js';

export const test = base.extend({
    allowQuoteDecision: [false, { option: true }],

    approvalQuote: async ({ authenticatedRequest, quoteClient, baseURL, allowQuoteDecision }, use) => {
        const creation = await authenticatedRequest.post('/api/v1/quotes', {
            data: {
                client_id: quoteClient.id, service_address: 'Local do serviço',
                description: 'Orçamento para envio', total_cents: 150000,
                items: [{ description: 'Preparação' }, { description: 'Execução' }],
            },
        });
        expect(creation.status()).toBe(201);
        const quote = (await creation.json()).data;
        const version = quote.versions[0];
        const identity = Object.freeze({
            id: quote.id, created_at: quote.created_at,
            version_id: version.id, version_created_at: version.created_at,
        });

        try {
            await use(quote);
        } finally {
            testDatabase('cleanup-approval-quote', {
                client: {
                    id: quoteClient.id, name: quoteClient.name,
                    document: quoteClient.document, created_at: quoteClient.created_at,
                },
                quote: identity,
                allowDecision: allowQuoteDecision,
            }, baseURL);
        }
    },

    quoteClient: async ({ clients, baseURL }, use) => {
        // Verify the CLI database target before creating records over HTTP.
        testDatabase('inventory', {}, baseURL);
        const client = await clients.create({ name: `E2E Quote ${randomUUID()}` });
        const identity = Object.freeze({
            id: client.id,
            name: client.name,
            document: client.document,
            created_at: client.created_at,
        });

        try {
            await use(client);
        } finally {
            testDatabase('cleanup-quotes', { client: identity }, baseURL);
        }
    },
});

export { expect };
