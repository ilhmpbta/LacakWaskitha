# LacakWaskitha Desktop

Electron shell that bundles the LacakWaskitha SOC app (Laravel 13 + Vue 3) with its
own PHP runtime, so the app installs and runs on a user's machine with no PHP,
Node, or web server installed by them.

Desktop packaging is a second distribution channel; the server deployment under
`docs/deployment.md` stays supported.

## How it works

```
Electron shell (src/main.mjs)
  ├─ first run: bootstrap .env from packaging/env.template into the data dir,
  │             run migrate + seed (idempotent), artisan optimize
  ├─ sidecars (src/sidecars.mjs, supervised with restart/backoff):
  │    ├─ frankenphp php-server --root <app>/public --listen 127.0.0.1:8765
  │    ├─ frankenphp php-cli artisan queue:work --queue=ingestion,correlation,agents
  │    └─ frankenphp php-cli artisan reverb:start --host 127.0.0.1 --port 8080
  └─ window: http://127.0.0.1:8765
```

- The PHP runtime and the app payload live in `desktop/resources/php` and
  `desktop/resources/app`, assembled by `scripts/package-assets.sh` and shipped
  as extra resources by electron-builder.
- Data lives outside the install: `%APPDATA%\LacakWaskitha` (Windows) and
  `~/Library/Application Support/LacakWaskitha` (macOS). Edit `.env` there to
  change ports, database location, or LLM credentials, then restart the app.
- Closing the window hides it and keeps monitoring in the tray; the tray exposes
  Show, LLM settings, open logs/data folder, and Quit. On first run, and any time
  `OPENAI_API_KEY` is empty, the LLM settings window opens before the main
  window.
- `src/preload.cjs` exposes sidecar status to the renderer on `window.lacakwaskitha`.
  Preload scripts are CommonJS: renderer sandboxes have no ESM context, so an
  ES module preload fails with "Cannot use import statement outside a module".
- Sidecars bind to loopback only. There is no scheduler sidecar: the app
  registers no scheduled commands (`routes/console.php` has none to schedule).
- Reverb runs on `127.0.0.1:8080`; the frontend build bakes in the same values.

## Building

1. Bundle the payload for your platform (run on that platform or cross-compatible):

    ```bash
    scripts/package-assets.sh --target mac-arm64
    scripts/package-assets.sh --target windows-x86_64
    ```

2. Install shell dependencies and build installers:

    ```bash
    cd desktop
    npm install
    npm run dist          # both dmg + pkg (macOS) / nsis (Windows)
    ```

    Windows WebView2: Electron bundles its own Chromium runtime, so the NSIS
    installer has no WebView2 dependency.

## Obtaining builds from CI

`.github/workflows/release.yml` builds the installers on GitHub Actions. Two ways
to get them:

- **Workflow run artifacts (no tag needed):** run the `Release` workflow manually
  (`gh workflow run Release --ref main -f tag=v0.1.0`) and download
  `lacakwaskitha-mac-arm64` / `lacakwaskitha-windows-x86_64` from the run's
  summary (kept 14 days).
- **Draft GitHub Release:** the same run also attaches the installers plus
  `SHA256SUMS.txt` to a draft release with the given tag; publish it when ready.

Pushing a `v*` tag runs the same workflow automatically against that commit.

## Installers

| Platform | Artifact                                   | Signing                                                                                                |
| -------- | ------------------------------------------ | ------------------------------------------------------------------------------------------------------ |
| Windows  | `LacakWaskitha Setup <version>.exe` (NSIS) | unsigned — SmartScreen shows "unknown publisher" until reputation builds; use "More info → Run anyway" |
| macOS    | `LacakWaskitha-<version>-arm64.dmg`        | unsigned — right-click → Open, or `xattr -dr com.apple.quarantine /Applications/LacakWaskitha.app`     |
| macOS    | `LacakWaskitha-<version>-arm64.pkg`        | unsigned — install with `installer -pkg ... -target /`, expect the Gatekeeper prompt                   |
| macOS    | `LacakWaskitha-<version>-x64.dmg` / `.pkg` | unsigned — same flow, for Intel Macs                                                                   |

