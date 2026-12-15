# shellcheck shell=bash
# Shared helpers for scripts/ci/*.sh Source, do not execute.
#
# Exit-code convention for every step script:
#   0 = PASS, 1 = FAIL, 3 = BLOCKED (could not be executed; never a pass).

KAPP_CI_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
KAPP_REPO="$(cd "$KAPP_CI_DIR/../.." && pwd)"
export KAPP_CI_DIR KAPP_REPO

# Output directory for raw logs and reports (gitignored by default).
KAPP_CI_OUT="${KAPP_CI_OUT:-$KAPP_REPO/build/ci}"
mkdir -p "$KAPP_CI_OUT"
KAPP_CI_OUT="$(cd "$KAPP_CI_OUT" && pwd)"
export KAPP_CI_OUT

KAPP_EXIT_BLOCKED=3
export KAPP_EXIT_BLOCKED

kapp_log() { printf '[%s] %s\n' "$(date -u +%H:%M:%S)" "$*" >&2; }

# Look up an image reference by key from images.lock.
kapp_image() {
	local key="$1" ref
	ref="$(awk -F'|' -v k="$key" '$0 !~ /^#/ && $1 == k { print $2 }' "$KAPP_CI_DIR/images.lock")"
	if [[ -z "$ref" ]]; then
		echo "images.lock has no entry '$key'" >&2
		return 1
	fi
	printf '%s\n' "$ref"
}

# Fail (BLOCKED) when Docker is not usable.
kapp_require_docker() {
	if ! command -v docker >/dev/null 2>&1; then
		echo "BLOCKED: docker CLI not found" >&2
		exit "$KAPP_EXIT_BLOCKED"
	fi
	if ! docker info >/dev/null 2>&1; then
		echo "BLOCKED: docker daemon not reachable" >&2
		exit "$KAPP_EXIT_BLOCKED"
	fi
}

# Hardened docker run: no network unless KAPP_DOCKER_NET is set, all caps dropped,
# no privilege escalation, host uid/gid so written files stay user-owned, repo
# mounted read-only at /repo. Extra docker args go before `--`; the command after.
kapp_docker_run() {
	local image="$1"
	shift
	local -a opts=()
	while [[ $# -gt 0 && "$1" != "--" ]]; do
		opts+=("$1")
		shift
	done
	[[ "${1:-}" == "--" ]] && shift
	docker run --rm \
		--network "${KAPP_DOCKER_NET:-none}" \
		--cap-drop ALL --security-opt no-new-privileges \
		--user "$(id -u):$(id -g)" \
		-e HOME=/tmp \
		-v "$KAPP_REPO:/repo:ro" -w /repo \
		${opts[@]+"${opts[@]}"} \
		"$image" "$@"
}

# Redact host-specific paths from logs. Secrets are never written by these
# scripts (gitleaks runs with --redact), this only removes local paths.
kapp_redact() {
	local home_esc repo_esc
	repo_esc="$(printf '%s' "$KAPP_REPO" | sed 's/[][\/.^$*]/\\&/g')"
	home_esc="$(printf '%s' "${HOME:-/nonexistent}" | sed 's/[][\/.^$*]/\\&/g')"
	sed -e "s/$repo_esc/<repo>/g" -e "s/$home_esc/~/g"
}

# Self-logging wrapper. Call as the first statement of a step script:
#   kapp_self_log <step-name> "$0" "$@"
# On first entry it re-executes the script (so `set -euo pipefail` keeps full
# effect in the body), tees redacted output to $KAPP_CI_OUT/<step>.log, appends
# the real exit code and exits with it. In the re-executed child it returns.
kapp_self_log() {
	local name="$1" script="$2"
	shift 2
	if [[ "${KAPP_CI_IN_STEP:-}" == "$name" ]]; then
		return 0
	fi
	local rc
	set +e
	KAPP_CI_IN_STEP="$name" bash "$script" "$@" 2>&1 | kapp_redact | tee "$KAPP_CI_OUT/$name.log"
	rc="${PIPESTATUS[0]}"
	set -e
	echo "exit=$rc" | tee -a "$KAPP_CI_OUT/$name.log"
	exit "$rc"
}

kapp_header() {
	echo "== $1"
	echo "date_utc: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
	echo "commit: $(git -C "$KAPP_REPO" rev-parse HEAD 2>/dev/null || echo unknown)"
	echo "dirty: $(if [[ -n "$(git -C "$KAPP_REPO" status --porcelain 2>/dev/null)" ]]; then echo yes; else echo no; fi)"
}
