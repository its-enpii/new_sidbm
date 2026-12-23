import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const fixture = path.join(root, 'storage/framework/testing/enstudio-fixture');
const php = process.env.PHP_BINARY || 'php';
const fixtureEnv = {
    ...process.env,
    APP_ENV: 'local',
    APP_URL: 'http://127.0.0.1:47391',
    APP_KEY: 'base64:eZlIBcyZatOUgPCVJxfTGWf/uQioFmDQ906ttBjQu8Y=',
    CACHE_STORE: 'array',
    SESSION_DRIVER: 'cookie',
    QUEUE_CONNECTION: 'sync',
    PLATFORM_DB_DRIVER: 'sqlite',
    PLATFORM_DB_DATABASE: path.join(fixture, 'platform.sqlite'),
    TENANT_DB_DRIVER: 'sqlite',
    TENANT_DB_DATABASE: path.join(fixture, 'tenant.sqlite'),
    RAG_DB_CONNECTION: 'sqlite',
    RAG_DB_DATABASE: path.join(fixture, 'platform.sqlite'),
};

const seed = spawn(php, ['tests/e2e-enstudio/seed-fixture.php'], {
    cwd: root,
    env: fixtureEnv,
    stdio: 'inherit',
});

const seedExit = await new Promise((resolve) => seed.on('exit', (code, signal) => resolve(signal ? 1 : code ?? 1)));
if (seedExit !== 0) {
    process.exit(seedExit);
}

const server = spawn(php, ['-S', '127.0.0.1:47391', '-t', 'public', 'tests/e2e-enstudio/router.php'], {
    cwd: root,
    env: fixtureEnv,
    stdio: 'inherit',
});

const stop = (signal) => {
    if (!server.killed) server.kill(signal);
};
process.on('SIGINT', () => stop('SIGINT'));
process.on('SIGTERM', () => stop('SIGTERM'));

const serverExit = await new Promise((resolve) => server.on('exit', (code, signal) => resolve(signal ? 1 : code ?? 1)));
process.exit(serverExit);
