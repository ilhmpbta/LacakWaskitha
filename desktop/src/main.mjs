import {
    app,
    BrowserWindow,
    Menu,
    Tray,
    ipcMain,
    nativeImage,
    shell,
} from 'electron';
import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import { fileURLToPath } from 'node:url';
import { bootstrapEnv, updateEnvValues } from './envfile.mjs';
import { migrateAndSeed, optimize } from './firstrun.mjs';
import { createSidecarManager } from './sidecars.mjs';
import { envTemplatePath, paths, WEB_HOST, WEB_PORT } from './config.mjs';
import { bootLog } from './logger.mjs';

const gotLock = app.requestSingleInstanceLock();

const TRAY_ICON =
    'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAYAAABzenr0AAAAO0lEQVR42mNgGAWjYLABdhFBqqBRi+hmkcDORiLRkLMIVxCNWjQCEwOtLRotggahRaNgFIyCUTAK6A0AnxykUY8CB4UAAAAASUVORK5CYII=';

if (!gotLock) {
    app.quit();
} else {
    void run();
}

function canBind(port) {
    return new Promise((resolve) => {
        const server = net.createServer();
        server.once('error', () => resolve(false));
        server.once('listening', () => server.close(() => resolve(true)));
        server.listen(port, WEB_HOST);
    });
}

function waitForWeb(timeoutMs, fatalError) {
    const started = Date.now();

    return new Promise((resolve, reject) => {
        const attempt = () => {
            const request = http.get(
                {
                    host: WEB_HOST,
                    port: WEB_PORT,
                    path: '/up',
                    timeout: 2000,
                },
                (response) => {
                    response.resume();

                    if (response.statusCode === 200) {
                        resolve();
                        return;
                    }

                    retry();
                },
            );

            request.on('error', retry);
            request.on('timeout', () => request.destroy());
        };

        const retry = () => {
            if (fatalError && fatalError()) {
                reject(fatalError());
                return;
            }

            if (Date.now() - started > timeoutMs) {
                reject(
                    new Error(
                        `Timed out waiting for ${WEB_HOST}:${WEB_PORT} to answer /up — check ${WEB_HOST}:${WEB_PORT} and the logs folder`,
                    ),
                );
                return;
            }

            setTimeout(attempt, 500).unref();
        };

        attempt();
    });
}

function startupErrorPage(message, filePaths) {
    return `<!doctype html>
<html lang="en">
    <meta charset="utf-8" />
    <title>LacakWaskitha</title>
    <body style="font-family: sans-serif; padding: 2rem; line-height: 1.5">
        <h1>LacakWaskitha failed to start</h1>
        <pre style="background: #111; color: #eee; padding: 1rem; border-radius: 8px; white-space: pre-wrap">${escapeHtml(message)}</pre>
        <p>Detailed boot log: <code>${filePaths.logDir}/bootstrap.log</code></p>
        <p>Sidecar logs: <code>${filePaths.logDir}</code></p>
        <p>Checks that usually fix this: the runtime binary exists under <code>resources/php</code>, the app was not corrupted during install, and no other program uses port ${WEB_PORT}.</p>
    </body>
</html>`;
}

