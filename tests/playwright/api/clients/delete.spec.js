import { test, expect } from '../../fixtures/clients.js';

test('DELETE resolve e exclui o próprio cliente com zero à esquerda no ID', async ({ request, clients }) => {
    const client = await clients.create();
    const response = await request.delete(`/api/v1/clients/0${client.id}`);

    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual({ message: 'Cliente excluído com sucesso.' });

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(404);
    expect(await persisted.json()).toEqual({ message: 'Cliente não encontrado.' });
});

test('DELETE exclui o cliente e o remove da consulta e da busca', async ({ request, clients }) => {
    const client = await clients.create();

    const response = await request.delete(`/api/v1/clients/${client.id}`);

    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual({ message: 'Cliente excluído com sucesso.' });

    const persisted = await request.get(`/api/v1/clients/${client.id}`);
    expect(persisted.status()).toBe(404);
    expect(await persisted.json()).toEqual({ message: 'Cliente não encontrado.' });

    const list = await request.get('/api/v1/clients', {
        params: { search: client.document },
    });
    expect(list.status()).toBe(200);
    const body = await list.json();
    expect(body.data).toEqual([]);
    expect(body.meta.total).toBe(0);
});

test('DELETE repetido retorna 404 após a exclusão do próprio cliente', async ({ request, clients }) => {
    const client = await clients.create();
    const deleted = await request.delete(`/api/v1/clients/${client.id}`);
    expect(deleted.status()).toBe(200);
    expect(await deleted.json()).toEqual({ message: 'Cliente excluído com sucesso.' });

    const response = await request.delete(`/api/v1/clients/${client.id}`);

    expect(response.status()).toBe(404);
    expect(await response.json()).toEqual({ message: 'Cliente não encontrado.' });
});
