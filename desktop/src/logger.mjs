import fs from 'node:fs';
import path from 'node:path';
import { paths } from './config.mjs';

export function bootLog(message) {
    try {
        const file = path.join(paths().logDir, 'bootstrap.log');

        fs.appendFileSync(file, `[${new Date().toISOString()}] ${message}\n`);
    } catch {
        // logging must never take the app down
    }
}
