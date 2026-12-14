import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

export function parseEnvFile(content) {
    const values = {};

    for (const rawLine of content.split(/\r?\n/)) {
        const line = rawLine.trim();

        if (line === '' || line.startsWith('#')) {
            continue;
        }

        const separator = line.indexOf('=');

        if (separator < 0) {
            continue;
        }

        const key = line.slice(0, separator).trim();
        let value = line.slice(separator + 1).trim();

        values[key] = decodeEnvValue(value);
    }

    return values;
}

export function readEnvFile(envPath) {
    return parseEnvFile(fs.readFileSync(envPath, 'utf8'));
}

function randomSecret(bytes) {
    return crypto.randomBytes(bytes).toString('base64url');
}

// Laravel decodes APP_KEY with PHP's base64_decode, which requires standard
// base64 (URL-safe characters are dropped and shorten the key).
export function generateAppKey() {
    return `base64:${crypto.randomBytes(32).toString('base64')}`;
}

export function isValidAppKey(value) {
    if (typeof value !== 'string' || !value.startsWith('base64:')) {
        return false;
    }

    const payload = value.slice(7);

    return (
        /^[A-Za-z0-9+/]+={0,2}$/.test(payload) &&
        Buffer.from(payload, 'base64').length === 32
    );
}

const BARE_VALUE = /^[A-Za-z0-9_./:@%+={}-]+$/;

export function encodeEnvValue(value) {
    const string = String(value);

    if (string !== '' && BARE_VALUE.test(string)) {
        return string;
    }

    // PHP dotenv requires quoting for values with whitespace/special chars;
    // inside double quotes only backslash and double-quote need escaping.
    return `"${string.replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n|\r/g, '\\n')}"`;
}

export function encodeEnvLine(key, value) {
    return `${key}=${encodeEnvValue(value)}`;
}

// Unquote a value written by us: double-quoted values get unescaped back.
function decodeEnvValue(value) {
    if (value.length >= 2 && value.startsWith('"') && value.endsWith('"')) {
        return value.slice(1, -1).replace(/\\(["\\n])/g, (_, char) => {
            if (char === 'n') {
                return '\n';
            }

            return char;
        });
    }

    return value;
}

// Repair a .env written before quoting existed: quote any raw value that
// contains whitespace or a hash so PHP's dotenv parser can read it.
export function repairEnvFile(targetPath) {
    if (!fs.existsSync(targetPath)) {
        return false;
    }

    const lines = fs.readFileSync(targetPath, 'utf8').split(/\r?\n/);
    let changed = false;

    const repaired = lines.map((line) => {
        const match = line.match(/^([A-Z0-9_]+)=(.*)$/);

        if (!match) {
            return line;
        }

        const [, key, rawValue] = match;
        const value = rawValue.trim();

        if (value === '' || (value.startsWith('"') && value.endsWith('"'))) {
            return line;
        }

        if (/[\s#]/.test(rawValue)) {
            changed = true;

            return encodeEnvLine(key, value);
        }

        return line;
    });

    if (changed) {
        fs.writeFileSync(targetPath, `${repaired.join('\n')}`, { mode: 0o600 });
    }

    return changed;
}

export function bootstrapEnv(templatePath, targetPath, substitutions) {
    const result = { created: false, repaired: false, keyRegenerated: false };

    if (fs.existsSync(targetPath)) {
        // Older installs wrote space-containing values unquoted, which PHP's
        // dotenv parser rejects. Repair the file so the app can boot again.
        result.repaired = repairEnvFile(targetPath);
        result.keyRegenerated = ensureValidAppKey(targetPath);

        return result;
    }

    fs.mkdirSync(path.dirname(targetPath), { recursive: true });

    let content = fs.readFileSync(templatePath, 'utf8');

    for (const [key, value] of Object.entries(substitutions)) {
        content = content.replaceAll(`{{${key}}}`, value);
    }

    const values = parseEnvFile(content);

    if (!isValidAppKey(values['APP_KEY'])) {
        values['APP_KEY'] = generateAppKey();
    }

    if (!values['APP_AGENT_SECRET']) {
        values['APP_AGENT_SECRET'] = randomSecret(32);
    }

    const body = Object.entries(values)
        .map(([key, value]) => encodeEnvLine(key, value))
        .join('\n');

    fs.writeFileSync(targetPath, `${body}\n`, { mode: 0o600 });

    result.created = true;

    return result;
}

// A key written by an older build can be URL-safe base64: PHP then decodes it
// to fewer than 32 bytes and Laravel refuses to build its encrypter. Replace
// it — a key that cannot build an encrypter was never usable for either
// sessions or 2FA secrets, so nothing encrypted is lost.
function ensureValidAppKey(targetPath) {
    const values = parseEnvFile(fs.readFileSync(targetPath, 'utf8'));

    if (isValidAppKey(values['APP_KEY'])) {
        return false;
    }

    updateEnvValues(targetPath, { APP_KEY: generateAppKey() });

    return true;
}

export function envForChildProcess(envPath) {
    return { ...process.env, ...readEnvFile(envPath) };
}

export function updateEnvValues(envPath, entries) {
    const lines = fs.existsSync(envPath)
        ? fs.readFileSync(envPath, 'utf8').split(/\r?\n/)
        : [];

    for (const [key, value] of Object.entries(entries)) {
        const pattern = new RegExp(`^${key}=`);
        const next = encodeEnvLine(key, value);
        const index = lines.findIndex((line) => pattern.test(line));

        if (index >= 0) {
            lines[index] = next;
            continue;
        }

        lines.push(next);
    }

    const body = `${lines
        .filter((line) => line !== '' || true)
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')}\n`;
    fs.writeFileSync(envPath, body, { mode: 0o600 });
}
