import { randomUUID } from 'node:crypto';
import { test, expect } from '../../fixtures/quotes.js';

test.describe('GET /api/v1/quotes', { tag: ['@api', '@quotes'] }, () => {
    test('busca somente pelo número parcial sem diferenciar maiúsculas e preserva o cliente pai', async ({ request, quoteClient, clients }) => {
        const quotes = [];
        for (let index = 0; index < 2; index++) {
            const creation = await request.post('/api/v1/quotes', {
                data: {
                    client_id: quoteClient.id,
                    service_address: 'Rua das Flores, 123, Curitiba - PR',
                    description: 'Preparação e pintura das paredes.',
                    total_cents: 150000,
                },
                maxRedirects: 0,
            });
            expect(creation.status()).toBe(201);
            const created = await creation.json();
            expect(created.message).toBe('Orçamento cadastrado com sucesso.');
            quotes.push(created.data);
        }

        for (const quote of quotes) {
            // Keep the random suffix to isolate this run from existing quotes.
            const query = quote.number.slice(1).toLowerCase();
            const response = await request.get('/api/v1/quotes', { params: { query, per_page: 1 } });
            expect(response.status()).toBe(200);
            const body = await response.json();
            const { versions, ...summary } = quote;
            expect(versions).toHaveLength(1);
            expect(body.message).toBe('Orçamentos consultados com sucesso.');
            expect(body.data).toEqual([summary]);
            expect(body.data[0]).not.toHaveProperty('versions');
            expect(body.meta).toMatchObject({ total: 1, per_page: 1, current_page: 1, last_page: 1 });
            expect(body.links.prev).toBeNull();
            expect(body.links.next).toBeNull();

            for (const key of ['first', 'last']) {
                const link = new URL(body.links[key]);
                expect(link.pathname).toBe('/api/v1/quotes');
                expect(link.searchParams.get('query')).toBe(query);
                expect(link.searchParams.get('per_page')).toBe('1');
                expect(link.searchParams.get('page')).toBe('1');
                const linked = await request.get(`${link.pathname}${link.search}`);
                expect(linked.status()).toBe(200);
                expect((await linked.json()).data).toEqual([summary]);
            }
        }

        const ownListing = await request.get(`/api/v1/clients/${quoteClient.id}/quotes`);
        expect(ownListing.status()).toBe(200);
        const ownBody = await ownListing.json();
        expect(ownBody.meta.total).toBe(2);
        expect(ownBody.data.map(quote => quote.id).sort((a, b) => a - b))
            .toEqual(quotes.map(quote => quote.id).sort((a, b) => a - b));

        const otherClient = await clients.create();
        const otherListing = await request.get(`/api/v1/clients/${otherClient.id}/quotes`);
        expect(otherListing.status()).toBe(200);
        const otherBody = await otherListing.json();
        expect(otherBody.data).toEqual([]);
        expect(otherBody.meta.total).toBe(0);

        for (const query of [quoteClient.name, 'Preparação e pintura das paredes.', `missing-${randomUUID()}`]) {
            const response = await request.get('/api/v1/quotes', { params: { query } });
            expect(response.status()).toBe(200);
            const body = await response.json();
            expect(body.message).toBe('Orçamentos consultados com sucesso.');
            expect(body.data).toEqual([]);
            expect(body.meta).toMatchObject({ total: 0, per_page: 15, current_page: 1, last_page: 1 });
            expect(body.links.prev).toBeNull();
            expect(body.links.next).toBeNull();
        }
    });

    test('lista resumos com paginação padrão e ordenação decrescente por criação e ID', async ({ request, quoteClient }) => {
        test.setTimeout(90_000);

        const ownedQuotes = [];
        for (let index = 0; index < 16; index++) {
            const creation = await request.post('/api/v1/quotes', {
                data: {
                    client_id: quoteClient.id,
                    service_address: 'Rua das Flores, 123, Curitiba - PR',
                    description: `Paginação de orçamentos ${index}`,
                    total_cents: 150000,
                },
                maxRedirects: 0,
            });
            expect(creation.status()).toBe(201);
            const created = await creation.json();
            expect(created.message).toBe('Orçamento cadastrado com sucesso.');
            const { versions, ...summary } = created.data;
            expect(versions).toHaveLength(1);
            ownedQuotes.push(summary);
        }

        const byCreationAndIdDescending = (a, b) => (
            Date.parse(b.created_at) - Date.parse(a.created_at) || b.id - a.id
        );
        const ownedIds = new Set(ownedQuotes.map(quote => quote.id));
        const observedOwnedQuotes = [];
        const observedIds = new Set();
        let previousQuote = null;
        let page = 1;
        let path = '/api/v1/quotes';

        while (path) {
            const response = await request.get(path);
            expect(response.status()).toBe(200);
            const body = await response.json();
            expect(body.message).toBe('Orçamentos consultados com sucesso.');
            expect(body.meta).toMatchObject({ per_page: 15, current_page: page });
            expect(body.meta.total).toBeGreaterThanOrEqual(ownedQuotes.length);
            expect(body.data).toHaveLength(Math.min(15, body.meta.total - (page - 1) * 15));
            expect(body.data.length).toBeGreaterThan(0);
            if (page === 1) {
                expect(body.links.prev).toBeNull();
                expect(body.links.next).toEqual(expect.any(String));
            }

            for (const quote of body.data) {
                expect(quote).not.toHaveProperty('versions');
                expect(observedIds.has(quote.id)).toBe(false);
                observedIds.add(quote.id);
                if (previousQuote) {
                    expect(byCreationAndIdDescending(previousQuote, quote)).toBeLessThanOrEqual(0);
                }
                previousQuote = quote;
                if (ownedIds.has(quote.id)) {
                    observedOwnedQuotes.push(quote);
                }
            }

            if (body.links.next === null) {
                expect(body.meta.last_page).toBe(page);
                break;
            }

            const next = new URL(body.links.next);
            expect(next.pathname).toBe('/api/v1/quotes');
            expect(next.searchParams.get('page')).toBe(String(page + 1));
            path = `${next.pathname}${next.search}`;
            page++;
        }

        expect(observedOwnedQuotes).toEqual([...ownedQuotes].sort(byCreationAndIdDescending));
    });
});

test.describe('Consulta de orçamentos sem autenticação', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('bloqueia a listagem sem token', async ({ request }) => {
        const response = await request.get('/api/v1/quotes');
        expect(response.status()).toBe(401);
        expect(await response.json()).not.toHaveProperty('data');
    });
});
