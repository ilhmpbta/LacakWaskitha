import fs from 'node:fs';
import path from 'node:path';
import { spawnPromise } from './process.mjs';
import { envForChildProcess } from './envfile.mjs';
import { appDir, paths, phpBinary } from './config.mjs';
import { bootLog } from './logger.mjs';

function runArtisan(args, envPath) {
    bootLog(`artisan ${args.join(' ')} ...`);

    return spawnPromise(phpBinary(), ['php-cli', 'artisan', ...args], {
        cwd: appDir(),
        env: envForChildProcess(envPath),
    }).then(
        (result) => {
            bootLog(`artisan ${args.join(' ')} -> ok`);
            return result;
        },
        (error) => {
            bootLog(`artisan ${args.join(' ')} -> FAILED: ${error.message}`);
            throw error;
        },
    );
}

export function ensureFirstRun() {
    const filePaths = paths();

    fs.mkdirSync(filePaths.base, { recursive: true });
    fs.mkdirSync(filePaths.logDir, { recursive: true });
    fs.mkdirSync(path.dirname(filePaths.database), { recursive: true });

    if (!fs.existsSync(filePaths.envFile)) {
        throw new Error(
            `Environment file not found after bootstrap: ${filePaths.envFile}`,
        );
    }

    // Keep a copy of the data-dir .env next to artisan; Laravel loads it from the
    // application root, and copying keeps the data-dir copy the single source of truth.
    fs.copyFileSync(filePaths.envFile, filePaths.releaseEnv);

    // The config cache bakes APP_KEY in, so a repaired key would be ignored
    // until it is rebuilt. php artisan optimize rebuilds it right after the
    // migrations run; artisan itself reads the fresh .env either way.
    const cachedConfig = path.join(
        appDir(),
        'bootstrap',
        'cache',
        'config.php',
    );

    if (fs.existsSync(cachedConfig)) {
        fs.rmSync(cachedConfig, { force: true });
    }

    if (!fs.existsSync(filePaths.database)) {
        fs.closeSync(fs.openSync(filePaths.database, 'a'));
    }
}

export function migrateAndSeed() {
    const filePaths = paths();

    ensureFirstRun();

    return runArtisan(['migrate', '--force'], filePaths.envFile).then(() =>
        runArtisan(['db:seed', '--force'], filePaths.envFile),
    );
}

export function optimize() {
    return runArtisan(['optimize'], paths().envFile);
}
