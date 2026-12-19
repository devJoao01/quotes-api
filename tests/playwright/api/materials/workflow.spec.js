import { execFileSync } from 'node:child_process';
import { test, expect } from '../../fixtures/materials.js';

async function materialsPdfText(request, path, quote) {
    const response = await request.get(`${path}/pdf`);
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toBe('application/pdf');
    expect(response.headers()['content-disposition']).toContain(`materiais-orcamento-${quote.id}.pdf`);
    const bytes = await response.body();
    expect(bytes.subarray(0, 5).toString()).toBe('%PDF-');
    expect(bytes.toString('latin1')).toContain('%%EOF');
    const text = execFileSync('pdftotext', ['-layout', '-', '-'], { input: bytes, encoding: 'utf8' })
        .replace(/\s+/g, ' ');
    expect(text).toContain('Lista de materiais');
    expect(text).toContain(quote.number);
    return text;
}

async function expectUnchangedQuoteAndClient(request, quote, client) {
    const quoteResponse = await request.get(`/api/v1/quotes/${quote.id}`);
    expect(quoteResponse.status()).toBe(200);
    expect((await quoteResponse.json()).data).toEqual(quote);
    const clientResponse = await request.get(`/api/v1/clients/${client.id}`);
    expect(clientResponse.status()).toBe(200);
    expect((await clientResponse.json()).data).toEqual(client);
}

test('fluxo completo da lista manual: opcional, preenchimento, paginação, revisão, PDF e exclusão', {
    tag: ['@api', '@materials', '@workflow'],
}, async ({ ownedRequest: request, ownedQuote }) => {
    test.setTimeout(90_000);
    const { client, quote, path, create } = ownedQuote;
    let materials;

    await test.step('o orçamento recém-criado funciona sem lista de materiais', async () => {
        const response = await request.get(path);
        expect(response.status()).toBe(200);
        expect((await response.json()).data).toEqual([]);
        expect((await response.json()).meta.total).toBe(0);
        expect(await materialsPdfText(request, path, quote)).toContain('Nenhum material informado.');
        await expectUnchangedQuoteAndClient(request, quote, client);
    });

    await test.step('o profissional cadastra três materiais sem preço e sem foto obrigatória', async () => {
        materials = [];
        for (const data of [
            { name: 'Pincel largo', quantity: '2.50' },
            { name: 'Rolo de pintura', quantity: '3.00' },
            { name: 'Tinta acrílica branca', quantity: '1.25' },
        ]) {
            const material = await create({ data });
            expect(material).toMatchObject({ ...data, quote_id: quote.id, image_url: null });
            expect(Object.keys(material).sort()).toEqual(['created_at', 'id', 'image_url', 'name', 'quantity', 'quote_id', 'updated_at']);
            materials.push(material);
        }
    });

    await test.step('a lista é paginada e o link seguinte recupera os materiais restantes', async () => {
        const response = await request.get(path, { params: { per_page: 2, page: 1 } });
        expect(response.status()).toBe(200);
        const first = await response.json();
        expect(first.data).toEqual(materials.slice(0, 2));
        expect(first.meta).toMatchObject({ current_page: 1, per_page: 2, total: 3, last_page: 2 });
        expect(first.links.next).not.toBeNull();
        const next = new URL(first.links.next);
        const nextResponse = await request.get(`${next.pathname}${next.search}`);
        expect(nextResponse.status()).toBe(200);
        const second = await nextResponse.json();
        expect(second.data).toEqual(materials.slice(2));
        expect(second.links.next).toBeNull();
        expect(second.meta.current_page).toBe(2);
        expect(new Set([...first.data, ...second.data].map(material => material.id)).size).toBe(3);
    });

    await test.step('o profissional localiza o material e revisa sua quantidade', async () => {
        const search = await request.get(path, { params: { query: 'pincel' } });
        expect(search.status()).toBe(200);
        expect((await search.json()).data).toEqual([materials[0]]);
        const detail = await request.get(`${path}/${materials[0].id}`);
        expect(detail.status()).toBe(200);
        expect((await detail.json()).data).toEqual(materials[0]);
        const update = await request.patch(`${path}/${materials[0].id}`, { data: { quantity: '4.25' } });
        expect(update.status()).toBe(200);
        materials[0] = (await update.json()).data;
        expect(materials[0]).toMatchObject({ name: 'Pincel largo', quantity: '4.25', quote_id: quote.id, image_url: null });
        const persisted = await request.get(`${path}/${materials[0].id}`);
        expect(persisted.status()).toBe(200);
        expect((await persisted.json()).data).toEqual(materials[0]);
    });

    await test.step('o PDF separado contém os nomes e as quantidades atualizadas', async () => {
        const text = await materialsPdfText(request, path, quote);
        for (const material of materials) {
            expect(text).toContain(material.name);
        }
        for (const quantity of ['4,25', '3,00', '1,25']) {
            expect(text).toContain(quantity);
        }
        expect(text).not.toContain('Nenhum material informado.');
        const quotePdf = await request.get(`/api/v1/quotes/${quote.id}/pdf`);
        expect(quotePdf.status()).toBe(200);
        const serviceText = execFileSync('pdftotext', ['-', '-'], { input: await quotePdf.body(), encoding: 'utf8' });
        expect(serviceText).toContain('Serviço de teste');
        expect(serviceText).toContain(client.name);
        expect(serviceText).not.toContain('Pincel largo');
        await expectUnchangedQuoteAndClient(request, quote, client);
    });

    await test.step('a exclusão de um item preserva os demais e atualiza o PDF', async () => {
        const removed = materials[1];
        expect((await request.delete(`${path}/${removed.id}`)).status()).toBe(200);
        expect((await request.get(`${path}/${removed.id}`)).status()).toBe(404);
        const remaining = await request.get(path);
        expect(remaining.status()).toBe(200);
        expect((await remaining.json()).data).toEqual([materials[0], materials[2]]);
        const text = await materialsPdfText(request, path, quote);
        expect(text).not.toContain(removed.name);
        expect(text).toContain(materials[0].name);
        expect(text).toContain(materials[2].name);
    });

    await test.step('a lista pode voltar a ficar vazia sem excluir nem alterar o orçamento', async () => {
        for (const material of [materials[0], materials[2]]) {
            expect((await request.delete(`${path}/${material.id}`)).status()).toBe(200);
            expect((await request.get(`${path}/${material.id}`)).status()).toBe(404);
        }
        const response = await request.get(path);
        expect(response.status()).toBe(200);
        expect((await response.json()).data).toEqual([]);
        expect((await response.json()).meta.total).toBe(0);
        expect(await materialsPdfText(request, path, quote)).toContain('Nenhum material informado.');
        await expectUnchangedQuoteAndClient(request, quote, client);
    });
});

