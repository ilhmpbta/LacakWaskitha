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
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { bootstrapEnv, readEnvFile, updateEnvValues } from './envfile.mjs';
import { migrateAndSeed, optimize } from './firstrun.mjs';
import { createSidecarManager } from './sidecars.mjs';
import { envTemplatePath, paths, WEB_HOST, WEB_PORT } from './config.mjs';
import { bootLog } from './logger.mjs';

const gotLock = app.requestSingleInstanceLock();

// Closing the window keeps the app monitoring from the tray, so the normal way
// users "reopen" the app is launching it again while the first instance still
// holds the single-instance lock. The launcher must pull that hidden window up
// instead of exiting silently, otherwise a relaunch looks like the app broke.
let mainWindowRef = null;
let pendingReveal = false;

function revealRunningWindow() {
    bootLog('second-instance signal received; revealing the running window');

    if (mainWindowRef && !mainWindowRef.isDestroyed()) {
        mainWindowRef.show();
        mainWindowRef.focus();

        return;
    }

    pendingReveal = true;
}

const TRAY_ICON =
    'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAYAAABzenr0AAAAO0lEQVR42mNgGAWjYLABdhFBqqBRi+hmkcDORiLRkLMIVxCNWjQCEwOtLRotggahRaNgFIyCUTAK6A0AnxykUY8CB4UAAAAASUVORK5CYII=';

