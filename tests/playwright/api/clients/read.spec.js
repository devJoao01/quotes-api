import { test, expect, makeClientData } from '../../fixtures/clients.js';

test.describe('GET /api/v1/clients', { tag: ['@api', '@clients'] }, () => {

    test('lista clientes filtrados pelo marcador exclusivo do teste', async ({ request, clients }) => {
        const marker = makeClientData().name;
        const matching = await clients.create({ name: `${marker} encontrado` });
        await clients.create();

        const response = await request.get('/api/v1/clients', { params: { search: marker } });
        expect(response.status()).toBe(200);
        const body = await response.json();

        expect(body.message).toBe('Clientes consultados com sucesso.');
        expect(body.data).toEqual([matching]);
        expect(body.meta).toMatchObject({ total: 1, current_page: 1 });
    });

    test('pagina clientes do teste e navega pelo link seguinte mantendo os filtros', async ({ request, clients }) => {
        const marker = makeClientData().name;
        const second = await clients.create({ name: `${marker} B` });
        const first = await clients.create({ name: `${marker} A` });

        const response = await request.get('/api/v1/clients', {
            params: { search: marker, per_page: 1 },
        });
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body.data).toEqual([first]);
        expect(body.meta).toMatchObject({ total: 2, per_page: 1, current_page: 1, last_page: 2 });
        expect(body.links.prev).toBeNull();
        expect(body.links.next).toEqual(expect.any(String));

        const next = new URL(body.links.next);
        expect(next.pathname).toBe('/api/v1/clients');
        expect(next.searchParams.get('search')).toBe(marker);
        expect(next.searchParams.get('per_page')).toBe('1');
        expect(next.searchParams.get('page')).toBe('2');

        const nextResponse = await request.get(`${next.pathname}${next.search}`);
        expect(nextResponse.status()).toBe(200);
        const nextBody = await nextResponse.json();
        expect(nextBody.data).toEqual([second]);
        expect(nextBody.meta).toMatchObject({ total: 2, per_page: 1, current_page: 2, last_page: 2 });
        expect(nextBody.links.next).toBeNull();
        expect(nextBody.links.prev).toEqual(expect.any(String));
    });

    for (const { perPage, status, message } of [
        { perPage: 100, status: 200 },
        { perPage: 0, status: 422, message: 'O campo itens por página deve ser pelo menos 1.' },
        { perPage: 101, status: 422, message: 'O campo itens por página não pode ser superior a 100.' },
    ]) {
        test(`per_page=${perPage} retorna ${status}`, async ({ request, clients }) => {
            const marker = makeClientData().name;
            const client = await clients.create({ name: marker });
            const response = await request.get('/api/v1/clients', {
                params: { search: marker, per_page: perPage },
            });
            expect(response.status()).toBe(status);
            const body = await response.json();

            if (status === 200) {
                expect(body.message).toBe('Clientes consultados com sucesso.');
                expect(body.data).toEqual([client]);
                expect(body.meta).toMatchObject({ total: 1, per_page: perPage, current_page: 1, last_page: 1 });
                expect(body.links.prev).toBeNull();
                expect(body.links.next).toBeNull();
            } else {
                expect(body).toEqual({ message, errors: { per_page: [message] } });
            }
        });
    }
});

test.describe('GET /api/v1/clients/:id', { tag: ['@api', '@clients'] }, () => {
    test('resolve o mesmo cliente quando o ID tem zero à esquerda', async ({ request, clients }) => {
        const client = await clients.create();
        const response = await request.get(`/api/v1/clients/0${client.id}`);

        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual({
            data: client,
            message: 'Cliente consultado com sucesso.',
        });
    });

    test('consulta por ID um cliente criado pelo próprio teste', async ({ request, clients }) => {
        const client = await clients.create();
        const response = await request.get(`/api/v1/clients/${client.id}`);
        expect(response.status()).toBe(200);
        const body = await response.json();

        expect(body.message).toBe('Cliente consultado com sucesso.');
        expect(body.data).toEqual(client);
    });
});
