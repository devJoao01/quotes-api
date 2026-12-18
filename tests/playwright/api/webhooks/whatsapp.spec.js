import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { testDatabase } from '../../support/database.js';

test('webhook WhatsApp: verifica handshake e processa callbacks assinados no formato da Meta', {
    tag: ['@api', '@integration', '@webhook'],
}, async ({ request, baseURL }) => {
    const runId = randomUUID();
    const configuration = testDatabase('whatsapp-webhook', { webhookOperation: 'configuration' }, baseURL);
    const challenge = `playwright-challenge-${runId}`;
    const handshake = await request.get('/api/v1/webhooks/whatsapp', {
        params: {
            'hub.mode': 'subscribe',
            'hub.verify_token': configuration.verification_token,
            'hub.challenge': challenge,
        },
    });
    expect(handshake.status()).toBe(200);
    expect(handshake.headers()['content-type']).toContain('text/plain');
    expect(await handshake.text()).toBe(challenge);

    const rejectedHandshake = await request.get('/api/v1/webhooks/whatsapp', {
        params: {
            'hub.mode': 'subscribe',
            'hub.verify_token': `${configuration.verification_token}-wrong`,
            'hub.challenge': challenge,
        },
    });
    expect(rejectedHandshake.status()).toBe(403);

    const timestamp = String(Math.floor(Date.now() / 1000));
    const statuses = ['sent', 'delivered', 'read', 'failed'];
    const statusEvents = statuses.map(status => ({
        id: `wamid.e2e.${runId}.${status}`,
        status,
        timestamp,
        recipient_id: '10000000000',
        ...(status === 'read' ? {
            pricing: { billable: true, pricing_model: 'PMP', category: 'utility', type: 'regular' },
        } : {}),
        ...(status === 'failed' ? { errors: [{ code: 131047, title: 'Re-engagement message' }] } : {}),
    }));
    const privateMarker = `PRIVATE_WEBHOOK_PAYLOAD_${runId}`;
    const payload = {
        object: 'whatsapp_business_account',
        entry: [
            {
                id: `e2e-account-${runId}`,
                changes: [{
                    field: 'messages',
                    value: {
                        messaging_product: 'whatsapp',
                        metadata: { display_phone_number: '15550000000', phone_number_id: configuration.phone_number_id },
                        messages: [{ from: '10000000000', id: `wamid.incoming.${runId}`, timestamp, type: 'text', text: { body: privateMarker } }],
                        statuses: statusEvents,
                    },
                }],
            },
            {
                id: `unrelated-account-${runId}`,
                changes: [{
                    field: 'messages',
                    value: {
                        messaging_product: 'whatsapp',
                        metadata: { display_phone_number: '15550000001', phone_number_id: 'unrelated-phone-number-id' },
                        statuses: [{ ...statusEvents[0], id: `wamid.e2e.${runId}.ignored` }],
                    },
                }],
            },
        ],
    };
    const rawBody = JSON.stringify(payload);
    const { signature } = testDatabase('whatsapp-webhook', { webhookOperation: 'signature', rawBody }, baseURL);

    const tamperedBody = await request.post('/api/v1/webhooks/whatsapp', {
        data: `${rawBody} `,
        headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': signature },
    });
    expect(tamperedBody.status()).toBe(403);

    const logsBeforeValidSignature = testDatabase('whatsapp-webhook', {
        webhookOperation: 'logs', runId,
    }, baseURL);
    expect(logsBeforeValidSignature.records).toEqual([]);

    const accepted = await request.post('/api/v1/webhooks/whatsapp', {
        data: rawBody,
        headers: { 'Content-Type': 'application/json', 'X-Hub-Signature-256': signature },
    });
    expect(accepted.status()).toBe(200);
    expect(await accepted.json()).toEqual({ received: true });

    const expectedRecords = statusEvents.map(event => ({
        provider_message_id: event.id,
        status: event.status,
        provider_timestamp: timestamp,
        level: event.status === 'failed' ? 'WARNING' : 'INFO',
        ...(event.status === 'failed' ? { error_codes: [131047] } : {}),
    }));
    await expect.poll(() => testDatabase('whatsapp-webhook', { webhookOperation: 'logs', runId }, baseURL), {
        timeout: 15_000,
        intervals: [250, 500, 1000],
    }).toMatchObject({ records: expectedRecords, payload_marker_logged: false, pricing_logged: false });
});
