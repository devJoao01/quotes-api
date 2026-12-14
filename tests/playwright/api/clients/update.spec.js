import { test, expect, makeClientData } from '../../fixtures/clients.js';

test('PATCH usa o binding padrão para um ID com zeros à esquerda', async ({ request, clients }) => {
    const client = await clients.create();
    const name = makeClientData().name;
    const response = await request.patch(`/api/v1/clients/00${client.id}`, {
        data: { name, document: client.document },
    });

    expect(response.status()).toBe(200);
    expect((await response.json()).data).toMatchObject({ id: client.id, name, document: client.document });

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(200);
    expect((await persisted.json()).data).toEqual({ ...client, name, updated_at: expect.any(String) });
});

for (const id of ['0', 'invalid']) {
    test(`PATCH retorna 404 para o identificador ${id}`, async ({ request }) => {
        const response = await request.patch(`/api/v1/clients/${id}`, {
            data: { name: makeClientData().name },
        });

        expect(response.status()).toBe(404);
    });
}

test('PATCH altera somente o nome e preserva os demais campos', async ({ request, clients }) => {
    const client = await clients.create();
    const name = makeClientData().name;

    const response = await request.patch(`/api/v1/clients/${client.id}`, {
        data: { name },
    });

    expect(response.status()).toBe(200);
    const expectedClient = { ...client, name, updated_at: expect.any(String) };
    expect(await response.json()).toEqual({
        message: 'Cliente atualizado com sucesso.',
        data: expectedClient,
    });

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(200);
    expect((await persisted.json()).data).toEqual(expectedClient);
});

test('PATCH aceita manter o próprio documento', async ({ request, clients }) => {
    const client = await clients.create();

    const response = await request.patch(`/api/v1/clients/${client.id}`, {
        data: { document: client.document },
    });

    expect(response.status()).toBe(200);
    const expectedClient = { ...client, updated_at: expect.any(String) };
    expect((await response.json()).data).toEqual(expectedClient);

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(200);
    expect((await persisted.json()).data).toEqual(expectedClient);
});

test('PATCH rejeita documento duplicado sem alterar nenhum dos clientes', async ({ request, clients }) => {
    const client = await clients.create();
    const otherClient = await clients.create();

    const response = await request.patch(`/api/v1/clients/${client.id}`, {
        data: { name: makeClientData().name, document: otherClient.document },
    });

    expect(response.status()).toBe(422);
    expect(await response.json()).toEqual({
        message: 'O campo CPF/CNPJ já está sendo utilizado.',
        errors: { document: ['O campo CPF/CNPJ já está sendo utilizado.'] },
    });

    for (const original of [client, otherClient]) {
        const persisted = await request.get(`/api/v1/clients/${original.id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data).toEqual(original);
    }
});

test('PATCH rejeita email inválido sem alterar o cliente', async ({ request, clients }) => {
    const client = await clients.create();

    const response = await request.patch(`/api/v1/clients/${client.id}`, {
        data: { name: makeClientData().name, email: 'email-invalido' },
    });

    expect(response.status()).toBe(422);
    expect(await response.json()).toEqual({
        message: 'O campo email deve ser um endereço de e-mail válido.',
        errors: { email: ['O campo email deve ser um endereço de e-mail válido.'] },
    });

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(200);
    expect((await persisted.json()).data).toEqual(client);
});

for (const { label, value } of [
    { label: 'null', value: null },
    { label: 'string vazia', value: '' },
]) {
    test(`PATCH limpa os campos opcionais com ${label} e preserva o nome`, async ({ request, clients }) => {
        const client = await clients.create();

        const response = await request.patch(`/api/v1/clients/${client.id}`, {
            data: { document: value, email: value, phone: value, address: value },
        });

        expect(response.status()).toBe(200);
        const expectedClient = {
            ...client,
            name: client.name,
            document: null,
            email: null,
            phone: null,
            address: null,
            updated_at: expect.any(String),
        };
        expect(await response.json()).toEqual({
            message: 'Cliente atualizado com sucesso.',
            data: expectedClient,
        });

        const persisted = await request.get(`/api/v1/clients/${client.id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data).toEqual(expectedClient);
    });
}

test('PATCH retorna 404 para um cliente criado e excluído neste teste', async ({ request, clients }) => {
    const client = await clients.create();
    const deleted = await request.delete(`/api/v1/clients/${client.id}`);
    expect(deleted.status()).toBe(200);

    const response = await request.patch(`/api/v1/clients/${client.id}`, {
        data: { name: makeClientData().name },
    });

    expect(response.status()).toBe(404);
    expect(await response.json()).toEqual({ message: 'Cliente não encontrado.' });
});
