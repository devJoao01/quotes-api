import { test, expect } from '../../fixtures/quotes.js';

function payload(client) {
    return {
        client_id: client.id,
        service_address: 'Rua das Flores, 123, Curitiba - PR',
        description: 'Preparação e pintura das paredes.',
        total_cents: 150000,
    };
}

async function create(request, data) {
    const response = await request.post('/api/v1/quotes', { data, maxRedirects: 0 });
    expect(response.status()).toBe(201);
    const body = await response.json();
    expect(body.message).toBe('Orçamento cadastrado com sucesso.');
    return body.data;
}

async function expectListing(request, client, quotes) {
    const response = await request.get(`/api/v1/clients/${client.id}/quotes`);
    expect(response.status()).toBe(200);
    const body = await response.json();
    expect(body.meta.total).toBe(quotes.length);
    expect(body.data).toHaveLength(quotes.length);
    const summaries = quotes.map(({ id, client_id, number, work_status, completed_at, created_at, updated_at }) => (
        { id, client_id, number, work_status, completed_at, created_at, updated_at }
    ));
    expect(body.data).toEqual(expect.arrayContaining(summaries));
}

test.describe('POST /api/v1/quotes', { tag: ['@api', '@quotes'] }, () => {
    test('cria orçamento com snapshot e itens ordenados e persiste o resumo', async ({ request, quoteClient }) => {
        const data = {
            ...payload(quoteClient),
            payment_terms: 'Entrada de 50% e saldo na conclusão.',
            items: [{ description: 'Preparar as paredes' }, { description: 'Aplicar acabamento' }],
        };
        const quote = await create(request, data);
        expect(quote).toMatchObject({
            id: expect.any(Number), client_id: quoteClient.id,
            work_status: 'open', approved_version_id: null, completed_at: null,
        });
        expect(quote.number).toMatch(/^QUO-[0-9A-HJKMNP-TV-Z]{26}$/);
        expect(quote.versions).toHaveLength(1);
        const version = quote.versions[0];
        expect(version).toMatchObject({
            quote_id: quote.id, version_number: 1, status: 'draft',
            service_address: data.service_address, description: data.description,
            total_cents: data.total_cents, payment_terms: data.payment_terms,
        });
        const { name, document, email, phone, address } = quoteClient;
        expect(version.client_snapshot).toEqual({ name, document, email, phone, address });
        expect(version.items).toEqual(data.items.map((item, position) => ({
            id: expect.any(Number), ...item, position,
        })));
        expect(version).not.toHaveProperty('approval_token_hash');
        await expectListing(request, quoteClient, [quote]);
        const clientResponse = await request.get(`/api/v1/clients/${quoteClient.id}`);
        expect(clientResponse.status()).toBe(200);
        expect((await clientResponse.json()).data).toEqual(quoteClient);
    });

    test('cria rascunhos mínimos sem itens e com números independentes', async ({ request, quoteClient }) => {
        const quotes = [];
        for (let index = 0; index < 2; index++) {
            const quote = await create(request, { ...payload(quoteClient), total_cents: 0 });
            expect(quote).toMatchObject({
                client_id: quoteClient.id, work_status: 'open', approved_version_id: null, completed_at: null,
            });
            expect(quote.number).toMatch(/^QUO-[0-9A-HJKMNP-TV-Z]{26}$/);
            expect(quote.versions).toHaveLength(1);
            expect(quote.versions[0]).toMatchObject({
                version_number: 1, status: 'draft', total_cents: 0, payment_terms: null, items: [],
            });
            quotes.push(quote);
        }
        expect(quotes[1].id).not.toBe(quotes[0].id);
        expect(quotes[1].number).not.toBe(quotes[0].number);
        await expectListing(request, quoteClient, quotes);
    });

    test('rejeita centavos negativos sem persistir orçamento', async ({ request, quoteClient }) => {
        const response = await request.post('/api/v1/quotes', {
            data: { ...payload(quoteClient), total_cents: -1 }, maxRedirects: 0,
        });
        expect(response.status()).toBe(422);
        const body = await response.json();
        expect(body.errors.total_cents).toEqual([expect.any(String)]);
        expect(body).not.toHaveProperty('data');
        await expectListing(request, quoteClient, []);
    });

    test('ignora campos internos enviados no payload', async ({ request, quoteClient }) => {
        const data = {
            ...payload(quoteClient),
            number: 'FORGED', work_status: 'completed', approved_version_id: 1,
            completed_at: '2000-01-01T00:00:00+00:00',
            version_number: 99, status: 'approved', client_snapshot: { name: 'FORGED' },
            approval_token_hash: 'FORGED', created_at: '2000-01-01T00:00:00+00:00',
        };
        const quote = await create(request, data);
        expect(quote.number).toMatch(/^QUO-[0-9A-HJKMNP-TV-Z]{26}$/);
        expect(quote).toMatchObject({ work_status: 'open', approved_version_id: null, completed_at: null });
        expect(quote.created_at).not.toMatch(/^2000-/);
        expect(quote.versions).toHaveLength(1);
        expect(quote.versions[0]).toMatchObject({
            version_number: 1, status: 'draft', client_snapshot: { name: quoteClient.name },
        });
        expect(quote.versions[0].created_at).not.toMatch(/^2000-/);
        expect(quote.versions[0]).not.toHaveProperty('approval_token_hash');
        await expectListing(request, quoteClient, [quote]);
    });

    test('impede excluir cliente com orçamento e preserva o resumo', async ({ request, quoteClient }) => {
        const quote = await create(request, payload(quoteClient));
        const deletion = await request.delete(`/api/v1/clients/${quoteClient.id}`, { maxRedirects: 0 });
        expect(deletion.status()).toBe(422);
        const body = await deletion.json();
        expect(body.message).toBe('Não é possível excluir um cliente com orçamentos vinculados.');
        expect(body.errors.client).toEqual([body.message]);
        await expectListing(request, quoteClient, [quote]);
        const clientResponse = await request.get(`/api/v1/clients/${quoteClient.id}`);
        expect(clientResponse.status()).toBe(200);
        expect((await clientResponse.json()).data).toEqual(quoteClient);
    });
});

test.describe('Orçamentos sem autenticação', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('bloqueia cadastro e consulta sem token e não cria orçamento', async ({ request, authenticatedRequest, quoteClient }) => {
        const creation = await request.post('/api/v1/quotes', { data: payload(quoteClient), maxRedirects: 0 });
        expect(creation.status()).toBe(401);
        expect(await creation.json()).not.toHaveProperty('data');

        const listing = await request.get(`/api/v1/clients/${quoteClient.id}/quotes`);
        expect(listing.status()).toBe(401);
        expect(await listing.json()).not.toHaveProperty('data');
        await expectListing(authenticatedRequest, quoteClient, []);
    });
});
