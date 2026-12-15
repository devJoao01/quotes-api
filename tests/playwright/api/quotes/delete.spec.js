import { test, expect } from '../../fixtures/quotes.js';

test.describe('DELETE /api/v1/quotes/{quote}', { tag: ['@api', '@quotes'] }, () => {
    test('exclui o rascunho e confirma sua ausência sem excluir o cliente', async ({ request, quoteClient }) => {
        const creation = await request.post('/api/v1/quotes', {
            data: {
                client_id: quoteClient.id, service_address: 'Local de teste', description: 'Serviço de teste',
                total_cents: 1000, items: [{ description: 'Item do rascunho' }],
            },
        });
        expect(creation.status()).toBe(201);
        const quote = (await creation.json()).data;
        const url = `/api/v1/quotes/${quote.id}`;
        const deletion = await request.delete(url);
        expect(deletion.status()).toBe(200);
        expect(await deletion.json()).toEqual({ message: 'Orçamento excluído com sucesso.' });
        const read = await request.get(url);
        expect(read.status()).toBe(404);
        const repeated = await request.delete(url);
        expect(repeated.status()).toBe(404);
        const listing = await request.get('/api/v1/quotes', { params: { query: quote.number } });
        expect(listing.status()).toBe(200);
        expect((await listing.json()).meta.total).toBe(0);
        const client = await request.get(`/api/v1/clients/${quoteClient.id}`);
        expect(client.status()).toBe(200);
        expect((await client.json()).data).toEqual(quoteClient);
    });
});

test.describe('Exclusão de orçamento sem autenticação', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('nega a exclusão e mantém o orçamento', async ({ request, authenticatedRequest, quoteClient }) => {
        const creation = await authenticatedRequest.post('/api/v1/quotes', {
            data: { client_id: quoteClient.id, service_address: 'Local', description: 'Serviço', total_cents: 0 },
        });
        expect(creation.status()).toBe(201);
        const quote = (await creation.json()).data;
        const url = `/api/v1/quotes/${quote.id}`;
        const denial = await request.delete(url);
        expect(denial.status()).toBe(401);
        const read = await authenticatedRequest.get(url);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(quote);
    });
});
