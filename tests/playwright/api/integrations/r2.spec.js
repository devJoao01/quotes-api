import { createHash, randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { testStorage } from '../../support/storage.js';

test.describe('armazenamento R2 real', () => {
    test.skip(process.env.PLAYWRIGHT_REAL_R2 !== 'true',
        'Integração externa desativada. Defina PLAYWRIGHT_REAL_R2=true para testar o bucket de desenvolvimento.');

    test('envia imagem pelo adapter Laravel, valida acesso privado e remove o objeto do R2', {
        tag: ['@api', '@integration', '@storage', '@r2', '@real-storage'],
    }, async ({ playwright, baseURL }) => {
        test.setTimeout(180_000);

        const runId = randomUUID();
        const imageBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE1sAAAAASUVORK5CYII=';
        const expectedImage = Buffer.from(imageBase64, 'base64');
        const expectedHash = createHash('sha256').update(expectedImage).digest('hex');
        const external = await playwright.request.newContext({
            extraHTTPHeaders: {},
            maxRedirects: 0,
            timeout: 15_000,
        });
        const support = (operation, data = {}) => testStorage(operation, { ...data, runId }, baseURL);
        const fetchObject = async url => {
            try {
                return await external.get(url);
            } catch {
                throw new Error('Falha na requisição HTTPS ao R2; URL assinada omitida.');
            }
        };

        try {
            let uploaded;
            await test.step('upload e leitura reais pela integração Laravel', async () => {
                uploaded = await support('upload', { imageBase64 });
                expect(uploaded.key).toMatch(new RegExp(`^playwright/r2/${runId}/[A-Za-z0-9]{40}\\.png$`));
                expect(await support('read', { key: uploaded.key })).toEqual({ exists: true, sha256: expectedHash });
            });

            const signed = new URL(uploaded.signed_url);
            expect(signed.protocol).toBe('https:');
            expect(signed.hostname.endsWith('.r2.cloudflarestorage.com')).toBe(true);
            expect(signed.searchParams.has('X-Amz-Signature')).toBe(true);

            await test.step('URL temporária permite consultar a imagem original', async () => {
                const response = await fetchObject(signed.toString());
                expect(response.status()).toBe(200);
                expect(response.headers()['content-type']).toContain('image/png');
                expect((await response.body()).equals(expectedImage)).toBe(true);
            });

            await test.step('acesso sem assinatura e assinatura adulterada são negados', async () => {
                const unsigned = new URL(signed);
                unsigned.search = '';
                const unsignedResponse = await fetchObject(unsigned.toString());
                expect([400, 403]).toContain(unsignedResponse.status());

                const tampered = new URL(signed);
                tampered.searchParams.set('X-Amz-Signature', '0'.repeat(64));
                expect((await fetchObject(tampered.toString())).status()).toBe(403);
            });

            await test.step('exclusão real revoga o acesso ao objeto', async () => {
                expect(await support('delete', { key: uploaded.key })).toEqual({ exists: false });
                expect((await fetchObject(signed.toString())).status()).toBe(404);
            });
        } finally {
            try {
                const cleanup = await support('cleanup');
                expect(cleanup.remaining, 'O prefixo desta execução deve ficar vazio no R2.').toBe(0);
            } finally {
                await external.dispose();
            }
        }
    });
});
