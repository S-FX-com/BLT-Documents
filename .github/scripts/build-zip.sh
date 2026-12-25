#!/usr/bin/env bash
#
# Build and verify the distributable plugin zip.
#
# Usage: bash .github/scripts/build-zip.sh <version> [--check-version]
#
#   <version>         Version label used in the zip name (build/blt-documents-<version>.zip).
#   --check-version   Also assert the packaged main file's `Version:` header equals <version>.
#
# The file set is taken from the repo honouring .distignore (see that file for
# the leading-slash anchoring convention). If WP-CLI (`wp`) is on PATH a
# languages/blt-documents.pot is generated into the build tree before zipping;
# otherwise a notice is printed and the build continues without it.
#
# @package Blt_Documents

set -euo pipefail

usage() {
	echo "usage: $0 <version> [--check-version]" >&2
	exit 2
}

if [ "$#" -lt 1 ]; then
	usage
fi

VERSION="$1"
shift

CHECK_VERSION=0
for arg in "$@"; do
	case "$arg" in
		--check-version) CHECK_VERSION=1 ;;
		*) usage ;;
	esac
done

if ! [[ "$VERSION" =~ ^[0-9A-Za-z.+-]+$ ]]; then
	echo "error: invalid version label: ${VERSION}" >&2
	exit 2
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

BUILD_DIR="$ROOT/build"
PKG_DIR="$BUILD_DIR/blt-documents"
ZIP_NAME="blt-documents-${VERSION}.zip"
ZIP_PATH="$BUILD_DIR/$ZIP_NAME"

echo "==> Staging files into ${PKG_DIR}"
rm -rf "$BUILD_DIR"
mkdir -p "$PKG_DIR"
rsync -a --exclude-from=.distignore --exclude=.git --exclude=.github ./ "$PKG_DIR/"

if command -v wp >/dev/null 2>&1; then
	echo "==> Generating languages/blt-documents.pot with WP-CLI"
	mkdir -p "$PKG_DIR/languages"
	wp i18n make-pot "$PKG_DIR" "$PKG_DIR/languages/blt-documents.pot" \
		--slug=blt-documents --domain=blt-documents --exclude=includes/lib
else
	echo "notice: WP-CLI (wp) not on PATH; skipping .pot generation." >&2
fi

echo "==> Creating ${ZIP_PATH}"
(cd "$BUILD_DIR" && zip -rq "$ZIP_NAME" blt-documents)

echo "==> Verifying zip contents"
# Capture the listing once: piping unzip into `grep -q` under pipefail can
# fail spuriously (SIGPIPE on early grep exit), so every check reads a variable.
LIST="$(unzip -Z1 "$ZIP_PATH")"

fail() {
	echo "error: zip verification failed: $1" >&2
	exit 1
}

grep -qx 'blt-documents/blt-documents.php' <<<"$LIST" \
	|| fail 'blt-documents/blt-documents.php missing from zip root folder'

grep -qx 'blt-documents/includes/lib/plugin-update-checker/plugin-update-checker.php' <<<"$LIST" \
	|| fail 'bundled plugin-update-checker missing'

grep -qx 'blt-documents/includes/blt-family/bootstrap.php' <<<"$LIST" \
	|| fail 'includes/blt-family/bootstrap.php missing'

if grep -vq '^blt-documents/' <<<"$LIST"; then
	fail 'zip contains entries outside the blt-documents/ top-level folder'
fi

if grep -Eq '^blt-documents/(tests|tasks|worker|vendor|node_modules)/' <<<"$LIST"; then
	fail 'dev-only directory (tests/tasks/worker/vendor/node_modules) leaked into zip'
fi

if grep -qx 'blt-documents/composer.lock' <<<"$LIST"; then
	fail 'composer.lock leaked into zip'
fi

if [ "$CHECK_VERSION" -eq 1 ]; then
	MAIN="$(unzip -p "$ZIP_PATH" blt-documents/blt-documents.php)"
	grep -Eq "Version:[[:space:]]*${VERSION}([[:space:]]|\$)" <<<"$MAIN" \
		|| fail "packaged Version: header does not equal ${VERSION}"
fi

echo "==> OK: ${ZIP_PATH}"
