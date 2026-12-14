import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import {
    appDir,
    paths,
    phpBinary,
    REVERB_HOST,
    REVERB_PORT,
    WEB_HOST,
    WEB_PORT,
} from './config.mjs';
import { envForChildProcess } from './envfile.mjs';

const SERVICES = ['web', 'queue', 'reverb'];

export function createSidecarManager(onStatus) {
    const filePaths = paths();
    const children = new Map();
    const restarts = new Map();
    const ready = new Set();
    let stopping = false;
    let fatalError = null;

    function commandFor(service) {
        switch (service) {
            case 'web':
                return [
                    phpBinary(),
                    [
                        'php-server',
                        '--root',
                        path.join(appDir(), 'public'),
                        '--listen',
                        `${WEB_HOST}:${WEB_PORT}`,
                    ],
                ];
            case 'queue':
                return [
                    phpBinary(),
                    [
                        'php-cli',
                        'artisan',
                        'queue:work',
                        '--queue=ingestion,correlation,agents',
                        '--sleep=1',
                        '--tries=3',
                        '--timeout=60',
                    ],
                ];
            case 'reverb':
                return [
                    phpBinary(),
                    [
                        'php-cli',
                        'artisan',
                        'reverb:start',
                        '--host',
                        REVERB_HOST,
                        '--port',
                        String(REVERB_PORT),
                    ],
                ];
            default:
                throw new Error(`Unknown sidecar service: ${service}`);
        }
    }

    function writeLog(service, chunk) {
        const stamp = new Date().toISOString();
        fs.appendFileSync(
            path.join(filePaths.logDir, `${service}.log`),
            `[${stamp}] ${chunk}`.replace(/\n(?=\S)/g, '\n'),
            () => {},
        );
    }

    function status(service, state, extra) {
        onStatus?.({ service, state, ...extra });
    }

    function start(service) {
        const [command, args] = commandFor(service);
        const env = envForChildProcess(filePaths.envFile);

        status(service, 'starting');

        const child = spawn(command, args, {
            cwd: appDir(),
            env,
            stdio: ['ignore', 'pipe', 'pipe'],
            windowsHide: true,
        });

        children.set(service, child);

        child.stdout?.on('data', (chunk) =>
            writeLog(service, chunk.toString()),
        );
        child.stderr?.on('data', (chunk) =>
            writeLog(service, chunk.toString()),
        );

        child.on('error', (error) => {
            writeLog(service, `spawn error: ${error.message}\n`);
            status(service, 'error', { message: error.message });
            if (!stopping && fatalError === null) {
                fatalError = new Error(`${service}: ${error.message}`);
            }
        });

        child.on('close', (code) => {
            children.delete(service);

            if (stopping) {
                return;
            }

            // The embedded PHP server died before it ever became ready — the
            // retries won't fix a bad/missing binary, so report it now.
            if (code !== 0 && !ready.has(service) && fatalError === null) {
                fatalError = new Error(
                    `${service} exited with code ${code} before becoming ready`,
                );
            }

            const attempt = (restarts.get(service) || 0) + 1;
            restarts.set(service, attempt);
            const delay = Math.min(1000 * 2 ** Math.min(attempt, 5), 30000);

            status(service, 'restarting', { code, attempt, retryInMs: delay });
            writeLog(
                service,
                `exited with code ${code}; restarting in ${delay}ms (attempt ${attempt})\n`,
            );

            setTimeout(() => {
                if (!stopping) {
                    start(service);
                }
            }, delay).unref();
        });

        child.on('spawn', () => {
            ready.add(service);
            status(service, 'running', { pid: child.pid });
        });
    }

    return {
        startAll() {
            stopping = false;

            for (const service of SERVICES) {
                start(service);
            }
        },

        async stopAll() {
            stopping = true;

            const pending = [...children.entries()].map(([service, child]) => {
                status(service, 'stopping');

                return new Promise((resolve) => {
                    const timeout = setTimeout(
                        () => child.kill('SIGKILL'),
                        5000,
                    );

                    child.once('close', () => {
                        clearTimeout(timeout);
                        resolve();
                    });
                    child.kill('SIGTERM');
                });
            });

            children.clear();
            await Promise.all(pending);
        },

        statuses() {
            return {
                web: children.has('web'),
                queue: children.has('queue'),
                reverb: children.has('reverb'),
            };
        },

        get fatalError() {
            return fatalError;
        },
    };
}
