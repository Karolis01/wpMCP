#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Run every PHP unit suite (tests/run.php and tests/unit/*) in the pinned PHP 8.2
# image with no network. Each suite must exit 0; tests/run.php must also print
# exactly 40 PASS and no FAIL. These suites run the plugin against a simulated
# WordPress: they do not prove real HTTP authentication, database behaviour,
# WooCommerce correctness or Divi compatibility (see scripts/ci/wp-runtime-smoke.sh).
# Exit: 0 pass, 1 fail, 3 blocked (no Docker).
set -euo pipefail
source "$(dirname "$0")/lib.sh"
kapp_self_log unit-tests "$0" "$@"

kapp_header "Unit suites (PHP 8.2)"
kapp_require_docker
cd "$KAPP_REPO"
img="$(kapp_image php82)"
echo "image: $img"

out="$(kapp_docker_run "$img" -- sh -c '
php -v | head -1
fail=0
suites="tests/run.php tests/unit/run.php tests/unit/kapp-v02-safety.php tests/unit/kapp-copies.php tests/unit/kapp-copies-boot.php tests/unit/kapp-copies-real-boot.php tests/unit/kapp-uninstall-failures.php tests/unit/kapp-010-a.php tests/unit/kapp-044-a.php
tests/unit/kapp-011-a1/run.php tests/unit/kapp-011-a2/run.php tests/unit/kapp-011-a3/run.php tests/unit/kapp-011-b1/run.php
tests/unit/receipt-contract/vectors.php tests/unit/receipt-contract/r1-vectors.php"
for t in $suites; do
	php "$t" >/tmp/out.txt 2>&1
	rc=$?
	if [ $rc -eq 0 ]; then st=PASS; else st=FAIL; fail=$((fail+1)); fi
	echo "SUITE $st exit=$rc $t :: $(tail -n 1 /tmp/out.txt | cut -c1-100)"
	if [ "$t" = tests/run.php ]; then
		p=$(grep -c "^PASS " /tmp/out.txt); f=$(grep -c "^FAIL " /tmp/out.txt)
		echo "  tests/run.php: PASS lines=$p FAIL lines=$f (expected 40 / 0)"
		if [ "$p" -ne 40 ] || [ "$f" -ne 0 ]; then fail=$((fail+1)); fi
	fi
done
ok=0; bad=0
for c in $(php tests/unit/kapp-012b-s1p/probe.php --list); do
	timeout 10 php -d memory_limit=32M -d max_execution_time=8 tests/unit/kapp-012b-s1p/probe.php "$c" >/tmp/o.txt 2>&1
	rc=$?
	if { [ $rc -eq 0 ] || [ $rc -eq 3 ]; } && grep -q "\"verdict\":\"OK\"" /tmp/o.txt; then ok=$((ok+1)); else bad=$((bad+1)); fi
done
echo "PROBES option-graph cases: ok=$ok bad=$bad"
if [ "$bad" -ne 0 ] || [ "$ok" -eq 0 ]; then fail=$((fail+1)); fi
echo "FAILED_SUITES=$fail"
exit $fail
' 2>&1)" || true
echo "$out"
if grep -q '^FAILED_SUITES=0$' <<<"$out"; then
	echo "UNIT TESTS: PASS"
else
	echo "UNIT TESTS: FAIL"
	exit 1
fi
