#!/usr/bin/env bash
# PHPCS (WordPress Coding Standards + PHPCompatibilityWP, testVersion 8.2-) on the
# shipped plugin source, run in the pinned PHP 8.2 image.
# Existing violations are preserved in scripts/ci/phpcs-baseline.json; this step
# fails only on NEW violations. The security subset and the PHP compatibility subset
# are reported separately. Security violations hidden by phpcs:ignore/disable, and
# new bare/security suppression annotations, also fail.
#   KAPP_PHPCS_ROOT=<repo-relative dir containing kapp-mcp/>  (default: checkout)
#   KAPP_PHPCS_RULESET=<repo-relative ruleset>                 (default: phpcs.xml.dist)
#   --update-baseline   rewrite the baseline from the current tree (maintainer review!)
# A third run with a FIXED ruleset generated here (every WordPress.Security.* and
# WordPress.DB.* sniff of the installed WPCS, no repo configuration) gates
# security/DB violations independently of phpcs.xml.dist, and every plugin file it
# sniffs must also be sniffed by the repo ruleset. The repo ruleset itself must
# pass an allowlist XML guard.
# Requires vendor/ from scripts/ci/composer-install.sh.
set -euo pipefail
source "$(dirname "$0")/lib.sh"
kapp_self_log phpcs "$0" "$@"

kapp_header "PHPCS (WPCS + PHPCompatibilityWP 8.2-)"
kapp_require_docker
cd "$KAPP_REPO"
if [[ ! -f vendor/squizlabs/php_codesniffer/bin/phpcs ]]; then
	echo "BLOCKED: vendor/ missing; run scripts/ci/composer-install.sh first"
	exit "$KAPP_EXIT_BLOCKED"
fi
img="$(kapp_image php82)"
echo "image: $img"
baseline="scripts/ci/phpcs-baseline.json"
# Directory (repo-relative) that contains kapp-mcp/; selftest points this at a
# throwaway copy. Default: the checkout itself.
root="${KAPP_PHPCS_ROOT:-.}"
root="${root#./}"
wd="/repo/${root#.}"
wd="${wd%/}"
echo "scan root: ${root} (kapp-mcp/)"

run_php() { kapp_docker_run "$img" -v "$KAPP_CI_OUT:/out" -w "$wd" -- php "$@"; }
ruleset="${KAPP_PHPCS_RULESET:-phpcs.xml.dist}"
echo "ruleset: $ruleset"
phpcs=(/repo/vendor/squizlabs/php_codesniffer/bin/phpcs --standard="/repo/$ruleset" --basepath=. -q --no-colors)

run_php "${phpcs[0]}" --version

# PHPCS exits 1/2 when it finds violations; that is expected here. Exit codes
# above 2 (e.g. 3 = processing error) are real failures.
set +e
run_php "${phpcs[@]}" --report-json=/out/phpcs-report.json --report-full=/out/phpcs-full.txt --report-summary kapp-mcp
rc=$?
# Same run with every phpcs:ignore/disable annotation ignored: exposes what
# suppressions hide (gated for security sniffs by phpcs-report.php).
run_php "${phpcs[@]}" --ignore-annotations --report-json=/out/phpcs-report-raw.json kapp-mcp >/dev/null
rc2=$?
set -e
echo "phpcs exit: $rc (annotations honoured), $rc2 (--ignore-annotations)"
if [[ $rc -gt 2 || $rc2 -gt 2 ]]; then
	echo "FAIL: PHPCS processing error"
	exit 1
fi

# ---- ruleset guard: the active ruleset must still report every
# security family and the PHP 8.4 array functions. A canary file with one
# violation of each is sniffed with the same ruleset; any missing code (e.g.
# from an <exclude>, <severity>0 or a severity arg) fails. <exclude-pattern> is
# banned in phpcs.xml.dist because it could hide plugin paths from the sniffs.
guard=0
cdir="$KAPP_CI_OUT/.phpcs-canary"
rm -rf "$cdir"
mkdir -p "$cdir/kapp-mcp"
cat >"$cdir/kapp-mcp/canary.php" <<'CANARY'
<?php
global $wpdb;
$b = array_find( array( 1 ), 'is_int' );
$c = array_any( array( 1 ), 'is_int' );
$d = array_all( array( 1 ), 'is_int' );
$e = array_find_key( array( 1 ), 'is_int' );
echo $_GET['x'];
$wpdb->query( "DELETE FROM t WHERE id = $a" );
$wpdb->query( $wpdb->prepare( "SELECT * FROM t WHERE a = '%s'", $a ) );
wp_redirect( $_POST['u'] );
$wpdb->query( 'DELETE FROM t WHERE id = ' . $a );
_e( $a );
throw new Exception( $a );
CANARY
set +e
kapp_docker_run "$img" -v "$KAPP_CI_OUT:/out" -w /out/.phpcs-canary -- php "${phpcs[@]}" --report-json=/out/.phpcs-canary/r.json kapp-mcp >/dev/null
set -e
echo
echo "-- ruleset guard (canary)"
for code in WordPress.Security.EscapeOutput.OutputNotEscaped WordPress.Security.NonceVerification.Recommended \
	WordPress.Security.NonceVerification.Missing WordPress.Security.ValidatedSanitizedInput.InputNotSanitized \
	WordPress.Security.ValidatedSanitizedInput.InputNotValidated WordPress.Security.ValidatedSanitizedInput.MissingUnslash \
	WordPress.Security.SafeRedirect.wp_redirect_wp_redirect WordPress.DB.PreparedSQL.InterpolatedNotPrepared \
	WordPress.DB.PreparedSQLPlaceholders.QuotedSimplePlaceholder WordPress.DB.PreparedSQL.NotPrepared \
	WordPress.DB.DirectDatabaseQuery.DirectQuery WordPress.DB.DirectDatabaseQuery.NoCaching \
	WordPress.Security.EscapeOutput.UnsafePrintingFunction WordPress.Security.EscapeOutput.ExceptionNotEscaped \
	PHPCompatibility.FunctionUse.NewFunctions.array_findFound \
	PHPCompatibility.FunctionUse.NewFunctions.array_find_keyFound PHPCompatibility.FunctionUse.NewFunctions.array_anyFound \
	PHPCompatibility.FunctionUse.NewFunctions.array_allFound; do
	if grep -q "\"source\":\"$code\"" "$cdir/r.json" 2>/dev/null; then echo "  active   $code"; else echo "  MISSING  $code"; guard=1; fi