test.describe('fluxo completo com SINPRES e R2 reais', () => {
    test.skip(process.env.PLAYWRIGHT_REAL_SINPRES !== 'true' || process.env.PLAYWRIGHT_REAL_R2 !== 'true',
        'Ative PLAYWRIGHT_REAL_SINPRES=true e PLAYWRIGHT_REAL_R2=true para consultar o catálogo e testar uma imagem temporária.');

    test('combina sugestão do catálogo, material manual com foto, PDF e limpeza da lista', {
        tag: ['@api', '@materials', '@workflow', '@sinpres', '@r2', '@real-storage'],
    }, async ({ playwright, ownedRequest: request, ownedQuote }) => {
        test.setTimeout(180_000);
        const { client, quote, path, create } = ownedQuote;
        let suggestion;
        let catalogMaterial;
        let manualMaterial;
        const imageBytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE1sAAAAASUVORK5CYII=', 'base64');
        const external = await playwright.request.newContext({ extraHTTPHeaders: {}, maxRedirects: 0, timeout: 15_000 });
        const readImage = async url => {
            const target = new URL(url);
            expect(target.protocol).toBe('https:');
            expect(target.hostname.endsWith('.r2.cloudflarestorage.com')).toBe(true);
            try {
                return await external.get(url);
            } catch {
                throw new Error('Falha ao consultar imagem no R2; URL temporária omitida.');
            }
        };

        try {
            await test.step('consultar o SINPRES para auxiliar o preenchimento, sem copiar preços', async () => {
                const search = await request.get('/api/v1/materials/suggestions', { params: { query: 'cimento', unit: 'KG', per_page: 2 } });
                expect(search.status()).toBe(200);
                const suggestions = (await search.json()).data;
                expect(suggestions.length).toBeGreaterThan(0);
                suggestion = suggestions[0];
                expect(suggestion.unit).toBe('KG');
                expect(Object.keys(suggestion).sort()).toEqual(['code', 'image_url', 'name', 'unit']);
                const detail = await request.get(`/api/v1/materials/suggestions/${suggestion.code}`);
                expect(detail.status()).toBe(200);
                expect((await detail.json()).data).toEqual(suggestion);
                catalogMaterial = await create({ data: { name: suggestion.name, quantity: '2.50' } });
                expect(catalogMaterial).toMatchObject({ name: suggestion.name, quantity: '2.50', quote_id: quote.id, image_url: null });
            });

            await test.step('adicionar também um material manual com foto opcional no R2', async () => {
                manualMaterial = await create({ multipart: {
                    name: 'Pincel manual do fluxo completo', quantity: '1',
                    image: { name: 'pincel.png', mimeType: 'image/png', buffer: imageBytes },
                } });
                expect(manualMaterial.quantity).toBe('1.00');
                const signed = new URL(manualMaterial.image_url);
                expect(signed.searchParams.has('X-Amz-Signature')).toBe(true);
                const image = await readImage(manualMaterial.image_url);
                expect(image.status()).toBe(200);
                expect((await image.body()).equals(imageBytes)).toBe(true);
                signed.search = '';
                expect([400, 403]).toContain((await readImage(signed.toString())).status());
            });

            await test.step('conferir a lista e o PDF, preservando o orçamento e o cliente', async () => {
                const response = await request.get(path);
                expect(response.status()).toBe(200);
                const body = await response.json();
                expect(body.meta.total).toBe(2);
                expect(body.data.map(material => material.id)).toEqual([catalogMaterial.id, manualMaterial.id]);
                const text = await materialsPdfText(request, path, quote);
                expect(text).toContain(suggestion.name.replace(/\s+/g, ' '));
                expect(text).toContain(manualMaterial.name);
                expect(text).toContain('2,50');
                expect(text).toContain('1,00');
                await expectUnchangedQuoteAndClient(request, quote, client);
            });

            await test.step('excluir os materiais também remove a foto e mantém o orçamento disponível', async () => {
                for (const material of [catalogMaterial, manualMaterial]) {
                    expect((await request.delete(`${path}/${material.id}`)).status()).toBe(200);
                    expect((await request.get(`${path}/${material.id}`)).status()).toBe(404);
                }
                expect((await readImage(manualMaterial.image_url)).status()).toBe(404);
                const empty = await request.get(path);
                expect(empty.status()).toBe(200);
                expect((await empty.json()).data).toEqual([]);
                expect((await empty.json()).meta.total).toBe(0);
                await expectUnchangedQuoteAndClient(request, quote, client);
            });
        } finally {
            await external.dispose();
        }
    });
});
