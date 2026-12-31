import { test, expect } from '../../fixtures/quotes.js';
import { testDatabase } from '../../support/database.js';
import { execFileSync } from 'node:child_process';

test.describe('Link assinado de orçamento', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('envia, permite consulta sem login e bloqueia adulteração e mudanças posteriores', async ({ request, authenticatedRequest, approvalQuote, quoteClient, baseURL }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const send = await authenticatedRequest.post(`${path}/send`);
        expect(send.status()).toBe(200);
        const sent = await send.json();
        expect(sent.data.whatsapp_queued).toBe(false);
        const link = new URL(sent.data.approval_url);
        expect(link.searchParams.has('signature')).toBe(true);
        expect(link.searchParams.get('version')).toBe(String(approvalQuote.versions[0].id));
        expect(Number(link.searchParams.get('expires'))).toBeGreaterThan(Date.now() / 1000);
        expect(Date.parse(sent.data.expires_at)).toBeGreaterThan(Date.now());

        await test.step('validar o PDF público e bloquear alterações no link', async () => {
            const pdfLink = new URL(sent.data.pdf_url);
            expect(pdfLink.searchParams.get('version')).toBe(String(approvalQuote.versions[0].id));
            expect(pdfLink.searchParams.get('expires')).toBe(link.searchParams.get('expires'));
            expect(pdfLink.searchParams.has('signature')).toBe(true);
            const pdf = await request.get(pdfLink.toString());
            expect(pdf.status()).toBe(200);
            expect(pdf.headers()['content-type']).toBe('application/pdf');
            expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');

            const unsigned = new URL(pdfLink);
            unsigned.searchParams.delete('signature');
            expect((await request.get(unsigned.toString())).status()).toBe(403);
            const altered = new URL(pdfLink);
            altered.searchParams.set('version', String(approvalQuote.versions[0].id + 1));
            expect((await request.get(altered.toString())).status()).toBe(403);
            const expiryChanged = new URL(pdfLink);
            expiryChanged.searchParams.set('expires', '1');
            expect((await request.get(expiryChanged.toString())).status()).toBe(403);
        });

        const read = await request.get(link.toString());
        expect(read.status()).toBe(200);
        const version = (await read.json()).data;
        expect(version).toMatchObject({
            id: approvalQuote.versions[0].id, status: 'sent',
            client_snapshot: approvalQuote.versions[0].client_snapshot,
            items: approvalQuote.versions[0].items,
        });
        expect(version).not.toHaveProperty('approval_token_hash');
        expect(version).not.toHaveProperty('versions');

        const unsigned = new URL(link);
        unsigned.searchParams.delete('signature');
        expect((await request.get(unsigned.toString())).status()).toBe(403);
        const altered = new URL(link);
        altered.searchParams.set('version', String(approvalQuote.versions[0].id + 1));
        expect((await request.get(altered.toString())).status()).toBe(403);
        const expiryChanged = new URL(link);
        expiryChanged.searchParams.set('expires', '1');
        expect((await request.get(expiryChanged.toString())).status()).toBe(403);

        expect((await authenticatedRequest.post(`${path}/send`)).status()).toBe(422);
        expect((await authenticatedRequest.patch(path, { data: { total_cents: 1 } })).status()).toBe(422);
        expect((await authenticatedRequest.delete(path)).status()).toBe(422);
        const unchanged = await request.get(link.toString());
        expect(unchanged.status()).toBe(200);
        expect((await unchanged.json()).data).toEqual(version);
        const quote = await authenticatedRequest.get(path);
        expect(quote.status()).toBe(200);
        expect((await quote.json()).data.approved_version_id).toBeNull();

        const identity = {
            client: { id: quoteClient.id, name: quoteClient.name, document: quoteClient.document, created_at: quoteClient.created_at },
            quote: { id: approvalQuote.id, created_at: approvalQuote.created_at,
                version_id: approvalQuote.versions[0].id, version_created_at: approvalQuote.versions[0].created_at },
        };
        const state = action => testDatabase('pdf-state', { ...identity, action }, baseURL);

        await test.step('expirar um link verdadeiro sem adulterar sua assinatura', async () => {
            const short = state('short-link').url;
            expect((await request.get(short)).status()).toBe(200);
            await expect.poll(async () => {
                const response = await request.get(short);
                const status = response.status();
                await response.dispose();
                return status;
            }, { timeout: 10000, intervals: [500, 1000] }).toBe(403);
        });

        await test.step('preservar a versão publicada e revogar o link após cancelamento', async () => {
            try {
                state('newer-draft');
                const pdf = await request.get(sent.data.pdf_url);
                expect(pdf.status()).toBe(200);
                const text = execFileSync('pdftotext', ['-', '-'], { input: await pdf.body(), encoding: 'utf8' });
                expect(text).toContain(approvalQuote.versions[0].description);
                expect(text).toContain('Versão 1');
                expect(text).not.toContain(`E2E PDF ${quoteClient.name}`);
                state('cancel');
                expect((await request.get(sent.data.pdf_url)).status()).toBe(404);
            } finally {
                expect(state('restore').restored).toBe(true);
            }
        });
    });

    test.describe('PDF por HTTPS externo', () => {
        test.skip(!process.env.PLAYWRIGHT_PUBLIC_BASE_URL, 'Defina PLAYWRIGHT_PUBLIC_BASE_URL para disponibilizar o túnel HTTPS externo (ngrok).');

        test('abre o PDF pelo HTTPS real do ngrok sem login e rejeita assinatura em origem forjada', async ({ request, authenticatedRequest, approvalQuote, quoteClient, baseURL }) => {
            const path = `/api/v1/quotes/${approvalQuote.id}`;
            const send = await authenticatedRequest.post(`${path}/send`, { data: { send_whatsapp: false } });
            expect(send.status()).toBe(200);
            const sent = await send.json();
            expect(sent.data.whatsapp_queued).toBe(false);
            const identity = {
                client: { id: quoteClient.id, name: quoteClient.name, document: quoteClient.document, created_at: quoteClient.created_at },
                quote: { id: approvalQuote.id, created_at: approvalQuote.created_at,
                    version_id: approvalQuote.versions[0].id, version_created_at: approvalQuote.versions[0].created_at },
            };

            await test.step('abrir o PDF pelo HTTPS real do ngrok sem login', async () => {
                const { url } = testDatabase('pdf-state', {
                    ...identity, action: 'public-link', origin: process.env.PLAYWRIGHT_PUBLIC_BASE_URL,
                }, baseURL);
                const response = await request.get(url, { maxRedirects: 0 });
                expect(response.status()).toBe(200);
                expect(response.headers()['content-type']).toBe('application/pdf');
                expect((await response.body()).subarray(0, 5).toString()).toBe('%PDF-');
                const forgedLocal = new URL(url);
                const localOrigin = new URL(baseURL);
                forgedLocal.protocol = localOrigin.protocol;
                forgedLocal.host = localOrigin.host;
                expect((await request.get(forgedLocal.toString(), {
                    headers: { 'X-Forwarded-Proto': 'https' },
                })).status()).toBe(403);
                expect((await request.get(sent.data.pdf_url, {
                    headers: { 'X-Forwarded-Proto': 'https' },
                })).status()).toBe(200);
            });
        });
    });

    test('sem autenticação não gera link nem muda o rascunho', async ({ request, authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        expect((await request.post(`${path}/send`)).status()).toBe(401);
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(approvalQuote);
    });

    test('permite optar pelo envio manual sem autorização de WhatsApp', async ({ authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const response = await authenticatedRequest.post(`${path}/send`, {
            data: { send_whatsapp: false, whatsapp_opt_in: false },
        });

        expect(response.status()).toBe(200);
        expect((await response.json()).data).toMatchObject({
            approval_url: expect.any(String), pdf_url: expect.any(String), whatsapp_queued: false,
        });
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        expect((await read.json()).data.versions[0]).toMatchObject({
            id: approvalQuote.versions[0].id, status: 'sent',
            client_snapshot: approvalQuote.versions[0].client_snapshot,
            total_cents: approvalQuote.versions[0].total_cents,
        });
    });

    test('exige autorização de contato e preserva o rascunho', async ({ authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const response = await authenticatedRequest.post(`${path}/send`, {
            data: { send_whatsapp: true },
        });

        expect(response.status()).toBe(422);
        const body = await response.json();
        expect(body.errors.whatsapp_opt_in).toEqual(expect.arrayContaining([expect.any(String)]));
        expect(body).not.toHaveProperty('data.approval_url');
        expect(body).not.toHaveProperty('data.pdf_url');
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(approvalQuote);
    });

    test('bloqueia o envio pelo endereço local, preserva o rascunho e permite envio manual posterior', async ({ authenticatedRequest, approvalQuote, baseURL }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const prerequisites = testDatabase('whatsapp-send-prerequisites', {}, baseURL);
        expect(typeof prerequisites.enabled).toBe('boolean');
        expect(typeof prerequisites.pdf_template_configured).toBe('boolean');
        expect(new URL(baseURL).protocol).toBe('http:');

        const prerequisiteError = () => {
            if (!prerequisites.enabled) {
                return 'O envio de orçamentos por WhatsApp ainda não está habilitado.';
            }

            if (!prerequisites.pdf_template_configured) {
                return 'Configure um modelo aprovado do WhatsApp com nome do cliente, número do orçamento e links de aprovação e PDF antes de enviar.';
            }

            return 'Configure um endereço HTTPS público antes de enviar o link pelo WhatsApp.';
        };
        const expectedError = prerequisiteError();

        await test.step('rejeitar o disparo sem publicar o orçamento', async () => {
            const response = await authenticatedRequest.post(`${path}/send`, {
                data: { send_whatsapp: true, whatsapp_opt_in: true },
            });
            expect(response.status()).toBe(422);
            const body = await response.json();
            expect(body.errors.send_whatsapp).toEqual([expectedError]);
            expect(body).not.toHaveProperty('data.approval_url');
            expect(body).not.toHaveProperty('data.pdf_url');
            expect(body).not.toHaveProperty('data.whatsapp_queued');
            const read = await authenticatedRequest.get(path);
            expect(read.status()).toBe(200);
            expect((await read.json()).data).toEqual(approvalQuote);
        });

        await test.step('gerar o link manualmente após a tentativa bloqueada', async () => {
            const response = await authenticatedRequest.post(`${path}/send`, {
                data: { send_whatsapp: false },
            });
            expect(response.status()).toBe(200);
            expect((await response.json()).data).toMatchObject({
                approval_url: expect.any(String), pdf_url: expect.any(String), whatsapp_queued: false,
            });
            const read = await authenticatedRequest.get(path);
            expect(read.status()).toBe(200);
            expect((await read.json()).data.versions[0].status).toBe('sent');
        });
    });
});
