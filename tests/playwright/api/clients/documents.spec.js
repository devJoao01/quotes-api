import { test, expect, makeClientData } from '../../fixtures/clients.js';

function maskCpf(document) {
    return document.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4');
}

test.describe('Documentos de clientes', { tag: ['@api', '@clients'] }, () => {
    test('cria com máscara, persiste sem máscara e aceita o próprio CPF no PATCH', async ({ request, clients }) => {
        const payload = makeClientData();
        const masked = maskCpf(payload.document);
        const { response, body } = await clients.submit({ ...payload, document: masked });

        expect(response.status()).toBe(201);
        expect(body.data.document).toBe(payload.document);

        const persisted = await request.get(`/api/v1/clients/${body.data.id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data.document).toBe(payload.document);

        const updated = await request.patch(`/api/v1/clients/${body.data.id}`, { data: { document: masked } });
        expect(updated.status()).toBe(200);
        expect((await updated.json()).data).toEqual(body.data);
    });

    test('bloqueia o CPF duplicado com outra máscara no POST e no PATCH', async ({ request, clients }) => {
        const existing = await clients.create();
        const other = await clients.create();
        const document = maskCpf(existing.document);
        const { response } = await clients.submit({ ...makeClientData(), document });
        expect(response.status()).toBe(422);
        expect((await response.json()).errors.document).toEqual(['O campo CPF/CNPJ já está sendo utilizado.']);

        const updated = await request.patch(`/api/v1/clients/${other.id}`, { data: { document } });
        expect(updated.status()).toBe(422);
        expect((await updated.json()).errors.document).toEqual(['O campo CPF/CNPJ já está sendo utilizado.']);

        const preserved = await request.get(`/api/v1/clients/${other.id}`);
        expect(preserved.status()).toBe(200);
        expect((await preserved.json()).data).toEqual(other);
    });

    for (const { name, document } of [
        { name: 'dígito verificador incorreto', document: '52998224724' },
        { name: 'letras anexadas a um CPF válido', document: 'ABC52998224725' },
        { name: 'símbolo anexado a um CPF válido', document: '52998224725!' },
    ]) {
        test(`rejeita ${name} sem criar ou alterar dados`, async ({ request, clients }) => {
            const existing = await clients.create();
            const payload = { ...makeClientData(), document };
            const { response } = await clients.submit(payload);
            expect(response.status()).toBe(422);
            expect((await response.json()).errors.document).toEqual([expect.any(String)]);

            const updated = await request.patch(`/api/v1/clients/${existing.id}`, { data: { document } });
            expect(updated.status()).toBe(422);

            const preserved = await request.get(`/api/v1/clients/${existing.id}`);
            expect(preserved.status()).toBe(200);
            expect((await preserved.json()).data).toEqual(existing);

            const search = await request.get('/api/v1/clients', { params: { search: payload.name } });
            expect(search.status()).toBe(200);
            expect((await search.json()).data).toEqual([]);
        });
    }
});