Both macOS architectures ship. The bundled runtime differs by architecture:
`--target mac-arm64` uses the latest FrankenPHP release, while
`--target mac-x86_64` is pinned to **1.13.1**, the last release that still
publishes a macOS x86_64 binary — so Intel builds lag the arm64/Windows
security fixes until upstream ships them again. `scripts/package-assets.sh`
encodes this and accepts `FRANKENPHP_VERSION` as an override.

Signing/notarization (Apple Developer ID) is deferred; see
`lacakwaskitha-desktop-packaging.md` for the decision record.

## Troubleshooting startup

If the app shows "failed to start":

1. Open `%APPDATA%\LacakWaskitha\logs` (Windows) or
   `~/Library/Application Support/LacakWaskitha/logs` (macOS).
    - `bootstrap.log` — every startup step (env, migrate/seed, optimize, sidecars),
      so you can see how far startup got.
    - `web.log` / `queue.log` / `reverb.log` — the bundled PHP runtime's own output.
    - The error page itself names the failing step and the log paths.
2. Confirm the bundled runtime exists and runs (note the doubled `resources` —
   Electron's own resources directory is already called `resources`, and the
   payload is installed inside it):

    ```powershell
    "$env:LOCALAPPDATA\Programs\LacakWaskitha\resources\resources\php\frankenphp.exe" version
    "$env:LOCALAPPDATA\Programs\LacakWaskitha\resources\resources\php\frankenphp.exe" php-cli artisan --version
    ```

    (run the second one from `...\resources\resources\app`, the app root; it is
    the same thing the app runs on first boot.)

3. On Windows, check Windows Security → Protection history for a blocked
   `frankenphp.exe`, and that no other process holds port 8765
   (`netstat -ano | findstr :8765`). Set `LACAKWASKITHA_WEB_PORT` to a free port
   if it is taken.
4. Include `bootstrap.log` when reporting a startup failure.

### If the window shows "Server Error"

That is Laravel's own 500 page: the web sidecar is up (the `/up` probe passed)
but the app itself threw. The shell now probes `/` after `/up` and swaps this
window for its own error page, but if you are on an older build:

1. Open the Laravel log inside the installed app:
    - macOS: right-click `LacakWaskitha.app` → **Show Package Contents** →
      `Contents/Resources/resources/app/storage/logs/laravel-YYYY-MM-DD.log`
    - Windows: `%LOCALAPPDATA%\Programs\LacakWaskitha\resources\resources\app\storage\logs`
2. The most likely first-run error is `Unsupported cipher or incorrect key
length`, caused by an invalid `APP_KEY`. The desktop app validates and
   repairs `APP_KEY` on every launch, so reinstalling the current build fixes
   it without touching the data folder.
3. `APP_KEY` is regenerated only when it cannot build a Laravel encrypter, so
   the repair never throws away a working key.

### If the LLM settings dialog will not save

The dialog needs its preload bridge to talk to the main process, and preload
scripts must be CommonJS (renderer sandboxes have no ESM context). If a build
shipped an ES module preload, the bridge is missing and the dialog says so
instead of failing silently — install the current build. The credentials
themselves live in `.env` in the data folder and can be edited by hand with
the app stopped.

## V1 scope

- Log ingestion, correlation, incident views, and the ReAct agent run locally.
- LLM credentials come from `OPENAI_API_KEY` / `OPENAI_URL` / `OPENAI_MODEL` in
  the data-dir `.env`; without them the agent's steps fail and incidents stay
  `ANALYZING`.
- Agent remediation is **recommendations-only**: the shipped `.env` sets
  `APP_FIREWALL_ENABLED=false`, so the agent loop does not offer the `block_ip`
  tool at all and instead states which IP should be blocked, for how long, and
  why. The server deployment keeps containment enabled
  (`APP_FIREWALL_ENABLED=true`, the default) and ships its firewall wrapper
  separately.
