import { test, expect, makeClientData, listClients } from '../../fixtures/clients.js';

test.describe('Telefones brasileiros', { tag: ['@api', '@clients'] }, () => {
    for (const { name, input, normalized } of [
        { name: 'celular com +55', input: '+55 (11) 99999-1234', normalized: '11999991234' },
        { name: 'telefone fixo', input: '(41) 3333-1234', normalized: '4133331234' },
        { name: 'DDD 55 com código de país', input: '5555999991234', normalized: '55999991234' },
    ]) {
        test(`normaliza ${name} no POST e no PATCH`, async ({ request, clients }) => {
            const { response, body } = await clients.submit({ ...makeClientData(), phone: input });
            expect(response.status()).toBe(201);
            expect(body.data.phone).toBe(normalized);

            const persisted = await request.get(`/api/v1/clients/${body.data.id}`);
            expect(persisted.status()).toBe(200);
            expect((await persisted.json()).data.phone).toBe(normalized);

            const clientToUpdate = await clients.create({ phone: '2133335678' });
            expect(clientToUpdate.phone).not.toBe(normalized);
            const updated = await request.patch(`/api/v1/clients/${clientToUpdate.id}`, { data: { phone: input } });
            expect(updated.status()).toBe(200);
            expect((await updated.json()).data.phone).toBe(normalized);

            const persistedUpdate = await request.get(`/api/v1/clients/${clientToUpdate.id}`);
            expect(persistedUpdate.status()).toBe(200);
            expect((await persistedUpdate.json()).data.phone).toBe(normalized);
        });
    }

    test('rejeita símbolos sem criar ou alterar clientes', async ({ request, clients }) => {
        const existing = await clients.create();
        const payload = { ...makeClientData(), phone: '11999991234!' };
        const { response } = await clients.submit(payload);
        expect(response.status()).toBe(422);
        expect((await response.json()).errors.phone).toEqual([
            'O campo telefone deve ser um telefone fixo ou celular com DDD válido.',
        ]);

        const updated = await request.patch(`/api/v1/clients/${existing.id}`, { data: { phone: payload.phone } });
        expect(updated.status()).toBe(422);

        const preserved = await request.get(`/api/v1/clients/${existing.id}`);
        expect(preserved.status()).toBe(200);
        expect((await preserved.json()).data).toEqual(existing);

        expect(await listClients(request)).not.toEqual(expect.arrayContaining([
            expect.objectContaining({ email: payload.email }),
        ]));
    });
});
