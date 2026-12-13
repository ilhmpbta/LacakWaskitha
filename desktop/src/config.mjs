import { app } from 'electron';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const APP_NAME = 'LacakWaskitha';

const repoRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '..',
    '..',
);

export const isPackaged = app.isPackaged;

export function dataDir() {
    if (!isPackaged && process.env.LACAKWASKITHA_DATA_DIR) {
        return process.env.LACAKWASKITHA_DATA_DIR;
    }

    switch (process.platform) {
        case 'win32':
            return path.join(
                process.env.APPDATA ||
                    path.join(os.homedir(), 'AppData', 'Roaming'),
                APP_NAME,
            );
        case 'darwin':
            return path.join(
                os.homedir(),
                'Library',
                'Application Support',
                APP_NAME,
            );
        default:
            return path.join(os.homedir(), '.config', 'lacakwaskitha');
    }
}

export function resourcesRoot() {
    return isPackaged
        ? path.join(process.resourcesPath, 'resources')
        : path.join(repoRoot, 'desktop', 'resources');
}

export function phpBinary() {
    return path.join(
        resourcesRoot(),
        'php',
        process.platform === 'win32' ? 'frankenphp.exe' : 'frankenphp',
    );
}

export function appDir() {
    return path.join(resourcesRoot(), 'app');
}

export function envTemplatePath() {
    if (isPackaged) {
        return path.join(resourcesRoot(), 'env.template');
    }

    return path.join(repoRoot, 'packaging', 'env.template');
}

export function paths() {
    const base = dataDir();

    return {
        base,
        appDir: appDir(),
        envFile: path.join(base, '.env'),
        releaseEnv: path.join(appDir(), '.env'),
        database: path.join(base, 'database.sqlite'),
        logDir: path.join(base, 'logs'),
    };
}

export const WEB_HOST = '127.0.0.1';
export const WEB_PORT = Number(process.env.LACAKWASKITHA_WEB_PORT || 8765);
export const REVERB_HOST = '127.0.0.1';
export const REVERB_PORT = Number(
    process.env.LACAKWASKITHA_REVERB_PORT || 8080,
);
