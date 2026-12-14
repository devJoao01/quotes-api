import { test, expect, makeClientData } from '../../fixtures/clients.js';

const identifiers = [
    { name: 'acima do limite bigint', value: '9223372036854775808' },
    { name: 'com 100 dígitos', value: '9'.repeat(100) },
];

for (const method of ['GET', 'PATCH', 'DELETE']) {
    for (const identifier of identifiers) {
        test(`${method} rejeita ID ${identifier.name} com 404, sem erro interno`, async ({ request, clients }, testInfo) => {
            const existing = await clients.create();
            const response = await request.fetch(`/api/v1/clients/${identifier.value}`, {
                method,
                ...(method === 'PATCH' ? { data: { name: makeClientData().name } } : {}),
            });

            await testInfo.attach('identifier-response', {
                body: JSON.stringify({ method, id: identifier.value, status: response.status() }),
                contentType: 'application/json',
            });

            const preserved = await request.get(`/api/v1/clients/${existing.id}`);
            expect(preserved.status()).toBe(200);
            expect((await preserved.json()).data).toEqual(existing);

            expect(response.status()).toBe(404);
            expect(await response.json()).toEqual({ message: 'Cliente não encontrado.' });
        });
    }
}

test('GET aceita o limite bigint na consulta e retorna 404 para um ID inexistente', async ({ request }) => {
    const response = await request.get('/api/v1/clients/9223372036854775807');

    expect(response.status()).toBe(404);
    expect(await response.json()).toEqual({ message: 'Cliente não encontrado.' });
});
