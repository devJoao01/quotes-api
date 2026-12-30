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

test.describe('envio real de WhatsApp', () => {
    test.skip(process.env.PLAYWRIGHT_REAL_WHATSAPP_SEND !== 'true',
        'Envio externo desativado. Defina PLAYWRIGHT_REAL_WHATSAPP_SEND=true para autorizar uma mensagem real.');

test('envia o orçamento pelo Redis à Meta com template aprovado e confirma a entrega real', {
    tag: ['@api', '@quotes', '@integration', '@queue', '@whatsapp', '@real-send'],
}, async ({ playwright, request, baseURL, ownedUser }) => {
    test.setTimeout(240_000);

    const recipient = process.env.PLAYWRIGHT_WHATSAPP_TEST_RECIPIENT?.trim() ?? '';
    expect(recipient, 'Configure o número internacional autorizado para o teste').toMatch(/^55\d{10,11}$/);
    expect(recipient.endsWith('1708'), 'O teste está restrito ao número confirmado terminado em 1708').toBe(true);

    const preflight = testDatabase('whatsapp-queue', { queueOperation: 'preflight' }, baseURL);
    expect(preflight.connection).toBe('redis');
    expect(preflight.enabled).toBe(true);
    expect(preflight.template).toBe('orcamento_disponivel_pdf');
    const includeMaterials = process.env.PLAYWRIGHT_INCLUDE_MATERIALS === 'true';
    if (includeMaterials) {
        expect(preflight.materials_template).toBe('orcamento_disponivel_pdf');
    }
    expect(preflight.pending_jobs, 'Não vou tocar em mensagens preexistentes na fila').toBe(0);
    expect(preflight.worker_running, 'Não vou disputar a fila com outro worker').toBe(false);

    const management = await playwright.request.newContext({ baseURL: 'http://localhost:4040' });
    let publicOrigin;
    try {
        const response = await management.get('/api/tunnels');
        expect(response.ok(), 'O painel local do ngrok deve estar disponível').toBe(true);
        const tunnels = await response.json();
        const publicURL = tunnels.tunnels?.find(tunnel => tunnel.proto === 'https')?.public_url;
        expect(typeof publicURL).toBe('string');
        const tunnel = new URL(publicURL);
        expect(tunnel.protocol).toBe('https:');
        expect(tunnel.hostname).toMatch(/\.ngrok-free\.dev$/);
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
    const publicRequest = await playwright.request.newContext({
        baseURL: publicOrigin,
        extraHTTPHeaders: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
            'ngrok-skip-browser-warning': '1',
        },
        maxRedirects: 0,
    });

    const runId = randomUUID();
    const clientPayload = {
        ...makeClientData(),
        name: `E2E Quote ${runId}`,
        phone: recipient.slice(2),
    };
    let client;
    let quote;
    let messageAccepted = false;
    let messageDispatchStarted = false;
    let messageAcceptanceKnown = false;
    let statusRecord;
    const materials = [];

    try {
        const clientResponse = await request.post('/api/v1/clients', { data: clientPayload, headers });
        expect(clientResponse.status()).toBe(201);
        client = (await clientResponse.json()).data;

        const quoteResponse = await request.post('/api/v1/quotes', {
            data: {
                client_id: client.id,
                service_address: 'Endereço do teste de envio real',
                description: `Orçamento de teste de integração WhatsApp ${runId}`,
                total_cents: 150000,
                payment_terms: 'Condições informadas no teste de integração.',
                items: [{ description: 'Serviço de teste de integração' }],
            },
            headers,
        });
        expect(quoteResponse.status()).toBe(201);
        quote = (await quoteResponse.json()).data;

        if (includeMaterials) {
            for (const data of [{ name: 'Pincel para pintura', quantity: '2.00' }, { name: 'Tinta branca', quantity: '1.00' }]) {
                const response = await request.post(`/api/v1/quotes/${quote.id}/materials`, { data, headers });
                expect(response.status()).toBe(201);
                materials.push((await response.json()).data);
            }
        }

        const sendResponse = await publicRequest.post(`/api/v1/quotes/${quote.id}/send`, {
            data: { send_whatsapp: true, whatsapp_opt_in: true, include_materials: includeMaterials },
        });
        expect(sendResponse.status(), 'A API pública deve enfileirar o envio').toBe(200);
        const send = (await sendResponse.json()).data;
        expect(send.whatsapp_queued).toBe(true);
        for (const field of ['approval_url', 'pdf_url', ...(includeMaterials ? ['materials_pdf_url'] : [])]) {
            const url = new URL(send[field]);
            expect(url.origin, `${field} deve usar o domínio público ativo do ngrok`).toBe(publicOrigin);
            expect(url.protocol).toBe('https:');
            expect(url.searchParams.has('signature')).toBe(true);
        }

        const pdf = await publicRequest.get(send.pdf_url);
        expect(pdf.status(), 'O PDF deve estar acessível pelo endereço público').toBe(200);
        expect(pdf.headers()['content-type']).toContain('application/pdf');
        expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');

        const approval = await publicRequest.get(send.approval_url);
        expect(approval.status()).toBe(200);
        expect((await approval.json()).data.quote_id).toBe(quote.id);
        if (includeMaterials) {
            const materialsPdf = await publicRequest.get(send.materials_pdf_url);
            expect(materialsPdf.status()).toBe(200);
            expect(materialsPdf.headers()['content-type']).toContain('application/pdf');
            expect((await materialsPdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
        }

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

        messageDispatchStarted = true;
        const processing = testDatabase('whatsapp-queue', {
            queueOperation: 'process',
            realSend: true,
            includeMaterials,
            recipient,
            origin: publicOrigin,
            quoteVersionId: quote.versions[0].id,
            quoteNumber: quote.number,
        }, baseURL);
        messageAccepted = processing.accepted === true;
        messageAcceptanceKnown = processing.accepted === true;
        expect(processing.processed).toBe(true);
        expect(processing.queue_empty).toBe(true);
        expect(processing.accepted).toBe(true);
        expect(processing.provider_message_id).toMatch(/^wamid\./);

        await expect.poll(() => {
            const { records } = testDatabase('whatsapp-webhook', {
                webhookOperation: 'logs',
                providerMessageId: processing.provider_message_id,
            }, baseURL);
            const messageEvents = records.filter(record => record.provider_message_id === processing.provider_message_id);
            const statusPriority = { sent: 0, delivered: 1, read: 2, failed: 3 };
            statusRecord = messageEvents.reduce((latest, event) => {
                if (!latest) return event;

                const timestampDifference = Number(event.provider_timestamp) - Number(latest.provider_timestamp);
                return timestampDifference > 0
                    || (timestampDifference === 0 && (statusPriority[event.status] ?? -1) > (statusPriority[latest.status] ?? -1))
                    ? event
                    : latest;
            }, undefined);
            return statusRecord?.status ?? null;
        }, {
            message: `Aguardar status terminal do webhook para ${processing.provider_message_id}`,
            timeout: 180_000,
            intervals: [1000, 2000, 5000],
        }).toMatch(/^(delivered|read|failed)$/);
        expect(['delivered', 'read'], `A Meta reportou falha de entrega; códigos: ${(statusRecord.error_codes ?? []).join(', ')}`)
            .toContain(statusRecord.status);
    } finally {
        // A lost worker response makes acceptance unknowable; preserve the quote and client for investigation.
        const preserveQuote = (messageAccepted && statusRecord?.status !== 'failed')
            || (messageDispatchStarted && !messageAcceptanceKnown);

        try {
            if (quote) {
                testDatabase('whatsapp-queue', { queueOperation: 'cleanup', quoteNumber: quote.number }, baseURL);
            }
        } finally {
            try {
                if (quote && !preserveQuote) {
                    for (const material of materials) {
                        expect((await request.delete(`/api/v1/quotes/${quote.id}/materials/${material.id}`, { headers })).status()).toBe(200);
                    }
                    testDatabase('cleanup-approval-quote', {
                        client: { id: client.id, name: client.name, document: client.document, created_at: client.created_at },
                        quote: {
                            id: quote.id, created_at: quote.created_at,
                            version_id: quote.versions[0].id, version_created_at: quote.versions[0].created_at,
                        },
                    }, baseURL);
                }
            } finally {
                try {
                    if (client && !preserveQuote) {
                        expect((await request.delete(`/api/v1/clients/${client.id}`, { headers })).status()).toBe(200);
                    }
                } finally {
                    try {
                        await request.post('/api/v1/auth/logout', { headers });
                    } finally {
                        await publicRequest.dispose();
                    }
                }
            }
        }
    }
});
});