if (!gotLock) {
    app.quit();
} else {
    app.on('second-instance', revealRunningWindow);

    // Tray app: window closes never quit the process once the main window
    // exists (closing it hides to the tray). During bootstrap the progress
    // window is the only window; closing it means the user wants out, so exit
    // instead of leaving an invisible process behind.
    app.on('window-all-closed', () => {
        if (mainWindowRef && !mainWindowRef.isDestroyed()) {
            return;
        }

        app.exit();
    });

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

// The first launch spends a minute on migrations, seeding and optimize with no
// visible window; without this, a slow cold boot reads as a broken app.
function createProgressWindow() {
    const window = new BrowserWindow({
        width: 430,
        height: 170,
        title: 'LacakWaskitha',
        resizable: false,
        minimizable: false,
        maximizable: false,
        show: false,
        webPreferences: {
            preload: fileURLToPath(
                new URL('progress-preload.cjs', import.meta.url),
            ),
            contextIsolation: true,
            nodeIntegration: false,
            sandbox: true,
        },
    });

    void window.loadFile(
        fileURLToPath(new URL('progress.html', import.meta.url)),
    );
    window.once('ready-to-show', () => window.show());

    return window;
}

// /up answers without touching cookies or encryption, so a green /up says
// nothing about the app itself. Probe the real page and treat a server error
// as a startup failure: Laravel’s own “Server Error” page renders in
// the window with no explanation otherwise. Timeouts retry patiently; the
// first request on a cold install compiles Blade views and is far slower.
async function assertAppResponds(filePaths) {
    const deadlineMs = 90000;
    const started = Date.now();

    for (;;) {
        try {
            const response = await httpRequest(
                `http://${WEB_HOST}:${WEB_PORT}/`,
                30000,
            );
            const status = response.statusCode;

            if (status >= 500) {
                throw new Error(
                    `The web server answered / with HTTP ${status}. Laravel's log has the details: ${laravelLogDir(filePaths)}`,
                );
            }

            bootLog(`app responded / with HTTP ${status}`);

            return;
        } catch (error) {
            const isServerError =
                error instanceof Error &&
                error.message.startsWith('The web server answered');

            if (isServerError || Date.now() - started > deadlineMs) {
                if (isServerError) {
                    throw error;
                }

                throw new Error(
                    `The app did not render / within ${deadlineMs / 1000}s — the web server is up but the first page never completed. Check ${laravelLogDir(filePaths)}`,
                );
            }

            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    }
}

function httpRequest(url, timeoutMs = 5000) {
    return new Promise((resolve, reject) => {
        const request = http.get(url, { timeout: timeoutMs }, (response) => {
            response.resume();
            resolve(response);
        });

        request.on('error', reject);
        request.on('timeout', () => request.destroy(new Error('timeout')));
    });
}

function waitForWeb(timeoutMs, fatalError) {
    const started = Date.now();

    return new Promise((resolve, reject) => {
        const attempt = () => {
            httpRequest(`http://${WEB_HOST}:${WEB_PORT}/up`).then(
                (response) => {
                    if (response.statusCode === 200) {
                        resolve();
                        return;
                    }

                    retry();
                },
                () => retry(),
            );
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

function laravelLogDir(filePaths) {
    return path.join(filePaths.appDir, 'storage', 'logs');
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
        <p>Laravel log: <code>${laravelLogDir(filePaths)}</code></p>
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

    await app.whenReady();

    const progressWindow = createProgressWindow();
    const setProgress = (step) => {
        if (!progressWindow.isDestroyed()) {
            progressWindow.webContents.send('progress:update', step);
        }
    };

    // Users can close the progress window mid-boot; every later use must
    // tolerate a destroyed window or the throw would skip the rest of startup.
    const showErrorInProgressWindow = (message) => {
        if (progressWindow.isDestroyed()) {
            return;
        }

        void progressWindow.loadURL(
            `data:text/html,${encodeURIComponent(startupErrorPage(String(message), filePaths))}`,
        );
        progressWindow.show();
    };

    setProgress('Creating environment…');
    const envResult = bootstrapEnv(envTemplatePath(), filePaths.envFile, {
        DATA_DIR: filePaths.base,
    });

    if (envResult.created) {
        bootLog('env created');
    } else {
        if (envResult.repaired) {
            bootLog('env repaired (quoted values with spaces)');
        }

        if (envResult.keyRegenerated) {
            bootLog(
                'APP_KEY was invalid (Laravel needs standard base64 of 32 bytes); generated a new one — sessions and 2FA secrets from before are lost',
            );
        }
    }

    if (!readEnvFile(filePaths.envFile).APP_KEY) {
        throw new Error(`APP_KEY missing from ${filePaths.envFile}`);
    }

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
                    new URL('settings-preload.cjs', import.meta.url),
                ),
                contextIsolation: true,
                nodeIntegration: false,
                sandbox: true,
            },
        });

        settingsWindow.on('closed', () => {
            settingsWindow = null;
        });

        void settingsWindow.loadFile(
            fileURLToPath(new URL('settings.html', import.meta.url)),
        );
    }

    // displayBalloon exists on Windows only; other platforms keep the tray
    // menu as the sole discovery path.
    function showTrayNotice() {
        if (process.platform !== 'win32' || !tray) {
            return;
        }

        bootLog('first-run tray notice shown');

        tray.displayBalloon({
            title: 'LacakWaskitha',
            content:
                'LacakWaskitha is running in the system tray. Close the window to keep monitoring, or click the tray icon to reopen it.',
        });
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
        await migrateAndSeed(setProgress);
        bootLog('migrations and seed finished');
        await optimize(setProgress);
        bootLog('optimize finished');
    } catch (error) {
        bootLog(`bootstrap failed: ${error.stack ?? error}`);
        const message =
            error instanceof Error
                ? (error.stderr ?? error.message)
                : String(error);

        // The progress window is already up: show the failure inside it rather
        // than opening a second window.
        showErrorInProgressWindow(message);

        return;
    }

    void app.whenReady().then(async () => {
        mainWindowRef = mainWindow = new BrowserWindow({
            width: 1360,
            height: 900,
            title: 'LacakWaskitha',
            show: false,
            webPreferences: {
                preload: fileURLToPath(new URL('preload.cjs', import.meta.url)),
                contextIsolation: true,
                nodeIntegration: false,
                sandbox: true,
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
            await assertAppResponds(filePaths);
            await mainWindow.loadURL(`http://${WEB_HOST}:${WEB_PORT}/`);
        } catch (error) {
            bootLog(
                `web never came up: ${error instanceof Error ? error.message : String(error)}`,
            );
            const windows = BrowserWindow.getAllWindows();
            for (const window of windows) {
                void window
                    .loadURL(
                        `data:text/html,${encodeURIComponent(startupErrorPage(error instanceof Error ? error.message : String(error), filePaths))}`,
                    )
                    .catch(() => {});
            }
        }

        mainWindow.show();
        if (!progressWindow.isDestroyed()) {
            progressWindow.close();
        }

        // Genuinely first run: say once where the app goes when the window is
        // closed, because closing hides it to the tray instead of quitting.
        if (envResult.created) {
            showTrayNotice();
        }

        // A relaunch arrived while the window was still bootstrapping; the
        // reveal was deferred until now.
        if (pendingReveal) {
            pendingReveal = false;
            mainWindow.focus();
        }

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

// Settings are stored in .env, so the values have to be read the same way PHP
// and the shell read them: quoted when they contain spaces, decoded back.
function readSettingsFromEnv(envPath) {
    if (!fs.existsSync(envPath)) {
        return { openaiUrl: '', openaiApiKey: '', openaiModel: '' };
    }

    const values = readEnvFile(envPath);

    return {
        openaiUrl: values.OPENAI_URL ?? '',
        openaiApiKey: values.OPENAI_API_KEY ?? '',
        openaiModel: values.OPENAI_MODEL ?? '',
    };
}
