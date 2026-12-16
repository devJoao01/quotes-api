import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { testDatabase } from '../../support/database.js';

const scenarios = [
    { name: 'aceitação pela Meta', value: 'accepted', event: 'accepted', requests: 1, error: null },
    { name: 'falha retornada pela Meta', value: 'provider_failure', event: 'failed', requests: 1, error: 'App\\Integrations\\WhatsApp\\Exceptions\\WhatsAppSendException' },
    { name: 'integração desativada', value: 'disabled', event: 'failed', requests: 0, error: 'LogicException' },
    { name: 'link expirado', value: 'expired', event: 'failed', requests: 0, error: 'LogicException' },
];

for (const scenario of scenarios) {
    test(`logs do job: ${scenario.name}, sem dados sensíveis`, { tag: ['@api', '@quotes', '@integration', '@logs'] }, async ({ baseURL }, testInfo) => {
        const runId = randomUUID();
        const result = testDatabase('whatsapp-logs', { runId, scenario: scenario.value }, baseURL);
        const context = { quote_version_id: 123, quote_number: `QUO-LOGS-${runId}` };

        expect(result.http_requests).toBe(scenario.requests);
        expect(result.error_type).toBe(scenario.error);
        expect(result.records).toHaveLength(2);
        expect(result.records[0]).toMatchObject({
            event: 'quotes.whatsapp.processing', level: 'INFO', context,
        });
        expect(result.records[1]).toMatchObject({
            event: `quotes.whatsapp.${scenario.event}`, level: scenario.error ? 'ERROR' : 'INFO',
        });
        expect(result.records[1].context).toEqual(scenario.error
            ? { ...context, error_type: scenario.error }
            : { ...context, provider_message_id: `fake-message-${runId}` });
        for (const record of result.records) {
            expect(Number.isNaN(Date.parse(record.timestamp))).toBe(false);
        }

        const serialized = JSON.stringify(result.records);
        for (const sensitive of ['fake-private-token-', 'fake-private-signature-', 'fake-private-pdf-signature-', '5541999991234', 'Private test client', 'https://example.test/approval', 'https://example.test/shared-pdf']) {
            expect(serialized).not.toContain(sensitive);
        }
        await testInfo.attach('isolated-whatsapp-logs', {
            body: JSON.stringify(result, null, 2), contentType: 'application/json',
        });
    });
}
