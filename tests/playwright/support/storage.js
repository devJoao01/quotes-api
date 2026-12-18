import { execFile } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const projectDirectory = fileURLToPath(new URL('../../../', import.meta.url));

export async function testStorage(operation, data = {}, baseURL = 'http://localhost:8082') {
    if (process.env.PLAYWRIGHT_REAL_R2 !== 'true') {
        throw new Error('O teste externo R2 exige PLAYWRIGHT_REAL_R2=true.');
    }

    const target = new URL(baseURL);
    if (!['http:', 'https:'].includes(target.protocol)
        || !['localhost', '127.0.0.1', '[::1]'].includes(target.hostname)
        || target.username || target.password || target.search || target.hash
        || target.pathname !== '/') {
        throw new Error('O suporte R2 dos testes exige a origem local do projeto.');
    }

    const args = [
        '--host', 'unix:///var/run/docker.sock', 'compose',
        '--file', 'docker-compose.yml', '--project-name', 'service-quotes-api',
        '--env-file', '.env', 'exec', '-T', '--env', 'PLAYWRIGHT_REAL_R2=true',
        'app', 'php', 'tests/playwright/support/storage.php',
    ];

    try {
        const output = await new Promise((resolve, reject) => {
            const child = execFile('docker', args, {
                cwd: projectDirectory,
                env: Object.fromEntries(Object.entries(process.env)
                    .filter(([name]) => !/^(DOCKER_|COMPOSE_)/.test(name))),
                encoding: 'utf8',
                timeout: 60_000,
                maxBuffer: 65_536,
            }, (error, stdout) => {
                if (error) {
                    reject(new Error('Falha no suporte R2.'));
                } else {
                    resolve(stdout);
                }
            });
            child.stdin.on('error', () => {});
            child.stdin.end(JSON.stringify({ ...data, operation, baseURL: target.origin }));
        });

        return JSON.parse(output);
    } catch {
        throw new Error(`Falha na operação de suporte R2: ${operation}. Saída omitida para proteger credenciais.`);
    }
}
