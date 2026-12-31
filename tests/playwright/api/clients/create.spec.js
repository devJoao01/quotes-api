import { test, expect, makeClientData, listClients } from '../../fixtures/clients.js';
import { testDatabase } from '../../support/database.js';

test.describe('POST /api/v1/clients', { tag: ['@api', '@clients'] }, () => {

    test('factory gera os dados temporários sem persistir registros', async ({ baseURL }) => {
        const before = testDatabase('inventory', {}, baseURL);
        const payload = makeClientData(baseURL);

        expect(Object.keys(payload).sort()).toEqual(['address', 'document', 'email', 'name', 'phone']);
        expect(payload.name).toMatch(/^E2E Client /);
        expect(payload.email).toMatch(/@example\.test$/);
        expect(payload.document).toMatch(/^\d{11}$/);
        expect(testDatabase('inventory', {}, baseURL)).toEqual(before);
    });

    test('cria um cliente com todos os campos e persiste os dados', async ({ request, clients }) => {
        const payload = makeClientData();
        const { response, body } = await clients.submit(payload);

        expect(response.status()).toBe(201);
        expect(body.message).toBe('Cliente cadastrado com sucesso.');
        expect(body.data).toMatchObject({ id: expect.any(Number), ...payload });

        const persisted = await request.get(`/api/v1/clients/${body.data.id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data).toEqual(body.data);
    });

    test('cria um cliente somente com nome e retorna os opcionais nulos', async ({ clients }) => {
        const { name } = makeClientData();
        const { response, body } = await clients.submit({ name });

        expect(response.status()).toBe(201);
        expect(body.message).toBe('Cliente cadastrado com sucesso.');
        expect(body.data).toMatchObject({
            id: expect.any(Number),
            name,
            document: null,
            email: null,
            phone: null,
            address: null,
        });
    });

    test('rejeita nome vazio com erro de validação traduzido', async ({ clients }) => {
        const payload = { ...makeClientData(), name: '' };
        const { response, body } = await clients.submit(payload);

        expect(response.status()).toBe(422);
        expect(body).toEqual({
            message: 'O campo nome é obrigatório.',
            errors: { name: ['O campo nome é obrigatório.'] },
        });
    });

    test('rejeita documento duplicado sem gravar nem alterar o cliente existente', async ({ request, clients }) => {
        const existing = await clients.create();
        const payload = { ...makeClientData(), document: existing.document };
        const { response, body } = await clients.submit(payload);

        expect(response.status()).toBe(422);
        expect(body).toEqual({
            message: 'O campo CPF/CNPJ já está sendo utilizado.',
            errors: { document: ['O campo CPF/CNPJ já está sendo utilizado.'] },
        });

        expect(await listClients(request)).not.toEqual(expect.arrayContaining([
            expect.objectContaining({ email: payload.email }),
        ]));

        const persisted = await request.get(`/api/v1/clients/${existing.id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data).toEqual(existing);
    });

    for (const { length, status } of [
        { length: 255, status: 201 },
        { length: 256, status: 422 },
    ]) {
        test(`nome com ${length} caracteres retorna ${status}`, async ({ request, clients }) => {
            const data = makeClientData();
            const payload = { ...data, name: data.name.padEnd(length, 'a') };
            const { response, body } = await clients.submit(payload);

            expect(payload.name).toHaveLength(length);
            expect(response.status()).toBe(status);

            if (status === 201) {
                expect(body.message).toBe('Cliente cadastrado com sucesso.');
                expect(body.data).toMatchObject({ id: expect.any(Number), ...payload });

                const persisted = await request.get(`/api/v1/clients/${body.data.id}`);
                expect(persisted.status()).toBe(200);
                expect((await persisted.json()).data).toEqual(body.data);
                return;
            }

            const message = 'O campo nome não pode ser superior a 255 caracteres.';
            expect(body).toEqual({ message, errors: { name: [message] } });

            expect(await listClients(request)).not.toEqual(expect.arrayContaining([
                expect.objectContaining({ email: payload.email }),
            ]));
        });
    }
});