done
if grep -n '<exclude-pattern' "$ruleset"; then echo "  FAIL <exclude-pattern> present in $ruleset"; guard=1; fi
rm -rf "$cdir"

# Allowlist XML guard (bans <arg name="ignore">,
# value="-ignore=...", <file> narrowing, protected-code <exclude>/<severity>/
# <properties>, external rulesets, ...). Malformed XML fails closed.
set +e
run_php /repo/scripts/ci/phpcs-ruleset-guard.php "/repo/$ruleset"
xg=$?
set -e
[[ $xg -eq 0 ]] || guard=1

# Fixed, repo-independent security ruleset. Generated
# under $KAPP_CI_OUT, never read from the repo. Its sniff list is derived from
# the installed WPCS (`phpcs -e`), and the repo ruleset must contain every one.
sec_rs="$KAPP_CI_OUT/.kapp-security-ruleset.xml"
cat >"$sec_rs" <<'SECRS'
<?xml version="1.0"?>
<ruleset name="wpMCP-fixed-security">
	<config name="installed_paths" value="../../wp-coding-standards/wpcs,../../phpcsstandards/phpcsutils,../../phpcsstandards/phpcsextra"/>
	<config name="minimum_wp_version" value="7.1"/>
	<rule ref="WordPress.Security"/>
	<rule ref="WordPress.DB"/>
</ruleset>
SECRS
fixed_sniffs="$(run_php "${phpcs[0]}" --standard=/out/.kapp-security-ruleset.xml -e | grep -E '^ +WordPress\.(Security|DB)\.' | tr -d ' ' | sort || true)"
# A file argument is given so <file> entries relative to the ruleset are not resolved.
repo_sniffs="$(run_php "${phpcs[0]}" --standard="/repo/$ruleset" -e kapp-mcp | tr -d ' ' | sort || true)"
n_fixed="$(grep -c . <<<"$fixed_sniffs" || true)"
echo "-- security/DB sniffs in installed WPCS: $n_fixed"
if [[ "$n_fixed" -lt 10 ]]; then echo "  FAIL could not list WPCS security/DB sniffs"; guard=1; fi
while read -r sn; do
	[[ -n "$sn" ]] || continue
	grep -qxF "$sn" <<<"$repo_sniffs" || { echo "  MISSING  $sn (not in the repo ruleset)"; guard=1; }
done <<<"$fixed_sniffs"

# PHPCS silently skips hidden files and directories (basename starting with
# "."), even when named explicitly, so a plugin file there is never sniffed.
hidden="$(cd "$root" && find kapp-mcp -name '*.php' -path '*/.*' 2>/dev/null | sort || true)"
if [[ -n "$hidden" ]]; then
	while read -r h; do echo "  FAIL hidden PHP path is never sniffed by PHPCS: $h"; done <<<"$hidden"
	guard=1
fi
if [[ $guard -eq 0 ]]; then echo "RULESET GUARD: PASS"; else echo "RULESET GUARD: FAIL"; fi

echo
echo "-- fixed-ruleset security run (repo ruleset not used)"
set +e
run_php "${phpcs[0]}" --standard=/out/.kapp-security-ruleset.xml --extensions=php --basepath=. -q --no-colors \
	--report-json=/out/phpcs-report-security.json --report-summary kapp-mcp
rc3=$?
set -e
echo "phpcs exit: $rc3 (fixed security ruleset)"
if [[ $rc3 -gt 2 ]]; then
	echo "FAIL: PHPCS processing error (fixed security ruleset)"
	exit 1
fi

if [[ "${1:-}" == "--update-baseline" ]]; then
	# Writable mount for scripts/ci only for this explicit maintenance action.
	kapp_docker_run "$img" -v "$KAPP_CI_OUT:/out" -v "$KAPP_CI_DIR:/repo/scripts/ci" -w "$wd" -- \
		php /repo/scripts/ci/phpcs-report.php /out/phpcs-report.json /out/phpcs-report-raw.json "/repo/$baseline" /out --write-baseline >/dev/null || true
	echo "baseline updated: $baseline"
fi

if [[ ! -f "$baseline" ]]; then
	echo "FAIL: baseline $baseline missing"
	exit 1
fi
set +e
run_php /repo/scripts/ci/phpcs-report.php /out/phpcs-report.json /out/phpcs-report-raw.json "/repo/$baseline" /out \
	--security-report=/out/phpcs-report-security.json
cmp=$?
set -e
[[ $guard -eq 0 ]] || cmp=1
case $cmp in
	0) echo "PHPCS: PASS (no new violations, no new hidden security violations, no new gating annotations)" ;;
	1) echo "PHPCS: FAIL (new violations / hidden security violations / gating annotations beyond baseline)" ;;
	*) echo "PHPCS: FAIL (comparator error $cmp)"; cmp=1 ;;
esac
exit "$cmp"
