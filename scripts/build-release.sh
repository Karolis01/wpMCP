#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Reproducible release build.
#
#   scripts/build-release.sh [outdir]      (default outdir: dist/)
#
# Builds two packages of the same code from the kapp-mcp/ source folder, each with a
# .sha256 file ("<sha256>  <zip>", check with: shasum -a 256 -c <file>):
#   guarded-mcp-<version>.zip  root folder guarded-mcp/, main file guarded-mcp.php
#                              (new installs; the WordPress.org-style package)
#   wpMCP-<version>.zip        root folder kapp-mcp/, main file kapp-mcp.php
#                              (updates an existing GitHub install in place)
# The packages differ only in the folder name and the main file name.
#
# Determinism: entries are sorted, every timestamp is SOURCE_DATE_EPOCH, files are
# 0644 and directories 0755, there are no extra fields or comments, and the writer
# (scripts/ci/zip-tool.php) needs only ext-zlib in the pinned PHP 8.2 image. The
# script builds each ZIP twice, the second time from a copy whose mtimes and modes
# are deliberately perturbed, and fails unless both are byte-identical. It then
# checks the ZIP contents against the staged tree (zip-tool.php verify).
#
# SOURCE_DATE_EPOCH: set it explicitly, or it defaults to the commit time of the
# last commit that touched kapp-mcp/ (needs a git checkout). Docker is required.
set -euo pipefail
source "$(dirname "$0")/ci/lib.sh"

kapp_header "Reproducible release build"
kapp_require_docker
cd "$KAPP_REPO"

src=kapp-mcp
version="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$src/kapp-mcp.php" | head -1)"
[[ -n "$version" ]] || { echo "FAIL: no Version header in $src/kapp-mcp.php"; exit 1; }
out="${1:-dist}"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
img="$(kapp_image php82)"
echo "version: $version"
echo "image:   $img"

if [[ -n "${SOURCE_DATE_EPOCH:-}" ]]; then
	epoch="$SOURCE_DATE_EPOCH"
elif git -C "$KAPP_REPO" rev-parse --git-dir >/dev/null 2>&1 && git -C "$KAPP_REPO" log -1 --format=%ct -- "$src" 2>/dev/null | grep -q .; then
	epoch="$(git -C "$KAPP_REPO" log -1 --format=%ct -- "$src")"
else
	echo "FAIL: set SOURCE_DATE_EPOCH (no git history available to derive it)"
	exit 1
fi
[[ "$epoch" =~ ^[0-9]+$ ]] || { echo "FAIL: SOURCE_DATE_EPOCH is not a number"; exit 1; }
echo "SOURCE_DATE_EPOCH: $epoch ($(date -u -r "$epoch" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -d "@$epoch" +%Y-%m-%dT%H:%M:%SZ))"

# Under the repository (gitignored build/) so Docker bind mounts also work with VM-based runtimes.
mkdir -p "$KAPP_REPO/build"
work="$(mktemp -d "$KAPP_REPO/build/release.XXXXXX")"
trap 'chmod -R u+w "$work" 2>/dev/null || true; rm -rf "$work"' EXIT

# The source file list: tracked files in a git checkout, otherwise every regular file
# (minus .DS_Store). The same list feeds every staging copy.
list="$work/files.txt"
if git -C "$KAPP_REPO" ls-files --error-unmatch "$src/kapp-mcp.php" >/dev/null 2>&1; then
	git -C "$KAPP_REPO" ls-files "$src" | LC_ALL=C sort >"$list"
else
	find "$src" -type f ! -name .DS_Store | LC_ALL=C sort >"$list"
fi
echo "source files: $(wc -l <"$list" | tr -d ' ')"

ztool() { # args : runs zip-tool.php in the pinned image, no network
	kapp_docker_run "$img" -v "$work:/work" -- php scripts/ci/zip-tool.php "$@"
}

# stage <dir> <top>: copy the source into <dir>/<top>/, main file renamed to <top>.php.
stage() {
	mkdir -p "$1"
	tar -cf - -T "$list" | tar -xf - -C "$1"
	if [[ "$2" != "$src" ]]; then
		mv "$1/$src" "$1/$2"
		mv "$1/$2/kapp-mcp.php" "$1/$2/$2.php"
	fi
}

# package <top> <zip base name>
package() {
	local top="$1" name="$2" w="$work/$1" h1 h2
	echo
	echo "== $name.zip (folder $top/, main file $top/$top.php)"
	stage "$w/s1" "$top"
	stage "$w/s2" "$top"
	# Perturb the second staging tree: other mtimes and modes must not leak into the ZIP.
	find "$w/s2" -type f -exec chmod 0600 {} + -exec touch -t 202001020304 {} +
	find "$w/s2" -type d -exec chmod 0700 {} +
	mkdir -p "$w/out"
	ztool build "/work/$top/s1" "$top" "/work/$top/out/$name.zip" "$epoch"
	chmod -R u+w "$w/s2"
	ztool build "/work/$top/s2" "$top" "/work/$top/out/$name.second.zip" "$epoch"

	h1="$(shasum -a 256 "$w/out/$name.zip" | cut -d' ' -f1)"
	h2="$(shasum -a 256 "$w/out/$name.second.zip" | cut -d' ' -f1)"
	echo "sha256 (digest first, then file):"
	echo "  $h1  $name.zip (build 1)"
	echo "  $h2  $name.zip (build 2, perturbed mtimes and modes)"
	if [[ "$h1" != "$h2" ]]; then
		echo "DETERMINISM: FAIL (the two builds differ)"
		exit 1
	fi
	echo "DETERMINISM: PASS (two builds are byte-identical)"

	echo "-- contents check"
	ztool verify "/work/$top/out/$name.zip" "/work/$top/s1" "$top" "$version"

	echo "-- independent check with host unzip, if available"
	if command -v unzip >/dev/null 2>&1; then
		unzip -tq "$w/out/$name.zip" | kapp_redact
		echo "UNZIP CHECK: PASS"
	else
		echo "UNZIP CHECK: skipped (no unzip on this host)"
	fi

	cp "$w/out/$name.zip" "$out/$name.zip"
	printf '%s  %s\n' "$h1" "$name.zip" >"$out/$name.zip.sha256"
	echo "wrote $out/$name.zip"
	echo "wrote $out/$name.zip.sha256"
}

package guarded-mcp "guarded-mcp-$version"
package kapp-mcp "wpMCP-$version"
echo
echo "RELEASE BUILD: PASS"
