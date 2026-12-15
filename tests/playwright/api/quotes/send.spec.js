import { test, expect } from '../../fixtures/quotes.js';

test.describe('Link assinado de orçamento', { tag: ['@api', '@quotes'] }, () => {
    test.use({ auth: false });

    test('envia, permite consulta sem login e bloqueia adulteração e mudanças posteriores', async ({ request, authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        const send = await authenticatedRequest.post(`${path}/send`);
        expect(send.status()).toBe(200);
        const sent = await send.json();
        const link = new URL(sent.data.approval_url);
        expect(link.searchParams.has('signature')).toBe(true);
        expect(link.searchParams.get('version')).toBe(String(approvalQuote.versions[0].id));
        expect(Number(link.searchParams.get('expires'))).toBeGreaterThan(Date.now() / 1000);
        expect(Date.parse(sent.data.expires_at)).toBeGreaterThan(Date.now());

        const read = await request.get(link.toString());
        expect(read.status()).toBe(200);
        const version = (await read.json()).data;
        expect(version).toMatchObject({
            id: approvalQuote.versions[0].id, status: 'sent',
            client_snapshot: approvalQuote.versions[0].client_snapshot,
            items: approvalQuote.versions[0].items,
        });
        expect(version).not.toHaveProperty('approval_token_hash');
        expect(version).not.toHaveProperty('versions');

        const unsigned = new URL(link);
        unsigned.searchParams.delete('signature');
        expect((await request.get(unsigned.toString())).status()).toBe(403);
        const altered = new URL(link);
        altered.searchParams.set('version', String(approvalQuote.versions[0].id + 1));
        expect((await request.get(altered.toString())).status()).toBe(403);
        const expiryChanged = new URL(link);
        expiryChanged.searchParams.set('expires', '1');
        expect((await request.get(expiryChanged.toString())).status()).toBe(403);

        expect((await authenticatedRequest.post(`${path}/send`)).status()).toBe(422);
        expect((await authenticatedRequest.patch(path, { data: { total_cents: 1 } })).status()).toBe(422);
        expect((await authenticatedRequest.delete(path)).status()).toBe(422);
        const unchanged = await request.get(link.toString());
        expect(unchanged.status()).toBe(200);
        expect((await unchanged.json()).data).toEqual(version);
        const quote = await authenticatedRequest.get(path);
        expect(quote.status()).toBe(200);
        expect((await quote.json()).data.approved_version_id).toBeNull();
    });

    test('sem autenticação não gera link nem muda o rascunho', async ({ request, authenticatedRequest, approvalQuote }) => {
        const path = `/api/v1/quotes/${approvalQuote.id}`;
        expect((await request.post(`${path}/send`)).status()).toBe(401);
        const read = await authenticatedRequest.get(path);
        expect(read.status()).toBe(200);
        expect((await read.json()).data).toEqual(approvalQuote);
    });
});
