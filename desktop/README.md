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
- **The Windows payload is not a single binary.** The official Windows
  FrankenPHP release is a zip: `frankenphp.exe` plus its runtime DLLs
  (`php8ts.dll`, pthreadVC3, brotli, `libwatcher-c.dll`, OpenSSL, SQLite,
  libssh2, nghttp2, ICU) and a full `ext/` tree — PHP is not statically linked
  there. `scripts/package-assets.sh` installs the binary, those DLLs, the
  extension DLLs Laravel needs, and a `php.ini` that loads them (the extension
  list mirrors the one in `.github/workflows/release.yml`), then verifies the
  **assembled** payload — version, every required extension, and
  `artisan --version` from the app root — before packaging. Shipping only the
  exe made every spawn die with `STATUS_DLL_NOT_FOUND`
  (`0xC0000135`, surfaced as "exited with code 3221225781"). macOS releases
  are single static binaries and take the unchanged path.
- Data lives outside the install: `%APPDATA%\LacakWaskitha` (Windows) and
  `~/Library/Application Support/LacakWaskitha` (macOS). Edit `.env` there to
  change ports, database location, or LLM credentials, then restart the app.
- Closing the window hides it and keeps monitoring in the tray; the tray exposes
  Show, LLM settings, open logs/data folder, and Quit. On first run, and any time
  `OPENAI_API_KEY` is empty, the LLM settings window opens before the main
  window.
- **Boot progress.** A small progress window covers the first-run bootstrap
  (creating environment → migrations → seeding → optimize → starting services)
  so a cold boot never looks like a dead app, and a bootstrap failure renders
  the error page inside that same window. On a genuinely first run a single tray
  balloon explains that closing the window keeps monitoring in the tray;
  existing installs do not see it again.
- **The first launch takes 1–3 minutes** (migrations, seed, optimize, plus
  Windows Defender's first scan of the freshly written runtime); later launches
  take seconds. Do not cancel it. Closing the progress window mid-boot exits
  cleanly — relaunch and it resumes, because migrations are idempotent.
- **Relaunching while the app is running brings the hidden window back**
  (the launcher signals the running instance instead of exiting silently).
  Before that fix, reopening from the Start menu looked like the app refused
  to start.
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
  against the branch you want to ship
  (`gh workflow run Release --ref fix/desktop-startup-diagnostics -f tag=v0.1.0`)
  and download `lacakwaskitha-mac-arm64` / `lacakwaskitha-windows-x86_64` from
  the run's summary (kept 14 days). Re-running with the **same tag refreshes
  the draft release's artifacts in place** (`gh release create … || gh release
view`, then `--clobber` uploads) — the way a fix lands in an unpublished
  draft without bumping the version.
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

Two historical failures are worth recognizing, because their exit codes look
nothing like their meaning:

- **`exited with code 3221225781`** (`0xC0000135`, STATUS_DLL_NOT_FOUND): the
  payload shipped only `frankenphp.exe` without its runtime DLLs (Windows
  builds are dynamically linked — see "How it works" above). Current builds
  verify the assembled payload at packaging time, so this should not recur;
  if you see it, the install is incomplete or the payload script changed.
- **A long silent first boot** used to read as a hang. The progress window now
  narrates the steps, and the shell probes `/` with retries, because the first
  page render on a cold install compiles Blade views and can exceed a warm
  request's timing by an order of magnitude.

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
