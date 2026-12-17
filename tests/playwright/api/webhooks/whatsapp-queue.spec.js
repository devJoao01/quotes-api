import { randomUUID } from 'node:crypto';
import { test as base, expect } from '@playwright/test';
import { makeClientData } from '../../fixtures/clients.js';
import { testDatabase } from '../../support/database.js';

const test = base.extend({
    ownedUser: async ({ baseURL }, use) => {
        const password = randomUUID() + randomUUID();
        const identity = testDatabase('provision-user', { runId: randomUUID(), password }, baseURL);

        try {
            await use({ id: identity.id, email: `playwright-${identity.runId}@example.test`, password });
        } finally {
            testDatabase('cleanup-user', {
                id: identity.id, runId: identity.runId, created_at: identity.created_at,
            }, baseURL);
        }
    },
});

test.use({ extraHTTPHeaders: { Accept: 'application/json' } });

test('serviço de orçamento enfileira no Redis e o worker real registra falha sem chamar a Meta', {
    tag: ['@api', '@quotes', '@integration', '@queue', '@whatsapp'],
}, async ({ playwright, request, baseURL, ownedUser }) => {
    const preflight = testDatabase('whatsapp-queue', { queueOperation: 'preflight' }, baseURL);
    expect(preflight.connection).toBe('redis');

    test.skip(!preflight.enabled, 'O envio WhatsApp está desabilitado na configuração local.');
    test.skip(!preflight.template_configured, 'Configure o template no ambiente local para exercitar o serviço real.');
    test.skip(preflight.pending_jobs !== 0, 'A fila whatsapp já contém mensagens; não serão processados jobs preexistentes.');
    test.skip(preflight.worker_running, 'Já existe um worker ativo; não será iniciada uma corrida com mensagens reais.');

    const management = await playwright.request.newContext({ baseURL: 'http://localhost:4040' });
    let publicOrigin;

    try {
        const tunnelsResponse = await management.get('/api/tunnels');
        test.skip(!tunnelsResponse.ok(), 'O endpoint local do ngrok não está disponível.');
        const tunnels = await tunnelsResponse.json();
        const publicURL = tunnels.tunnels?.find(tunnel => tunnel.proto === 'https')?.public_url;
        if (typeof publicURL !== 'string') {
            test.skip(true, 'O ngrok não tem um túnel HTTPS ativo.');
        }

        const tunnel = new URL(publicURL);
        test.skip(tunnel.protocol !== 'https:' || !tunnel.hostname.endsWith('.ngrok-free.dev'),
            'O teste exige o endpoint HTTPS ngrok-free.dev configurado para este ambiente local.');
        publicOrigin = tunnel.origin;
    } finally {
        await management.dispose();
    }

    const login = await request.post('/api/v1/auth/login', {
        data: { email: ownedUser.email, password: ownedUser.password },
    });
    expect(login.status()).toBe(200);
    const token = (await login.json()).token;
    expect(typeof token).toBe('string');
    const headers = { Authorization: `Bearer ${token}` };
    const runId = randomUUID();
    const clientPayload = { ...makeClientData(), name: `E2E Quote ${runId}` };
    let client;
    let quote;
    let dispatchAttempted = false;

    try {
        const clientResponse = await request.post('/api/v1/clients', { data: clientPayload, headers });
        expect(clientResponse.status()).toBe(201);
        client = (await clientResponse.json()).data;

        const quoteResponse = await request.post('/api/v1/quotes', {
            data: {
                client_id: client.id,
                service_address: 'Local de teste do orçamento',
                description: 'Teste do processamento real pela fila Redis.',
                total_cents: 150000,
                items: [{ description: 'Serviço de teste' }],
            },
            headers,
        });
        expect(quoteResponse.status()).toBe(201);
        quote = (await quoteResponse.json()).data;

        dispatchAttempted = true;
        const dispatch = testDatabase('whatsapp-queue', {
            queueOperation: 'dispatch',
            quoteId: quote.id,
            quoteVersionId: quote.versions[0].id,
            origin: publicOrigin,
        }, baseURL);
        expect(dispatch).toEqual({ whatsapp_queued: true, quote_number: quote.number });

        await expect.poll(() => testDatabase('whatsapp-queue', {
            queueOperation: 'state', quoteNumber: quote.number,
        }, baseURL)).toMatchObject({
            pending_jobs: 1,
            ready_jobs: 1,
            delayed_jobs: 0,
            reserved_jobs: 0,
            queued_job_class: 'App\\Modules\\Quotes\\Jobs\\SendQuoteWhatsApp',
            encrypted_payload: true,
        });

        const processing = testDatabase('whatsapp-queue', {
            queueOperation: 'process',
            quoteVersionId: quote.versions[0].id,
            quoteNumber: quote.number,
        }, baseURL);
        expect(processing).toEqual({
            processed: true,
            failed_job_recorded: true,
            failed_callback_logged: true,
            error_type: 'LogicException',
            queue_empty: true,
        });
    } finally {
        try {
            if (dispatchAttempted && quote) {
                testDatabase('whatsapp-queue', {
                    queueOperation: 'cleanup', quoteNumber: quote.number,
                }, baseURL);
            }
        } finally {
            if (quote) {
                testDatabase('cleanup-approval-quote', {
                    client: {
                        id: client.id, name: client.name, document: client.document, created_at: client.created_at,
                    },
                    quote: {
                        id: quote.id, created_at: quote.created_at,
                        version_id: quote.versions[0].id, version_created_at: quote.versions[0].created_at,
                    },
                }, baseURL);
            }
            if (client) {
                expect((await request.delete(`/api/v1/clients/${client.id}`, { headers })).status()).toBe(200);
            }
            await request.post('/api/v1/auth/logout', { headers });
        }
    }
});
