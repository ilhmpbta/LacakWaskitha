#!/usr/bin/env bash
set -euo pipefail

# Assembles the desktop bundle payload under desktop/resources.
#
# Note: this runs `composer install --no-dev` in the repository itself, so the
# local vendor tree stays dev-free afterwards. Run `composer install` again if
# you need the dev toolchain (pint/phpstan) back.
#   desktop/resources/php/frankenphp(.exe)   bundled PHP runtime
#   desktop/resources/app/                    Laravel payload (no-dev deps + built frontend)
#   desktop/resources/env.template           copied from packaging/env.template
#
# Usage: scripts/package-assets.sh --target mac-arm64|windows-x86_64

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
FRANKENPHP_VERSION="1.14.1"

TARGET=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --target)
            [[ $# -ge 2 ]] || { echo "--target requires a value" >&2; exit 2; }
            TARGET="$2"
            shift 2
            ;;
        *)
            echo "Unknown argument: $1" >&2
            exit 2
            ;;
    esac
done

[[ -n "$TARGET" ]] || { echo "Usage: $0 --target mac-arm64|mac-x86_64|windows-x86_64" >&2; exit 2; }

# FrankenPHP stopped shipping macOS x86_64 binaries after 1.13.1, so the
# Intel target is pinned there while arm64/Windows track the latest release
# (which carries newer security fixes). Override with FRANKENPHP_VERSION.
FRANKENPHP_VERSION_LATEST=1.14.1
FRANKENPHP_VERSION_INTEL=1.13.1
FRANKENPHP_VERSION="${FRANKENPHP_VERSION:-$FRANKENPHP_VERSION_LATEST}"

case "$TARGET" in
    mac-arm64)
        PHP_ASSET="frankenphp-mac-arm64"
        PHP_EXE="frankenphp"
        ;;
    mac-x86_64)
        PHP_ASSET="frankenphp-mac-x86_64"
        PHP_EXE="frankenphp"
        FRANKENPHP_VERSION="${FRANKENPHP_VERSION_INTEL}"
        ;;
    windows-x86_64)
        PHP_ASSET="frankenphp-windows-x86_64.zip"
        PHP_EXE="frankenphp.exe"
        ;;
    *)
        echo "Unsupported target: $TARGET" >&2
        exit 2
        ;;
esac

RESOURCES_DIR="$REPO_ROOT/desktop/resources"
PAYLOAD_DIR="$RESOURCES_DIR/app"
PHP_DIR="$RESOURCES_DIR/php"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

echo "==> Verifying build dependencies"
for command in php composer node npm curl tar unzip; do
    command -v "$command" >/dev/null 2>&1 || { echo "Missing command: $command" >&2; exit 1; }
done

cd "$REPO_ROOT"

echo "==> Installing PHP dependencies (no-dev)"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress

echo "==> Building the frontend for the desktop bundle"
VITE_REVERB_APP_KEY=lacakwaskitha-key \
VITE_REVERB_HOST=127.0.0.1 \
VITE_REVERB_PORT=8080 \
VITE_REVERB_SCHEME=http \
npm ci
VITE_REVERB_APP_KEY=lacakwaskitha-key \
VITE_REVERB_HOST=127.0.0.1 \
VITE_REVERB_PORT=8080 \
VITE_REVERB_SCHEME=http \
npm run build

echo "==> Preparing the payload directory"
rm -rf "$PAYLOAD_DIR"
mkdir -p "$PAYLOAD_DIR"
cp -a \
    app artisan bootstrap config database public resources routes storage vendor \
    composer.json composer.lock .env.example \
    "$PAYLOAD_DIR"/

mkdir -p "$PAYLOAD_DIR/bootstrap/cache" "$PAYLOAD_DIR/storage/logs" "$PAYLOAD_DIR/storage/framework/"{cache,views,sessions}

# The frontend source is not needed at runtime; only built assets are.
rm -rf "$PAYLOAD_DIR/resources/js"

# Never ship compiled caches built on the packaging machine; the desktop app
# rebuilds them on first run.
rm -f "$PAYLOAD_DIR/bootstrap/cache/"*.php
php -r 'file_exists("artisan") || exit(1);'

echo "==> Downloading FrankenPHP ${FRANKENPHP_VERSION} (${TARGET})"
DOWNLOAD_URL="https://github.com/php/frankenphp/releases/download/v${FRANKENPHP_VERSION}/${PHP_ASSET}"
ARCHIVE="$WORK_DIR/$PHP_ASSET"
curl -fsSL "$DOWNLOAD_URL" -o "$ARCHIVE"

rm -rf "$PHP_DIR"
mkdir -p "$PHP_DIR"

if [[ "$PHP_ASSET" == *.zip ]]; then
    unzip -q "$ARCHIVE" -d "$WORK_DIR/php-extracted"
    BINARY_PATH="$(find "$WORK_DIR/php-extracted" -type f -name 'frankenphp*' | head -n 1)"
else
    BINARY_PATH="$ARCHIVE"
fi

[[ -n "$BINARY_PATH" && -f "$BINARY_PATH" ]] || { echo "FrankenPHP binary not found in $PHP_ASSET" >&2; exit 1; }

# curl downloads without the executable bit, and macOS quarantines freshly
# downloaded binaries; both break execution until fixed.
chmod 0755 "$BINARY_PATH"
if command -v xattr >/dev/null 2>&1; then
    xattr -d com.apple.quarantine "$BINARY_PATH" >/dev/null 2>&1 || true
fi

echo "frankenphp: $BINARY_PATH"
"$BINARY_PATH" version || { echo "FrankenPHP binary did not run (wrong architecture for this host?)" >&2; exit 1; }
install -m 0755 "$BINARY_PATH" "$PHP_DIR/$PHP_EXE"

echo "==> Copying the environment template"
cp "$REPO_ROOT/packaging/env.template" "$RESOURCES_DIR/env.template"

echo "==> Payload ready"
du -sh "$RESOURCES_DIR" | awk '{print "bundle size: " $1}'