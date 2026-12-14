import { test, expect, makeClientData } from '../../fixtures/clients.js';

test.use({ auth: false });

for (const operation of [
    { name: 'listagem', method: 'GET', item: false },
    { name: 'cadastro', method: 'POST', item: false },
    { name: 'consulta', method: 'GET', item: true },
    { name: 'edição', method: 'PATCH', item: true },
    { name: 'exclusão', method: 'DELETE', item: true },
]) {
    test(`bloqueia ${operation.name} sem token e preserva os dados`, async ({ request, authenticatedRequest, clients }) => {
        const client = operation.item ? await clients.create() : null;
        const payload = makeClientData();
        const path = client ? `/api/v1/clients/${client.id}` : '/api/v1/clients';
        const result = operation.method === 'POST'
            ? await clients.submit(payload, { request })
            : { response: await request.fetch(path, {
                method: operation.method,
                ...(operation.method === 'PATCH' ? { data: payload } : {}),
            }) };
        const { response } = result;
        const body = result.body ?? await response.json();

        expect(response.status()).toBe(401);
        expect(body).toMatchObject({ message: expect.any(String) });

        if (client) {
            const persisted = await authenticatedRequest.get(`/api/v1/clients/${client.id}`);
            expect(persisted.status()).toBe(200);
            expect((await persisted.json()).data).toEqual(client);
        } else if (operation.method === 'POST') {
            const search = await authenticatedRequest.get('/api/v1/clients', { params: { search: payload.document } });
            expect(search.status()).toBe(200);
            expect((await search.json()).data).toEqual([]);
        }
    });
}
