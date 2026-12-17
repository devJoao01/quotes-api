import { randomInt, randomUUID } from 'node:crypto';
import { test as base, expect } from '@playwright/test';
import { testDatabase } from '../support/database.js';

export function makeClientData() {
    const identifier = randomUUID();
    let document;

    do {
        document = randomInt(0, 1_000_000_000).toString().padStart(9, '0');
    } while (/^(\d)\1+$/.test(document));

    for (let length = 9; length <= 10; length++) {
        const sum = [...document].reduce((total, digit, index) => total + Number(digit) * (length + 1 - index), 0);
        document += ((sum * 10) % 11) % 10;
    }

    return {
        name: `E2E Client ${identifier}`,
        document,
        email: `e2e-${identifier}@example.test`,
        phone: '41999991234',
        address: 'Rua de Teste, 123, Curitiba - PR',
    };
}

function assertLocalEnvironment(baseURL) {
    const target = new URL(baseURL);
    if (!['localhost', '127.0.0.1', '[::1]'].includes(target.hostname)) {
        throw new Error('Esta suíte cria e exclui dados e está limitada ao ambiente localhost.');
    }
}

export async function listClients(request) {
    const clients = [];
    const visited = new Set();
    let path = '/api/v1/clients?per_page=100';

    while (path) {
        if (visited.has(path)) {
            throw new Error('A paginação de clientes repetiu uma página.');
        }
        visited.add(path);
        const response = await request.get(path);
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(Array.isArray(body.data)).toBe(true);
        clients.push(...body.data);
        const next = body.links.next ? new URL(body.links.next) : null;
        path = next ? `${next.pathname}${next.search}` : null;
    }

    return clients;
}

function requestHeaders(headers = {}, token) {
    const result = Object.fromEntries(Object.entries(headers)
        .filter(([name]) => !['authorization', 'cookie'].includes(name.toLowerCase())));

    return token ? { ...result, Authorization: `Bearer ${token}` } : result;
}

