import { execFileSync } from 'node:child_process';
import { test, expect } from '../../fixtures/materials.js';

test.use({ allowQuoteSharing: true, allowQuoteDecision: true });

test('compartilha os dois PDFs sem login e aprova somente o serviço, sem enviar WhatsApp', {
    tag: ['@api', '@materials', '@sharing'],
}, async ({ playwright, baseURL, ownedRequest: professional, ownedQuote }) => {
    test.setTimeout(90_000);
    const { quote, path, create } = ownedQuote;
    const material = await create({ data: { name: 'Pincel compartilhado', quantity: '2.50' } });
    const anonymous = await playwright.request.newContext({
        baseURL, extraHTTPHeaders: { Accept: 'application/json' }, storageState: { cookies: [], origins: [] },
        httpCredentials: undefined, maxRedirects: 0,
    });
    try {
        let links;
        await test.step('gerar os três links com a mesma versão e validade, sem disparar mensagens', async () => {
            const response = await professional.post(`/api/v1/quotes/${quote.id}/send`, {
                data: { send_whatsapp: false, include_materials: true },
            });
            expect(response.status()).toBe(200);
            links = (await response.json()).data;
            expect(links.whatsapp_queued).toBe(false);
            for (const field of ['approval_url', 'pdf_url', 'materials_pdf_url']) {
                const url = new URL(links[field]);
                expect(url.searchParams.get('version')).toBe(String(quote.versions[0].id));
                expect(Number(url.searchParams.get('expires'))).toBe(Date.parse(links.expires_at) / 1000);
            }
        });

        await test.step('o cliente consulta os PDFs públicos, mas não acessa o CRUD privado', async () => {
            expect((await anonymous.get(path)).status()).toBe(401);
            expect((await anonymous.get(`${path}/pdf`)).status()).toBe(401);
            const service = await anonymous.get(links.pdf_url);
            expect(service.status()).toBe(200);
            expect(service.headers()['content-type']).toBe('application/pdf');
            const materials = await anonymous.get(links.materials_pdf_url);
            expect(materials.status()).toBe(200);
            expect(materials.headers()['content-type']).toBe('application/pdf');
            expect(materials.headers()['cache-control']).toContain('no-store');
            const text = execFileSync('pdftotext', ['-', '-'], { input: await materials.body(), encoding: 'utf8' });
            expect(text).toContain('Pincel compartilhado');
            expect(text).toContain('2,50');
            expect(text).toContain(quote.number);
            expect((await anonymous.get(links.approval_url)).status()).toBe(200);
            const stored = await professional.get(`/api/v1/quotes/${quote.id}`);
            expect(stored.status()).toBe(200);
            expect((await stored.json()).data.approved_version_id).toBeNull();
        });

        await test.step('links sem assinatura ou modificados não abrem o PDF de materiais', async () => {
            const unsigned = new URL(links.materials_pdf_url);
            unsigned.searchParams.delete('signature');
            expect((await anonymous.get(unsigned.toString())).status()).toBe(403);
            const changed = new URL(links.materials_pdf_url);
            changed.searchParams.set('version', String(quote.versions[0].id + 1));
            expect((await anonymous.get(changed.toString())).status()).toBe(403);
        });

        await test.step('aprovar o serviço mantém a lista consultável, sem decisão própria', async () => {
            expect((await anonymous.post(links.materials_pdf_url, { data: { decision: 'approved' } })).status()).toBe(405);
            const approval = await anonymous.post(links.approval_url, { data: { decision: 'approved' } });
            expect(approval.status()).toBe(200);
            expect((await approval.json()).data.status).toBe('approved');
            expect((await anonymous.get(links.materials_pdf_url)).status()).toBe(200);
            expect((await anonymous.get(links.pdf_url)).status()).toBe(200);
            const read = await professional.get(`${path}/${material.id}`);
            expect(read.status()).toBe(200);
            expect((await read.json()).data).toEqual(material);
        });

        await test.step('remover a lista revoga seu PDF sem revogar o documento do serviço', async () => {
            expect((await professional.delete(`${path}/${material.id}`)).status()).toBe(200);
            expect((await anonymous.get(links.materials_pdf_url)).status()).toBe(404);
            expect((await anonymous.get(links.pdf_url)).status()).toBe(200);
        });
    } finally {
        await anonymous.dispose();
    }
});

test('permite compartilhar somente o serviço e manter a lista privada', {
    tag: ['@api', '@materials', '@sharing'],
}, async ({ ownedRequest: professional, ownedQuote }) => {
    const { quote, path, create } = ownedQuote;
    const material = await create({ data: { name: 'Material não compartilhado', quantity: '1.00' } });
    const response = await professional.post(`/api/v1/quotes/${quote.id}/send`, {
        data: { send_whatsapp: false, include_materials: false },
    });
    expect(response.status()).toBe(200);
    const links = (await response.json()).data;
    expect(links.whatsapp_queued).toBe(false);
    expect(links.materials_pdf_url).toBeNull();
    const stored = await professional.get(`${path}/${material.id}`);
    expect(stored.status()).toBe(200);
    expect((await stored.json()).data).toEqual(material);
});
