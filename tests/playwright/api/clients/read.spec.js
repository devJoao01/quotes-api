import { test, expect, makeClientData, listClients } from '../../fixtures/clients.js';

test.describe('GET /api/v1/clients', { tag: ['@api', '@clients'] }, () => {

    test('lista os clientes cadastrados com paginação', async ({ request, clients }) => {
        const first = await clients.create();
        const second = await clients.create();
        const allClients = await listClients(request);
        expect(allClients).toEqual(expect.arrayContaining([first, second]));
        const response = await request.get('/api/v1/clients');
        expect(response.status()).toBe(200);
        const body = await response.json();

        expect(body.message).toBe('Clientes consultados com sucesso.');
        expect(body.data).toEqual(allClients.slice(0, 15));
        expect(body.meta).toMatchObject({ total: allClients.length, per_page: 15, current_page: 1 });
    });

    test('pagina clientes e navega pelo link seguinte mantendo o tamanho da página', async ({ request, clients }) => {
        const marker = makeClientData().name;
        const second = await clients.create({ name: `${marker} B` });
        const first = await clients.create({ name: `${marker} A` });
        const allClients = await listClients(request);
        const firstIndex = allClients.findIndex(client => client.id === first.id);
        expect(firstIndex).toBeGreaterThanOrEqual(0);
        expect(allClients[firstIndex + 1]).toEqual(second);

        const response = await request.get('/api/v1/clients', {
            params: { per_page: 1, page: firstIndex + 1 },
        });
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body.data).toEqual([first]);
        expect(body.meta).toMatchObject({ total: allClients.length, per_page: 1, current_page: firstIndex + 1, last_page: allClients.length });
        expect(body.links.next).toEqual(expect.any(String));

        const next = new URL(body.links.next);
        expect(next.pathname).toBe('/api/v1/clients');
        expect(next.searchParams.get('per_page')).toBe('1');
        expect(next.searchParams.get('page')).toBe(String(firstIndex + 2));
        expect([...next.searchParams.keys()].sort()).toEqual(['page', 'per_page']);

        const nextResponse = await request.get(`${next.pathname}${next.search}`);
        expect(nextResponse.status()).toBe(200);
        const nextBody = await nextResponse.json();
        expect(nextBody.data).toEqual([second]);
        expect(nextBody.meta).toMatchObject({ total: allClients.length, per_page: 1, current_page: firstIndex + 2, last_page: allClients.length });
        expect(nextBody.links.prev).toEqual(expect.any(String));
    });

    test('busca por nome parcial, pagina os resultados filtrados e reflete atualização', async ({ request, clients }) => {
        const marker = makeClientData().name.replace('E2E Client ', '');
        const query = `Busca ${marker}`.toUpperCase();
        const second = await clients.create({ name: `E2E Busca ${marker} B` });
        const first = await clients.create({ name: `E2E Busca ${marker} A` });
        await clients.create({ name: `E2E Fora ${marker}` });

        const response = await request.get('/api/v1/clients', {
            params: { query, per_page: 1 },
        });
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body.data).toEqual([first]);
        expect(body.meta).toMatchObject({ total: 2, per_page: 1, current_page: 1, last_page: 2 });
        expect(body.links.prev).toBeNull();
        expect(body.links.next).toEqual(expect.any(String));

        const next = new URL(body.links.next);
        expect(next.pathname).toBe('/api/v1/clients');
        expect(next.searchParams.get('query')).toBe(query);
        expect(next.searchParams.get('per_page')).toBe('1');
        expect(next.searchParams.get('page')).toBe('2');

        const nextResponse = await request.get(`${next.pathname}${next.search}`);
        expect(nextResponse.status()).toBe(200);
        const nextBody = await nextResponse.json();
        expect(nextBody.data).toEqual([second]);
        expect(nextBody.meta).toMatchObject({ total: 2, per_page: 1, current_page: 2, last_page: 2 });
        expect(nextBody.links.next).toBeNull();

        const update = await request.patch(`/api/v1/clients/${first.id}`, {
            data: { name: `E2E Atualizado ${marker}` },
        });
        expect(update.status()).toBe(200);

        const refreshed = await request.get('/api/v1/clients', {
            params: { query, per_page: 1 },
        });
        expect(refreshed.status()).toBe(200);
        const refreshedBody = await refreshed.json();
        expect(refreshedBody.data).toEqual([second]);
        expect(refreshedBody.meta).toMatchObject({ total: 1, per_page: 1, current_page: 1, last_page: 1 });
        expect(refreshedBody.links.next).toBeNull();
    });

    for (const { perPage, status, message } of [
        { perPage: 100, status: 200 },
        { perPage: 0, status: 422, message: 'O campo itens por página deve ser pelo menos 1.' },
        { perPage: 101, status: 422, message: 'O campo itens por página não pode ser superior a 100.' },
    ]) {
        test(`per_page=${perPage} retorna ${status}`, async ({ request, clients }) => {
            const client = await clients.create();
            const response = await request.get('/api/v1/clients', {
                params: { per_page: perPage },
            });
            expect(response.status()).toBe(status);
            const body = await response.json();

            if (status === 200) {
                expect(body.message).toBe('Clientes consultados com sucesso.');
                const allClients = await listClients(request);
                expect(allClients).toContainEqual(client);
                expect(body.data).toEqual(allClients.slice(0, perPage));
                expect(body.meta).toMatchObject({ total: allClients.length, per_page: perPage, current_page: 1, last_page: Math.ceil(allClients.length / perPage) });
                expect(body.links.prev).toBeNull();
                if (allClients.length <= perPage) {
                    expect(body.links.next).toBeNull();
                } else {
                    expect(body.links.next).toEqual(expect.any(String));
                }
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
