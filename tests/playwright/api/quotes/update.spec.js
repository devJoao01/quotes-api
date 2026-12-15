import { test, expect } from '../../fixtures/quotes.js';

test.describe('PATCH /api/v1/quotes/{quote}', { tag: ['@api', '@quotes'] }, () => {
    test('edita o rascunho e consulta os dados persistidos sem criar outra versão', async ({ request, quoteClient }) => {
        const creation = await request.post('/api/v1/quotes', {
            data: {
                client_id: quoteClient.id, service_address: 'Local original', description: 'Serviço original',
                total_cents: 150000, payment_terms: 'Entrada e saldo', items: [{ description: 'Item original' }],
            },
        });
        expect(creation.status()).toBe(201);
        const original = (await creation.json()).data;
        const url = `/api/v1/quotes/${original.id}`;
        const changes = {
            service_address: 'Novo local', description: 'Serviço atualizado', total_cents: 200000,
            payment_terms: null, items: [{ description: 'Preparação' }, { description: 'Acabamento' }],
        };
        const update = await request.patch(url, { data: changes });
        expect(update.status()).toBe(200);
        const updated = await update.json();
        expect(updated.message).toBe('Orçamento atualizado com sucesso.');
        expect(updated.data).toMatchObject({
            id: original.id, client_id: original.client_id, number: original.number, work_status: 'open',
        });
        expect(updated.data.versions).toHaveLength(1);
        expect(updated.data.versions[0]).toMatchObject({
            id: original.versions[0].id, version_number: 1, status: 'draft',
            client_snapshot: original.versions[0].client_snapshot,
            description: changes.description, service_address: changes.service_address,
            total_cents: changes.total_cents, payment_terms: null,
        });
        expect(updated.data.versions[0].items.map(({ description, position }) => ({ description, position })))
            .toEqual(changes.items.map((item, position) => ({ ...item, position })));
        expect(updated.data.versions[0].items.map(item => item.id)).not.toContain(original.versions[0].items[0].id);

        const read = await request.get(url);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(updated.data);

        const partial = await request.patch(url, { data: { total_cents: 0 } });
        expect(partial.status()).toBe(200);
        const partialVersion = (await partial.json()).data.versions[0];
        expect(partialVersion.total_cents).toBe(0);
        expect(partialVersion.items).toEqual(updated.data.versions[0].items);
        expect(partialVersion.description).toBe(changes.description);

        const clear = await request.patch(url, { data: { items: [] } });
        expect(clear.status()).toBe(200);
        expect((await clear.json()).data.versions[0].items).toEqual([]);
        const clearedRead = await request.get(url);
        expect(clearedRead.status()).toBe(200);
        expect((await clearedRead.json()).data.versions[0].items).toEqual([]);
    });
});

test.describe('Atualização de orçamento sem autenticação', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('bloqueia a alteração e preserva o rascunho', async ({ request, authenticatedRequest, quoteClient }) => {
        const creation = await authenticatedRequest.post('/api/v1/quotes', {
            data: { client_id: quoteClient.id, service_address: 'Local', description: 'Serviço', total_cents: 1000 },
        });
        expect(creation.status()).toBe(201);
        const original = (await creation.json()).data;
        const url = `/api/v1/quotes/${original.id}`;
        const denied = await request.patch(url, { data: { total_cents: 0 } });
        expect(denied.status()).toBe(401);
        const read = await authenticatedRequest.get(url);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(original);
    });
});