export const test = base.extend({
    auth: [true, { option: true }],

    _testEnvironment: [async ({}, use, workerInfo) => {
        const { baseURL } = workerInfo.project.use;
        assertLocalEnvironment(baseURL);
        testDatabase('inventory', {}, baseURL);
        await use(new URL(baseURL).href);
    }, { scope: 'worker' }],

    apiToken: [async ({ playwright, _testEnvironment }, use, workerInfo) => {
        const { baseURL, extraHTTPHeaders } = workerInfo.project.use;
        assertLocalEnvironment(baseURL);

        let token = process.env.PLAYWRIGHT_API_TOKEN?.trim();
        const email = process.env.PLAYWRIGHT_EMAIL;
        const password = process.env.PLAYWRIGHT_PASSWORD;
        if (!token && (!email || !password)) {
            throw new Error('Defina PLAYWRIGHT_API_TOKEN ou PLAYWRIGHT_EMAIL e PLAYWRIGHT_PASSWORD de uma conta exclusiva de testes.');
        }

        const authentication = await playwright.request.newContext({
            baseURL,
            extraHTTPHeaders: requestHeaders(extraHTTPHeaders),
            storageState: { cookies: [], origins: [] },
            httpCredentials: undefined,
            maxRedirects: 0,
        });
        let ownsToken = false;

        try {
            if (!token) {
                const login = await authentication.post('/api/v1/auth/login', { data: { email, password } });
                expect(login.status(), 'Login da conta exclusiva de testes').toBe(200);
                token = (await login.json()).token;
                expect(typeof token).toBe('string');
                expect(token.length).toBeGreaterThan(0);
                ownsToken = true;
            }

            const me = await authentication.get('/api/v1/auth/me', {
                headers: { Authorization: `Bearer ${token}` },
            });
            expect(me.status(), 'Token de testes deve acessar /auth/me').toBe(200);
            await use(token);
        } finally {
            try {
                if (ownsToken) {
                    const logout = await authentication.post('/api/v1/auth/logout', {
                        headers: { Authorization: `Bearer ${token}` },
                    });
                    expect(logout.status(), 'Revogar somente o token emitido pela fixture').toBe(200);
                }
            } finally {
                await authentication.dispose();
            }
        }
    }, { scope: 'worker' }],

    _localEnvironment: [async ({ baseURL, _testEnvironment }, use) => {
        assertLocalEnvironment(baseURL);
        if (new URL(baseURL).href !== _testEnvironment) {
            throw new Error('A origem HTTP do teste deve corresponder ao ambiente validado pelo worker.');
        }
        await use();
    }, { auto: true }],

    extraHTTPHeaders: async ({ extraHTTPHeaders, auth, apiToken }, use) => {
        await use(requestHeaders(extraHTTPHeaders, auth ? apiToken : undefined));
    },

    storageState: async ({ storageState, auth }, use) => {
        await use(auth ? storageState : { cookies: [], origins: [] });
    },

    httpCredentials: async ({ httpCredentials, auth }, use) => {
        await use(auth ? httpCredentials : undefined);
    },

    request: async ({ playwright, baseURL, extraHTTPHeaders, storageState, httpCredentials, _localEnvironment }, use) => {
        assertLocalEnvironment(baseURL);
        const context = await playwright.request.newContext({
            baseURL,
            extraHTTPHeaders,
            storageState,
            httpCredentials,
            maxRedirects: 0,
        });

        try {
            await use(context);
        } finally {
            await context.dispose();
        }
    },

    authenticatedRequest: async ({ request, auth, playwright, baseURL, extraHTTPHeaders, apiToken }, use) => {
        if (auth) {
            await use(request);
            return;
        }

        const authenticated = await playwright.request.newContext({
            baseURL,
            extraHTTPHeaders: requestHeaders(extraHTTPHeaders, apiToken),
            storageState: { cookies: [], origins: [] },
            httpCredentials: undefined,
            maxRedirects: 0,
        });

        try {
            await use(authenticated);
        } finally {
            await authenticated.dispose();
        }
    },

    clients: async ({ authenticatedRequest }, use) => {
        const ownedClients = new Map();

        async function submit(payload, { request = authenticatedRequest } = {}) {
            const response = await request.post('/api/v1/clients', { data: payload });
            const body = await response.json();
            const client = body.data;

            if (Number.isSafeInteger(client?.id)) {
                const hasMarker = payload.name?.startsWith('E2E');
                const expectedDocument = typeof payload.document === 'string'
                    ? payload.document.trim().toUpperCase().replace(/[./-]/g, '')
                    : payload.document;
                if (!hasMarker || client.id < 1 || client.name !== payload.name
                    || (payload.document !== undefined && client.document !== expectedDocument)) {
                    throw new Error('A resposta não corresponde ao cliente temporário enviado por este teste.');
                }

                ownedClients.set(client.id, client.created_at);
            }

            return { response, body };
        }

        async function create(overrides = {}) {
            const { response, body } = await submit({ ...makeClientData(), ...overrides });
            expect(response.status()).toBe(201);

            return body.data;
        }

        try {
            await use({ create, submit });
        } finally {
            const errors = [];

            for (const [id, createdAt] of ownedClients) {
                try {
                    const existing = await authenticatedRequest.get(`/api/v1/clients/${id}`);
                    if (existing.status() === 404) {
                        continue;
                    }

                    expect(existing.status()).toBe(200);
                    expect((await existing.json()).data.created_at).toBe(createdAt);
                    const deleted = await authenticatedRequest.delete(`/api/v1/clients/${id}`);
                    expect(deleted.status()).toBe(200);
                    expect((await authenticatedRequest.get(`/api/v1/clients/${id}`)).status()).toBe(404);
                } catch (error) {
                    errors.push(error);
                }
            }

            if (errors.length > 0) {
                throw new AggregateError(errors, 'Falha ao remover clientes temporários do teste.');
            }
        }
    },
});

export { expect };
