import { test, expect } from '../../fixtures/quotes.js';

test.use({ auth: false, allowQuoteDecision: true });

test('cliente e orçamento: edita rascunho, gera PDF, envia link e recebe aprovação', { tag: ['@api', '@quotes', '@e2e'] }, async ({ request, authenticatedRequest, quoteClient, approvalQuote }) => {
    const path = `/api/v1/quotes/${approvalQuote.id}`;
    const changes = {
        description: 'Serviço revisado antes do envio', total_cents: 200000,
        items: [{ description: 'Preparação da superfície' }, { description: 'Execução e acabamento' }],
    };

    await test.step('editar e consultar o rascunho criado pela fixture', async () => {
        const update = await authenticatedRequest.patch(path, { data: changes });
        expect(update.status()).toBe(200);
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        const version = (await read.json()).data.versions[0];
        expect(version).toMatchObject({
            id: approvalQuote.versions[0].id, status: 'draft',
            description: changes.description, total_cents: changes.total_cents,
        });
        expect(version.items.map(item => ({ description: item.description }))).toEqual(changes.items);
        const listing = await authenticatedRequest.get(`/api/v1/clients/${quoteClient.id}/quotes`);
        expect(listing.status()).toBe(200);
        expect((await listing.json()).data).toEqual(expect.arrayContaining([
            expect.objectContaining({ id: approvalQuote.id }),
        ]));
    });

    await test.step('baixar o PDF do orçamento', async () => {
        const pdf = await authenticatedRequest.get(`${path}/pdf`);
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()['content-type']).toBe('application/pdf');
        expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
    });

    let link;
    let pdfLink;
    await test.step('enviar manualmente e consultar sem login', async () => {
        const send = await authenticatedRequest.post(`${path}/send`, { data: { send_whatsapp: false } });
        expect(send.status()).toBe(200);
        const data = (await send.json()).data;
        expect(data.whatsapp_queued).toBe(false);
        link = data.approval_url;
        pdfLink = data.pdf_url;
        const publicRead = await request.get(link);
        expect(publicRead.status()).toBe(200);
        expect((await publicRead.json()).data).toMatchObject({
            status: 'sent', description: changes.description, total_cents: changes.total_cents,
        });
    });

    await test.step('abrir o PDF assinado sem login antes da aprovação', async () => {
        const pdf = await request.get(pdfLink);
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()['content-type']).toBe('application/pdf');
        expect(pdf.headers()['content-disposition']).toContain('inline');
        expect(pdf.headers()['cache-control']).toContain('no-store');
        expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
    });

    await test.step('aprovar e conferir o vínculo no orçamento', async () => {
        const decision = await request.post(link, { data: { decision: 'approved', feedback: 'Pode iniciar.' } });
        expect(decision.status()).toBe(200);
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        const quote = (await read.json()).data;
        expect(quote.approved_version_id).toBe(approvalQuote.versions[0].id);
        expect(quote.versions[0]).toMatchObject({
            status: 'approved', client_feedback: 'Pode iniciar.', approved_at: expect.any(String),
            total_cents: changes.total_cents,
        });
        expect((await authenticatedRequest.patch(path, { data: { total_cents: 1 } })).status()).toBe(422);
        expect((await authenticatedRequest.delete(path)).status()).toBe(422);
        const unchanged = await authenticatedRequest.get(path);
        expect(unchanged.status()).toBe(200);
        expect((await unchanged.json()).data).toEqual(quote);
    });

    await test.step('continuar abrindo o PDF da versão enviada após aprovar', async () => {
        const pdf = await request.get(pdfLink);
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()['content-type']).toBe('application/pdf');
        expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
    });
});
