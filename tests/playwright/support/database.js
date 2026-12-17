import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const projectDirectory = fileURLToPath(new URL('../../../', import.meta.url));

export function testDatabase(operation, data = {}, baseURL = 'http://localhost:8082') {
    const target = new URL(baseURL);
    if (!['localhost', '127.0.0.1', '[::1]'].includes(target.hostname)
        || target.username || target.password || target.search || target.hash
        || target.pathname !== '/') {
        throw new Error('O suporte de banco dos testes exige a origem local do projeto.');
    }

    try {
        const args = [
            '--host', 'unix:///var/run/docker.sock', 'compose',
            '--file', 'docker-compose.yml', '--project-name', 'service-quotes-api',
            '--env-file', '.env', 'exec', '-T', 'app', 'php', 'tests/playwright/support/database.php',
        ];
        for (const name of ['PLAYWRIGHT_REAL_WHATSAPP_SEND', 'PLAYWRIGHT_WHATSAPP_TEST_RECIPIENT']) {
            if (process.env[name]) {
                args.splice(-4, 0, '--env', `${name}=${process.env[name]}`);
            }
        }

        const output = execFileSync('docker', args, {
            cwd: projectDirectory,
            env: Object.fromEntries(Object.entries(process.env)
                .filter(([name]) => !/^(DOCKER_|COMPOSE_)/.test(name))),
            input: JSON.stringify({ ...data, operation, baseURL: target.origin }),
            encoding: 'utf8',
            timeout: 20_000,
            stdio: ['pipe', 'pipe', 'pipe'],
        });

        return JSON.parse(output);
    } catch {
        throw new Error(`Falha na operação de suporte de testes: ${operation}. Saída omitida para proteger credenciais.`);
    }
}
