import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, openSync } from 'node:fs';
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

if (!existsSync(path.join(root, 'public/build/manifest.json'))) {
    const build = spawnSync('npm', ['run', 'build'], {
        cwd: root,
        env: fixtureEnv,
        stdio: 'inherit',
    });
    if (build.error) console.error(build.error);
    if (build.status !== 0) process.exit(build.status ?? 1);
}

mkdirSync(path.join(root, 'storage/logs'), { recursive: true });
const log = openSync(path.join(root, 'storage/logs/enstudio-fixture.log'), 'a');
let child;
const stop = () => {
    if (child && !child.killed) child.kill('SIGKILL');
};
process.on('exit', stop);
process.on('SIGINT', () => process.exit(130));
process.on('SIGTERM', () => process.exit(143));

const waitForExit = (process) => new Promise((resolve) => {
    process.on('error', (error) => {
        console.error(error);
        resolve(1);
    });
    process.on('exit', (code, signal) => resolve(signal ? 1 : code ?? 1));
});

child = spawn(php, ['tests/e2e-enstudio/seed-fixture.php'], {
    cwd: root,
    env: fixtureEnv,
    stdio: ['ignore', log, log],
});

const seedExit = await waitForExit(child);
if (seedExit !== 0) {
    process.exit(seedExit);
}

child = spawn(php, ['-S', '127.0.0.1:47391', '-t', 'public', 'tests/e2e-enstudio/router.php'], {
    cwd: root,
    env: fixtureEnv,
    stdio: ['ignore', log, log],
});

const serverExit = await waitForExit(child);
process.exit(serverExit);
