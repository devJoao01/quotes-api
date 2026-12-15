import { randomUUID } from 'node:crypto';
import { test as base, expect } from './clients.js';
import { testDatabase } from '../support/database.js';

export const test = base.extend({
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
