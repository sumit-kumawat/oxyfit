#!/usr/bin/env bash
# Build the three OxyFit deployment archives with the same version number:
#   oxyfit-core-<version>.zip    Project core app (no public/, local config or runtime data)
#   oxyfit-public-<version>.zip  Contents of public/ for the product website
#   oxyfit-docs-<version>.zip    Contents of public/docs/ for standalone documentation hosting
#
# Usage: ./scripts/package-release.sh [output-directory]
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/version.txt")"
if [ -z "$VERSION" ]; then
  echo "version.txt is empty." >&2
  exit 1
fi

OUT_DIR="${1:-$ROOT}"
mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"

if ! command -v zip >/dev/null 2>&1; then
  echo "The 'zip' command is required to build release archives." >&2
  exit 1
fi
if ! command -v rsync >/dev/null 2>&1; then
  echo "The 'rsync' command is required to stage release archives." >&2
  exit 1
fi

CORE_ZIP="$OUT_DIR/oxyfit-core-$VERSION.zip"
PUBLIC_ZIP="$OUT_DIR/oxyfit-public-$VERSION.zip"
DOCS_ZIP="$OUT_DIR/oxyfit-docs-$VERSION.zip"
rm -f "$CORE_ZIP" "$PUBLIC_ZIP" "$DOCS_ZIP"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/core" "$TMP/public" "$TMP/docs"

# Project core: production app without the public site/docs (packaged separately),
# local secrets/database files, tests, or runtime uploads/backups content.
rsync -a \
  --exclude='.git' \
  --exclude='.agents' \
  --exclude='public' \
  --exclude='tests' \
  --exclude='*.zip' \
  --exclude='*.sqlite*' \
  --exclude='.DS_Store' \
  --exclude='.env' \
  --exclude='db.json' \
  --exclude='logs' \
  --exclude='node_modules' \
  --exclude='sessions' \
  --exclude='*.log' \
  "$ROOT"/ "$TMP/core"/

# The core app reads the central domain configuration; keep a copy inside config/
# (blocked from HTTP by .htaccess) so the core package is self-contained without public/.
cp "$ROOT/public/_domains.php" "$TMP/core/config/_domains.php"

rm -f \
  "$TMP/core/config/database.php" \
  "$TMP/core/config/app_key.php" \
  "$TMP/core/config/installed.lock" \
  "$TMP/core/config/local_dev_password.txt" \
  "$TMP/core/config/.bootstrap_credentials.json" \
  "$TMP/core/.bootstrap_credentials.json"

if [ -d "$TMP/core/uploads" ]; then
  find "$TMP/core/uploads" -mindepth 1 ! -name '.htaccess' ! -name '.gitkeep' -delete
fi
if [ -d "$TMP/core/backups" ]; then
  find "$TMP/core/backups" -mindepth 1 ! -name '.htaccess' ! -name '.gitkeep' -delete
fi

# Public product website (includes public/docs and central _domains.php).
cp -R "$ROOT/public/." "$TMP/public/"
find "$TMP/public" -name '.DS_Store' -delete

# Standalone documentation folder (docs.oxyfit.org; central domain config travels alongside).
cp -R "$ROOT/public/docs/." "$TMP/docs/"
cp "$ROOT/public/_domains.php" "$TMP/docs/_domains.php"
find "$TMP/docs" -name '.DS_Store' -delete

(cd "$TMP/core" && zip -r -q "$CORE_ZIP" .)
(cd "$TMP/public" && zip -r -q "$PUBLIC_ZIP" .)
(cd "$TMP/docs" && zip -r -q "$DOCS_ZIP" .)

echo "Version: $VERSION"
echo "Created:"
echo "  $CORE_ZIP"
echo "  $PUBLIC_ZIP"
echo "  $DOCS_ZIP"
