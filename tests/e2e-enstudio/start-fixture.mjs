import { spawn, spawnSync } from 'node:child_process';
import { appendFileSync, existsSync, mkdirSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const fixture = path.join(root, 'storage/framework/testing/enstudio-fixture');
const php = process.env.PHP_BINARY || 'php';
const port = process.env.ENSTUDIO_FIXTURE_PORT || '47391';
const fixtureEnv = {
    PATH: process.env.PATH || '',
    HOME: process.env.HOME || '',
    TMPDIR: process.env.TMPDIR || '',
    LANG: process.env.LANG || '',
    APP_ENV: 'local',
    APP_DEBUG: 'true',
    APP_URL: `http://127.0.0.1:${port}`,
    APP_KEY: 'base64:eZlIBcyZatOUgPCVJxfTGWf/uQioFmDQ906ttBjQu8Y=',
    APP_LOCALE: 'id',
    APP_TIMEZONE: 'Asia/Jakarta',
    DB_CONNECTION: 'platform',
    DB_DATABASE: path.join(fixture, 'platform.sqlite'),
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

rmSync(path.join(root, 'public/hot'), { force: true });

if (!existsSync(path.join(root, 'public/build/manifest.json'))) {
    console.error('[fixture] building frontend');
    const vite = path.join(root, 'node_modules/vite/bin/vite.js');
    if (!existsSync(vite)) {
        console.error(`[fixture] missing Vite dependency: ${vite}`);
        process.exit(1);
    }
    const build = spawnSync(process.execPath, [vite, 'build'], {
        cwd: root,
        env: fixtureEnv,
        stdio: ['ignore', 'pipe', 'pipe'],
        maxBuffer: 64 * 1024 * 1024,
    });
    if (build.stdout) process.stderr.write(build.stdout);
    if (build.stderr) process.stderr.write(build.stderr);
    if (build.error) console.error(`[fixture] build error: ${build.error.message}`);
    if (build.status !== 0) {
        console.error(`[fixture] build exited with code ${build.status ?? 1}`);
        process.exit(build.status ?? 1);
    }
}

mkdirSync(path.join(root, 'storage/logs'), { recursive: true });
const logPath = path.join(root, 'storage/logs/enstudio-fixture.log');
let child;
const stop = () => {
    if (child && child.pid && !child.killed) {
        try {
            process.kill(-child.pid, 'SIGKILL');
        } catch {
            child.kill('SIGKILL');
        }
    }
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

const stdio = (label) => {
    const report = (chunk) => {
        const text = chunk.toString();
        process.stderr.write(`[fixture:${label}] ${text}`);
        appendFileSync(logPath, `[fixture:${label}] ${text}`);
    };
    return report;
};

child = spawn(php, ['tests/e2e-enstudio/seed-fixture.php'], {
    cwd: root,
    env: fixtureEnv,
    detached: true,
    stdio: ['ignore', 'pipe', 'pipe'],
});
child.stdout.on('data', stdio('seed'));
child.stderr.on('data', stdio('seed'));

const seedExit = await waitForExit(child);
console.error(`[fixture] seed exited with code ${seedExit}`);
if (seedExit !== 0) {
    process.exit(seedExit);
}

child = spawn(php, ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/e2e-enstudio/router.php'], {
    cwd: root,
    env: fixtureEnv,
    detached: true,
    stdio: ['ignore', 'pipe', 'pipe'],
});
child.stdout.on('data', stdio('server'));
child.stderr.on('data', stdio('server'));

const serverExit = await waitForExit(child);
console.error(`[fixture] server exited with code ${serverExit}`);
process.exit(serverExit);
