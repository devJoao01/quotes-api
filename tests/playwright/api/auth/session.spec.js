import { randomUUID } from 'node:crypto';
import { test as base, expect } from '@playwright/test';
import { testDatabase } from '../../support/database.js';

const test = base.extend({
    ownedUser: async ({ baseURL }, use) => {
        const password = randomUUID() + randomUUID();
        const identity = testDatabase('provision-user', { runId: randomUUID(), password }, baseURL);

        try {
            await use({
                id: identity.id, email: `playwright-${identity.runId}@example.test`, password,
            });
        } finally {
            testDatabase('cleanup-user', {
                id: identity.id, runId: identity.runId, created_at: identity.created_at,
            }, baseURL);
        }
    },
});

test.use({
    extraHTTPHeaders: { Accept: 'application/json' },
    storageState: { cookies: [], origins: [] },
    httpCredentials: undefined,
});

test('login permite consultar o perfil e logout revoga o token', { tag: ['@api', '@auth', '@e2e'] }, async ({ request, ownedUser }) => {
    const login = await request.post('/api/v1/auth/login', {
        data: { email: ownedUser.email, password: ownedUser.password },
    });
    expect(login.status()).toBe(200);
    const body = await login.json();
    expect(body.data).toMatchObject({ id: ownedUser.id, email: ownedUser.email });
    expect(body.data).not.toHaveProperty('password');
    expect(typeof body.token).toBe('string');
    expect(body.token.length).toBeGreaterThan(0);
    const headers = { Authorization: `Bearer ${body.token}` };

    const me = await request.get('/api/v1/auth/me', { headers });
    expect(me.status()).toBe(200);
    expect((await me.json()).data).toMatchObject({ id: ownedUser.id, email: ownedUser.email });

    expect((await request.post('/api/v1/auth/logout', { headers })).status()).toBe(200);
    expect((await request.get('/api/v1/auth/me', { headers })).status()).toBe(401);
    expect((await request.post('/api/v1/auth/logout', { headers })).status()).toBe(401);
});

test('senha incorreta e campos vazios não autenticam', { tag: ['@api', '@auth'] }, async ({ request, ownedUser }) => {
    const invalid = await request.post('/api/v1/auth/login', {
        data: { email: ownedUser.email, password: randomUUID() },
    });
    expect(invalid.status()).toBe(401);
    expect(await invalid.json()).not.toHaveProperty('token');

    const empty = await request.post('/api/v1/auth/login', { data: {} });
    expect(empty.status()).toBe(422);
    const errors = (await empty.json()).errors;
    expect(errors).toHaveProperty('email');
    expect(errors).toHaveProperty('password');
    expect((await request.get('/api/v1/auth/me')).status()).toBe(401);
});
