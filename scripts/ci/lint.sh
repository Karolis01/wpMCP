#!/usr/bin/env bash
# PHP syntax lint of every tracked or untracked-not-ignored PHP file on PHP 8.2 (the declared minimum).
# Optional: KAPP_PHP=/path/to/php also lints with a host binary (informational).
set -euo pipefail
source "$(dirname "$0")/lib.sh"
kapp_self_log lint "$0" "$@"

kapp_header "PHP lint (8.2)"
kapp_require_docker
cd "$KAPP_REPO"

files=()
while IFS= read -r -d '' f; do files+=("$f"); done < <(git ls-files -z --cached --others --exclude-standard -- '*.php' | sort -zu)
echo "tracked PHP files: ${#files[@]}"
[[ ${#files[@]} -gt 0 ]] || { echo "FAIL: no PHP files found"; exit 1; }

overall=0
lint_with() { # label, then a command prefix that runs php
	local label="$1"
	shift
	echo
	echo "-- $label"
	local out ok=0 bad=0
	# One container/process for all files; prints "<rc> <file>" then php's own output.
	# expanded by the inner sh, not here:
	# shellcheck disable=SC2016
	out="$("$@" sh -c 'php -v | head -1; for f in "$@"; do m="$(php -n -l "$f" 2>&1)"; rc=$?; echo "rc=$rc $f"; [ $rc -eq 0 ] || echo "$m"; done' sh "${files[@]}")"
	echo "$out"
	ok="$(grep -c '^rc=0 ' <<<"$out" || true)"
	bad="$(grep -c '^rc=[1-9]' <<<"$out" || true)"
	echo "RESULT $label: $ok ok, $bad failed, of ${#files[@]}"
	[[ "$bad" -eq 0 && "$ok" -eq ${#files[@]} ]]
}

lint_with "php-8.2 ($(kapp_image php82))" kapp_docker_run "$(kapp_image php82)" -- || overall=1

if [[ -n "${KAPP_PHP:-}" ]]; then
	if [[ -x "$KAPP_PHP" ]]; then
		# Informational only: does not change the gating result.
		echo
		echo "-- host php (informational): KAPP_PHP"
		"$KAPP_PHP" -v | head -1
		hb=0
		for f in "${files[@]}"; do
			if "$KAPP_PHP" -n -l "$f" >/dev/null 2>&1; then echo "rc=0 $f"; else echo "rc=1 $f"; hb=$((hb + 1)); fi
		done
		echo "RESULT host-php (informational): $hb failed of ${#files[@]}"
	else
		echo "host php (informational): KAPP_PHP set but not executable -> skipped"
	fi
fi

echo
if [[ $overall -eq 0 ]]; then echo "LINT: PASS"; else echo "LINT: FAIL"; fi
exit "$overall"
