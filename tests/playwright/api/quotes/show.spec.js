import { test, expect } from '../../fixtures/quotes.js';

test.describe('GET /api/v1/quotes/{quote}', { tag: ['@api', '@quotes'] }, () => {
    test('cria, busca e consulta o orçamento com snapshot e itens sem alterar os dados', async ({ request, quoteClient }) => {
        const payload = {
            client_id: quoteClient.id,
            service_address: 'Rua de Teste, 123, Curitiba - PR',
            description: 'Preparação e pintura das paredes.',
            total_cents: 150000,
            payment_terms: 'Entrada de 50% e saldo na conclusão.',
            items: [{ description: 'Preparar paredes' }, { description: 'Aplicar acabamento' }],
        };
        const creation = await request.post('/api/v1/quotes', { data: payload });
        expect(creation.status()).toBe(201);
        const created = (await creation.json()).data;

        const listing = await request.get('/api/v1/quotes', { params: { query: created.number } });
        expect(listing.status()).toBe(200);
        const listed = await listing.json();
        expect(listed.meta.total).toBe(1);
        expect(listed.data[0].id).toBe(created.id);
        expect(listed.data[0]).not.toHaveProperty('versions');

        const response = await request.get(`/api/v1/quotes/${listed.data[0].id}`);
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body.message).toBe('Orçamento consultado com sucesso.');
        expect(body.data).toEqual(created);
        expect(body.data.versions).toHaveLength(1);
        expect(body.data.versions[0]).toMatchObject({
            description: payload.description,
            service_address: payload.service_address,
            total_cents: payload.total_cents,
            payment_terms: payload.payment_terms,
            client_snapshot: {
                name: quoteClient.name, document: quoteClient.document, email: quoteClient.email,
                phone: quoteClient.phone, address: quoteClient.address,
            },
        });
        expect(body.data.versions[0].items.map(({ description, position }) => ({ description, position })))
            .toEqual(payload.items.map((item, position) => ({ ...item, position })));
        expect(body.data.versions[0]).not.toHaveProperty('approval_token_hash');

        const repeated = await request.get(`/api/v1/quotes/000${created.id}`);
        expect(repeated.status()).toBe(200);
        expect((await repeated.json()).data).toEqual(created);
        const client = await request.get(`/api/v1/clients/${quoteClient.id}`);
        expect(client.status()).toBe(200);
        expect((await client.json()).data).toEqual(quoteClient);
    });

    test('rejeita ID acima do limite bigint com 404 traduzido, sem erro interno', async ({ request, quoteClient }) => {
        const creation = await request.post('/api/v1/quotes', {
            data: { client_id: quoteClient.id, service_address: 'Local de teste', description: 'Serviço de teste', total_cents: 0 },
        });
        expect(creation.status()).toBe(201);
        const quote = (await creation.json()).data;
        // The negative path reuses this run's ID but exceeds the bigint range.
        const response = await request.get(`/api/v1/quotes/${quote.id}${'9'.repeat(30)}`);
        expect(response.status()).toBe(404);
        expect(await response.json()).toEqual({ message: 'Orçamento não encontrado.' });
    });
});

test.describe('Consulta individual de orçamento sem autenticação', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('não expõe os detalhes do orçamento', async ({ request, authenticatedRequest, quoteClient }) => {
        const creation = await authenticatedRequest.post('/api/v1/quotes', {
            data: { client_id: quoteClient.id, service_address: 'Local de teste', description: 'Serviço de teste', total_cents: 0 },
        });
        expect(creation.status()).toBe(201);
        const quote = (await creation.json()).data;
        const response = await request.get(`/api/v1/quotes/${quote.id}`);
        expect(response.status()).toBe(401);
        expect(await response.json()).not.toHaveProperty('data');
    });
});
