import { test, expect } from '../../fixtures/quotes.js';

test.describe('Resposta pública ao orçamento', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false, allowQuoteDecision: true });

    for (const decision of ['approved', 'rejected']) {
        test(`registra ${decision} sem login e impede alterar a resposta`, async ({ request, authenticatedRequest, approvalQuote }) => {
            const path = `/api/v1/quotes/${approvalQuote.id}`;
            const send = await authenticatedRequest.post(`${path}/send`);
            expect(send.status()).toBe(200);
            const { approval_url: link, pdf_url: pdfLink } = (await send.json()).data;

            await test.step('consultar e responder pelo mesmo link assinado', async () => {
                expect((await request.get(link)).status()).toBe(200);
                const response = await request.post(link, {
                    data: { decision, feedback: 'Resposta do cliente pelo link.' },
                });
                expect(response.status()).toBe(200);
                const version = (await response.json()).data;
                expect(version).toMatchObject({
                    id: approvalQuote.versions[0].id, status: decision,
                    client_feedback: 'Resposta do cliente pelo link.',
                    total_cents: approvalQuote.versions[0].total_cents,
                    client_snapshot: approvalQuote.versions[0].client_snapshot,
                });
                expect(version.approved_at).toEqual(decision === 'approved' ? expect.any(String) : null);
            });

            await test.step('bloquear uma segunda decisão sem sobrescrever os dados', async () => {
                const read = await authenticatedRequest.get(path);
                expect(read.status()).toBe(200);
                const stored = (await read.json()).data;
                expect(stored.approved_version_id).toBe(decision === 'approved' ? approvalQuote.versions[0].id : null);
                expect((await request.post(link, {
                    data: { decision: decision === 'approved' ? 'rejected' : 'approved', feedback: 'Não sobrescrever' },
                })).status()).toBe(422);
                expect((await request.get(link)).status()).toBe(404);
                const unchanged = await authenticatedRequest.get(path);
                expect(unchanged.status()).toBe(200);
                expect((await unchanged.json()).data).toEqual(stored);
            });

            await test.step('preservar acesso ao PDF após a decisão sem permitir alterações', async () => {
                const pdf = await request.get(pdfLink);
                expect(pdf.status()).toBe(200);
                expect(pdf.headers()['content-type']).toBe('application/pdf');
                expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
                const read = await authenticatedRequest.get(path);
                expect(read.status()).toBe(200);
                expect((await read.json()).data.versions[0].status).toBe(decision);
            });
        });
    }

    test('decisões concorrentes têm um único vencedor e estado consistente', async ({ request, authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const send = await authenticatedRequest.post(`${path}/send`);
        expect(send.status()).toBe(200);
        const link = (await send.json()).data.approval_url;
        const decisions = ['approved', 'rejected'];
        const responses = await Promise.all(decisions.map(decision => request.post(link, {
            data: { decision, feedback: `Resposta ${decision}` },
        })));

        expect(responses.map(response => response.status()).sort()).toEqual([200, 422]);
        const winner = responses.findIndex(response => response.status() === 200);
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        const quote = (await read.json()).data;
        expect(quote.versions[0]).toMatchObject({
            status: decisions[winner], client_feedback: `Resposta ${decisions[winner]}`,
        });
        expect(quote.approved_version_id).toBe(winner === 0 ? approvalQuote.versions[0].id : null);
        expect(quote.versions[0].approved_at).toEqual(winner === 0 ? expect.any(String) : null);
    });
});
