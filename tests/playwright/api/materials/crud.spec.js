import { randomUUID } from 'node:crypto';
import { test, expect } from '../../fixtures/materials.js';

test('CRUD de materiais exige autenticação', { tag: ['@api', '@materials', '@auth'] }, async ({ request }) => {
    const path = '/api/v1/quotes/1/materials';
    expect((await request.get(path)).status()).toBe(401);
    expect((await request.post(path, { data: { name: 'Pincel', quantity: 1 } })).status()).toBe(401);
    expect((await request.get(`${path}/1`)).status()).toBe(401);
    expect((await request.patch(`${path}/1`, { data: { quantity: 2 } })).status()).toBe(401);
    expect((await request.delete(`${path}/1`)).status()).toBe(401);
});

test('cria, lista, consulta, atualiza, gera PDF e exclui material sem alterar o orçamento', {
    tag: ['@api', '@materials', '@crud'],
}, async ({ ownedRequest: request, ownedQuote }) => {
    const { quote, path, create } = ownedQuote;
    const material = await create({ data: { name: `Pincel ${randomUUID()}`, quantity: '2.50' } });
    expect(material.quantity).toBe('2.50');
    expect(material.quote_id).toBe(quote.id);
    expect(material.image_url).toBeNull();
    expect(Object.keys(material).sort()).toEqual(['created_at', 'id', 'image_url', 'name', 'quantity', 'quote_id', 'updated_at']);
    const detail = await request.get(`${path}/${material.id}`);
    expect(detail.status()).toBe(200);
    expect((await detail.json()).data).toEqual(material);

    const listing = await request.get(path, { params: { query: material.name, per_page: 1, page: 1 } });
    expect(listing.status()).toBe(200);
    expect((await listing.json()).data).toEqual([material]);
    expect((await listing.json()).meta.total).toBe(1);

    const update = await request.patch(`${path}/${material.id}`, { data: { name: 'Pincel largo', quantity: '3.75' } });
    expect(update.status()).toBe(200);
    expect((await update.json()).data).toMatchObject({ name: 'Pincel largo', quantity: '3.75', image_url: null });
    const pdf = await request.get(`${path}/pdf`);
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()['content-type']).toBe('application/pdf');
    expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');

    const unchanged = await request.get(`/api/v1/quotes/${quote.id}`);
    expect(unchanged.status()).toBe(200);
    expect((await unchanged.json()).data).toEqual(quote);
    expect((await request.delete(`${path}/${material.id}`)).status()).toBe(200);
    expect((await request.get(`${path}/${material.id}`)).status()).toBe(404);
    const empty = await request.get(path);
    expect((await empty.json()).meta.total).toBe(0);
});

test.describe('imagens de materiais no R2 real', () => {
    test.skip(process.env.PLAYWRIGHT_REAL_R2 !== 'true', 'Defina PLAYWRIGHT_REAL_R2=true para testar imagens temporárias no bucket de desenvolvimento.');

    test('envia, consulta, substitui e remove imagens privadas pela API', {
        tag: ['@api', '@materials', '@r2', '@real-storage'],
    }, async ({ playwright, ownedRequest: request, ownedQuote }) => {
        test.setTimeout(180_000);
        const { path, create } = ownedQuote;
        const bytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE1sAAAAASUVORK5CYII=', 'base64');
        const external = await playwright.request.newContext({ extraHTTPHeaders: {}, maxRedirects: 0, timeout: 15_000 });
        const fetchImage = async url => {
            try {
                return await external.get(url);
            } catch {
                throw new Error('Falha ao consultar a imagem no R2; URL temporária omitida.');
            }
        };
        try {
            const material = await create({ multipart: { name: 'Pincel com imagem E2E', quantity: '1', image: { name: 'pincel.png', mimeType: 'image/png', buffer: bytes } } });
            const signed = new URL(material.image_url);
            expect(signed.protocol).toBe('https:');
            expect(signed.hostname.endsWith('.r2.cloudflarestorage.com')).toBe(true);
            expect(signed.searchParams.has('X-Amz-Signature')).toBe(true);
            const image = await fetchImage(material.image_url);
            expect(image.status()).toBe(200);
            expect((await image.body()).equals(bytes)).toBe(true);
            const unsigned = new URL(signed);
            unsigned.search = '';
            expect([400, 403]).toContain((await fetchImage(unsigned.toString())).status());

            const update = await request.post(`${path}/${material.id}`, { multipart: {
                _method: 'PATCH', image: { name: 'novo.png', mimeType: 'image/png', buffer: bytes },
            } });
            expect(update.status()).toBe(200);
            const replacement = (await update.json()).data;
            expect(new URL(replacement.image_url).pathname !== signed.pathname).toBe(true);
            expect((await fetchImage(material.image_url)).status()).toBe(404);
            const newImage = await fetchImage(replacement.image_url);
            expect(newImage.status()).toBe(200);
            expect((await newImage.body()).equals(bytes)).toBe(true);

            const removal = await request.patch(`${path}/${material.id}`, { data: { remove_image: true } });
            expect(removal.status()).toBe(200);
            expect((await removal.json()).data.image_url).toBeNull();
            expect((await fetchImage(replacement.image_url)).status()).toBe(404);
        } finally {
            await external.dispose();
        }
    });
});