function escapeHtml(value) {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

async function run() {
    const filePaths = paths();

    fs.mkdirSync(filePaths.base, { recursive: true });
    fs.mkdirSync(filePaths.logDir, { recursive: true });
    bootLog(
        `boot start (platform=${process.platform}, packaged=${app.isPackaged})`,
    );

    if (!(await canBind(WEB_PORT))) {
        const error = new Error(
            `Port ${WEB_HOST}:${WEB_PORT} is already in use — stop the process using it or set LACAKWASKITHA_WEB_PORT`,
        );
        bootLog(error.message);

        void app.whenReady().then(() => {
            const window = new BrowserWindow({
                width: 720,
                height: 420,
                show: false,
            });
            void window
                .loadURL(
                    `data:text/html,${encodeURIComponent(startupErrorPage(error.message, filePaths))}`,
                )
                .catch(() => {});
            window.show();
        });

        return;
    }

    bootLog('port check passed');
    bootstrapEnv(envTemplatePath(), filePaths.envFile, {
        DATA_DIR: filePaths.base,
    });
    bootLog('env ready');

    const manager = createSidecarManager((payload) => {
        for (const window of BrowserWindow.getAllWindows()) {
            window.webContents.send('sidecars:status', payload);
        }
    });

    ipcMain.handle('sidecars:status', () => manager.statuses());
    ipcMain.on('settings:close', () => settingsWindow?.close());
    ipcMain.handle('settings:load', () => {
        const values = readSettingsFromEnv(filePaths.envFile);

        return values;
    });
    ipcMain.handle('settings:save', (_event, values) => {
        updateEnvValues(filePaths.envFile, {
            OPENAI_URL: values.openaiUrl ?? '',
            OPENAI_API_KEY: values.openaiApiKey ?? '',
            OPENAI_MODEL: values.openaiModel ?? '',
        });

        return { saved: true };
    });

    let mainWindow = null;
    let settingsWindow = null;
    let tray = null;

    function showMainWindow() {
        if (mainWindow) {
            mainWindow.show();
            mainWindow.focus();
        }
    }

    function openSettings() {
        if (settingsWindow) {
            settingsWindow.focus();
            return;
        }

        settingsWindow = new BrowserWindow({
            width: 520,
            height: 380,
            title: 'LacakWaskitha — LLM settings',
            parent: mainWindow ?? undefined,
            modal: true,
            resizable: false,
            webPreferences: {
                preload: fileURLToPath(
                    new URL('settings-preload.mjs', import.meta.url),
                ),
                contextIsolation: true,
                nodeIntegration: false,
            },
        });

        settingsWindow.on('closed', () => {
            settingsWindow = null;
        });

        void settingsWindow.loadFile(
            fileURLToPath(new URL('settings.html', import.meta.url)),
        );
    }

    function buildTray() {
        tray = new Tray(nativeImage.createFromDataURL(TRAY_ICON));
        tray.setToolTip('LacakWaskitha');

        tray.on('click', () => showMainWindow());

        tray.setContextMenu(
            Menu.buildFromTemplate([
                { label: 'Show LacakWaskitha', click: showMainWindow },
                { type: 'separator' },
                { label: 'LLM settings…', click: openSettings },
                {
                    label: 'Open logs folder',
                    click: () => shell.openPath(filePaths.logDir),
                },
                {
                    label: 'Open data folder',
                    click: () => shell.openPath(filePaths.base),
                },
                { type: 'separator' },
                {
                    label: 'Quit',
                    click: async () => {
                        await manager.stopAll();
                        app.exit();
                    },
                },
            ]),
        );
    }

    try {
        await migrateAndSeed();
        bootLog('migrations and seed finished');
        await optimize();
        bootLog('optimize finished');
    } catch (error) {
        bootLog(`bootstrap failed: ${error.stack ?? error}`);
        const message =
            error instanceof Error
                ? (error.stderr ?? error.message)
                : String(error);

        void app.whenReady().then(() => {
            const window = new BrowserWindow({
                width: 720,
                height: 420,
                show: false,
            });
            void window.loadURL(
                `data:text/html,${encodeURIComponent(startupErrorPage(String(message), filePaths))}`,
            );
            window.show();
        });

        return;
    }

    void app.whenReady().then(async () => {
        mainWindow = new BrowserWindow({
            width: 1360,
            height: 900,
            title: 'LacakWaskitha',
            show: false,
            webPreferences: {
                preload: fileURLToPath(new URL('preload.mjs', import.meta.url)),
                contextIsolation: true,
                nodeIntegration: false,
            },
        });

        mainWindow.on('close', (event) => {
            if (app.isQuitting) {
                return;
            }

            // Keep monitoring in the tray; closing the window hides it.
            event.preventDefault();
            mainWindow.hide();
        });

        mainWindow.on('closed', () => {
            mainWindow = null;
        });

        buildTray();
        manager.startAll();

        try {
            await waitForWeb(90000, () => manager.fatalError);
            await mainWindow.loadURL(`http://${WEB_HOST}:${WEB_PORT}/`);
        } catch (error) {
            bootLog(
                `web never came up: ${error instanceof Error ? error.message : String(error)}`,
            );
            const windows = BrowserWindow.getAllWindows();
            for (const window of windows) {
                void window.loadURL(
                    `data:text/html,${encodeURIComponent(startupErrorPage(error instanceof Error ? error.message : String(error), filePaths))}`,
                );
            }
        }

        mainWindow.show();

        const settings = readSettingsFromEnv(filePaths.envFile);

        if (!settings.openaiApiKey) {
            openSettings();
        }
    });

    app.on('activate', () => showMainWindow());

    app.on('before-quit', async (event) => {
        if (manager.stopping) {
            return;
        }

        app.isQuitting = true;
        event.preventDefault();
        await manager.stopAll();
        app.exit();
    });
}

function readSettingsFromEnv(envPath) {
    if (!fs.existsSync(envPath)) {
        return { openaiUrl: '', openaiApiKey: '', openaiModel: '' };
    }

    const content = fs.readFileSync(envPath, 'utf8');
    const value = (key) =>
        content.match(new RegExp(`^${key}=(.*)$`, 'm'))?.[1] ?? '';

    return {
        openaiUrl: value('OPENAI_URL'),
        openaiApiKey: value('OPENAI_API_KEY'),
        openaiModel: value('OPENAI_MODEL'),
    };
}
