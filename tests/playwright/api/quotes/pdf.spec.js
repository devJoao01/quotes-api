import { test, expect } from '../../fixtures/quotes.js';
import { execFileSync } from 'node:child_process';

test('cria orçamento, baixa seu PDF e confirma que os dados não mudaram', { tag: ['@api', '@quotes'] }, async ({ request, quoteClient }) => {
    const creation = await request.post('/api/v1/quotes', {
        data: {
            client_id: quoteClient.id, service_address: 'Rua de Teste, 123',
            description: 'Preparação e pintura', total_cents: 150050,
            payment_terms: 'Entrada e saldo', items: [{ description: 'Pintura das paredes' }],
        },
    });
    expect(creation.status()).toBe(201);
    const original = (await creation.json()).data;
    const url = `/api/v1/quotes/${original.id}`;
    const pdf = await request.get(`${url}/pdf`);
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()['content-type']).toBe('application/pdf');
    expect(pdf.headers()['content-disposition']).toContain(`attachment; filename=orcamento-${original.id}.pdf`);
    const bytes = await pdf.body();
    expect(bytes.subarray(0, 5).toString()).toBe('%PDF-');
    expect(bytes.toString('latin1')).toContain('%%EOF');
    const text = execFileSync('pdftotext', ['-', '-'], { input: bytes, encoding: 'utf8' });
    expect(text).toContain(original.number);
    expect(text).toContain(quoteClient.name);
    expect(text).toContain('Preparação e pintura');
    expect(text).toContain('Pintura das paredes');
    expect(text).toContain('1.500,50');
    expect(text).toContain('Entrada e saldo');

    const materialsPdf = await request.get(`${url}/materials/pdf`);
    expect(materialsPdf.status()).toBe(200);
    expect(materialsPdf.headers()['content-type']).toBe('application/pdf');
    expect(materialsPdf.headers()['content-disposition']).toContain(`attachment; filename=materiais-orcamento-${original.id}.pdf`);
    const materialsBytes = await materialsPdf.body();
    expect(materialsBytes.subarray(0, 5).toString()).toBe('%PDF-');
    const materialsText = execFileSync('pdftotext', ['-', '-'], { input: materialsBytes, encoding: 'utf8' });
    expect(materialsText).toContain('Lista de materiais');
    expect(materialsText).toContain(original.number);
    expect(materialsText).toContain('Nenhum material informado.');

    const read = await request.get(url);
    expect(read.status()).toBe(200);
    expect((await read.json()).data).toEqual(original);
});
