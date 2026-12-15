#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Reproducible release build.
#
#   scripts/build-release.sh [outdir]      (default outdir: dist/)
#
# Builds <outdir>/wpMCP-<version>.zip and <outdir>/wpMCP-<version>.zip.sha256 from the
# kapp-mcp/ folder. The ZIP root folder is kapp-mcp/. The .sha256 file has the format
# "<sha256>  wpMCP-<version>.zip" (check with: shasum -a 256 -c <file>).
#
# Determinism: entries are sorted, every timestamp is SOURCE_DATE_EPOCH, files are
# 0644 and directories 0755, there are no extra fields or comments, and the writer
# (scripts/ci/zip-tool.php) needs only ext-zlib in the pinned PHP 8.2 image. The
# script builds the ZIP twice, the second time from a copy whose mtimes and modes
# are deliberately perturbed, and fails unless both are byte-identical. It then
# checks the ZIP contents against the source tree (zip-tool.php verify).
#
# SOURCE_DATE_EPOCH: set it explicitly, or it defaults to the commit time of the
# last commit that touched kapp-mcp/ (needs a git checkout). Docker is required.
set -euo pipefail
source "$(dirname "$0")/ci/lib.sh"

kapp_header "Reproducible release build"
kapp_require_docker
cd "$KAPP_REPO"

top=kapp-mcp
version="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$top/kapp-mcp.php" | head -1)"
[[ -n "$version" ]] || { echo "FAIL: no Version header in $top/kapp-mcp.php"; exit 1; }
name="wpMCP-$version"
out="${1:-dist}"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
img="$(kapp_image php82)"
echo "version: $version"
echo "image:   $img"

if [[ -n "${SOURCE_DATE_EPOCH:-}" ]]; then
	epoch="$SOURCE_DATE_EPOCH"
elif git -C "$KAPP_REPO" rev-parse --git-dir >/dev/null 2>&1 && git -C "$KAPP_REPO" log -1 --format=%ct -- "$top" 2>/dev/null | grep -q .; then
	epoch="$(git -C "$KAPP_REPO" log -1 --format=%ct -- "$top")"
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
mkdir -p "$work/s1" "$work/s2" "$work/out"

# The source file list: tracked files in a git checkout, otherwise every regular file
# (minus .DS_Store). Either way the same list feeds both staging copies.
list="$work/files.txt"
if git -C "$KAPP_REPO" ls-files --error-unmatch "$top/kapp-mcp.php" >/dev/null 2>&1; then
	git -C "$KAPP_REPO" ls-files "$top" | LC_ALL=C sort >"$list"
else
	find "$top" -type f ! -name .DS_Store | LC_ALL=C sort >"$list"
fi
echo "source files: $(wc -l <"$list" | tr -d ' ')"
tar -cf - -T "$list" | tar -xf - -C "$work/s1"
tar -cf - -T "$list" | tar -xf - -C "$work/s2"
# Perturb the second staging tree: other mtimes and modes must not leak into the ZIP.
find "$work/s2" -type f -exec chmod 0600 {} + -exec touch -t 202001020304 {} +
find "$work/s2" -type d -exec chmod 0700 {} +

ztool() { # <mounts...> -- args : runs zip-tool.php in the pinned image, no network
	kapp_docker_run "$img" -v "$work:/work" -- php scripts/ci/zip-tool.php "$@"
}
ztool build /work/s1 "$top" "/work/out/$name.zip" "$epoch"
chmod -R u+w "$work/s2"
ztool build /work/s2 "$top" "/work/out/$name.second.zip" "$epoch"

h1="$(shasum -a 256 "$work/out/$name.zip" | cut -d' ' -f1)"
h2="$(shasum -a 256 "$work/out/$name.second.zip" | cut -d' ' -f1)"
echo
echo "sha256 (digest first, then file):"
echo "  $h1  $name.zip (build 1)"
echo "  $h2  $name.zip (build 2, perturbed mtimes and modes)"
if [[ "$h1" != "$h2" ]]; then
	echo "DETERMINISM: FAIL (the two builds differ)"
	exit 1
fi
echo "DETERMINISM: PASS (two builds are byte-identical)"

echo
echo "-- contents check"
ztool verify "/work/out/$name.zip" /work/s1 "$top" "$version"

echo
echo "-- independent check with host unzip, if available"
if command -v unzip >/dev/null 2>&1; then
	unzip -tq "$work/out/$name.zip" | kapp_redact
	echo "UNZIP CHECK: PASS"
else
	echo "UNZIP CHECK: skipped (no unzip on this host)"
fi

cp "$work/out/$name.zip" "$out/$name.zip"
printf '%s  %s\n' "$h1" "$name.zip" >"$out/$name.zip.sha256"
echo
echo "wrote $out/$name.zip"
echo "wrote $out/$name.zip.sha256"
echo "RELEASE BUILD: PASS"
