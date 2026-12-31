import { test, expect } from '@playwright/test';

test.use({
    extraHTTPHeaders: { Accept: 'application/json' },
    storageState: { cookies: [], origins: [] },
    httpCredentials: undefined,
});

test('cobranças Pix exigem autenticação antes de consultar registros ou chamar o Asaas', {
    tag: ['@api', '@integration', '@asaas', '@auth'],
}, async ({ request, baseURL }) => {
    const target = new URL(baseURL);
    expect(['localhost', '127.0.0.1', '[::1]']).toContain(target.hostname);
    expect(target.href).toBe(`${target.origin}/`);

    const prefix = '/api/v1/integrations/asaas/accounts/1';
    const responses = [
        await request.post(`${prefix}/clients/1/payments`, { data: {} }),
        await request.get(`${prefix}/payments/1`),
        await request.get(`${prefix}/payments/1/pix-qr-code`),
    ];
    for (const response of responses) {
        expect(response.status()).toBe(401);
        const body = await response.json();
        expect(body.message).toEqual(expect.any(String));
        expect(body.data).toBeUndefined();
    }
});
