#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# WordPress runtime smoke: the built release ZIP on real WordPress 7.1.5 + WooCommerce 11.3.1 (PHP 8.2).
#
# What it does (all in a throw-away Docker stack: MariaDB + WordPress/Apache + WP-CLI):
#   1. builds the release ZIP (scripts/build-release.sh), unless WPMCP_SMOKE_ZIP names one;
#   2. starts the stack, installs WordPress, installs the pinned WooCommerce ZIP (SHA-256
#      checked) and the plugin ZIP (by default the built guarded-mcp-<version>.zip), and
#      activates both (activation must succeed with no fatals);
#   3. creates a temporary Editor "agent" user and an Application Password for it INSIDE the
#      stack, and designates it as the plugin's agent user (the credentials are random, live
#      only in this script's memory and the throw-away stack, and are never printed);
#   4. runs scripts/ci/mcp-smoke-client.php inside the WordPress container: initialize,
#      tools/list, read-only calls, and writes refused by the default policy (read-only default);
#   5. checks that the PHP error logs contain no fatal errors, then removes the whole stack.
#
# HTTPS: the stack has no TLS. The plugin refuses plain HTTP unless its development-only
# opt-in is set, so the stack's wp-config defines WP_ENVIRONMENT_TYPE=local and
# KAPP_MCP_ALLOW_INSECURE_LOCAL=true. The plugin then accepts plain HTTP only from a
# loopback peer, so the client runs inside the WordPress container (peer 127.0.0.1).
# Never set that opt-in on a real site; production use requires HTTPS.
#
# Environment:
#   WPMCP_SMOKE_PROJECT  Docker resource prefix (default wpmcp-smoke). Containers, network and
#                        volume are named <project>-db / -wp / -net / -html. Existing resources
#                        with those names are never touched: the script refuses to start.
#   WPMCP_SMOKE_PORT     Logical site URL port; no host listener is published (default 18080).
#   WPMCP_SMOKE_ZIP      Use this release ZIP instead of building one (must be under the repo
#                        so Docker can mount it, e.g. build/ or dist/). Its root folder
#                        (guarded-mcp/ or kapp-mcp/) is the plugin slug that gets activated.
#   WPMCP_SMOKE_KEEP=1   Keep the stack after the run (debug only; remove it yourself, exit 3 on success).
#   SOURCE_DATE_EPOCH    Passed to the release build (see scripts/build-release.sh).
# Exit: 0 pass, 1 fail, 3 blocked (no Docker, or the pinned WooCommerce download failed).
set -euo pipefail
source "$(dirname "$0")/lib.sh"
kapp_self_log wp-runtime-smoke "$0" "$@"

kapp_header "WordPress runtime smoke"
kapp_require_docker
cd "$KAPP_REPO"

project="${WPMCP_SMOKE_PROJECT:-wpmcp-smoke}"
port="${WPMCP_SMOKE_PORT:-18080}"
[[ "$project" =~ ^[a-z0-9][a-z0-9_-]{0,40}$ ]] || { echo "FAIL: WPMCP_SMOKE_PROJECT must match [a-z0-9][a-z0-9_-]*"; exit 1; }
[[ "$port" =~ ^[0-9]+$ && "$port" -ge 1024 && "$port" -le 65535 ]] || { echo "FAIL: WPMCP_SMOKE_PORT must be a number from 1024 to 65535"; exit 1; }

# Pinned inputs. WordPress/WP-CLI/MariaDB images come from images.lock (digest-pinned).
WC_VERSION=11.3.1
WC_URL="https://downloads.wordpress.org/plugin/woocommerce.${WC_VERSION}.zip"
WC_SHA256=1502600c738840f7f9ebfa2f11e1aaff087221a5fc5a2006c51be2d874ae2a09
WP_VERSION=7.1.5
img_wp="$(kapp_image wordpress)"
img_cli="$(kapp_image wpcli)"
img_db="$(kapp_image mariadb)"
echo "project: $project   port: 127.0.0.1:$port"
echo "images:  $img_wp"
echo "         $img_cli"
echo "         $img_db"

net="$project-net"
vol="$project-html"
db="$project-db"
wp="$project-wp"
for n in "$db" "$wp"; do
	if [[ -n "$(docker ps -a -q --filter "name=^/${n}\$")" ]]; then echo "FAIL: container $n already exists; choose another WPMCP_SMOKE_PROJECT"; exit 1; fi
done
if docker network inspect "$net" >/dev/null 2>&1; then echo "FAIL: network $net already exists; choose another WPMCP_SMOKE_PROJECT"; exit 1; fi
if docker volume inspect "$vol" >/dev/null 2>&1; then echo "FAIL: volume $vol already exists; choose another WPMCP_SMOKE_PROJECT"; exit 1; fi

# Working directory under the repository (gitignored build/) so Docker bind mounts work with VM-based runtimes.
mkdir -p "$KAPP_REPO/build/smoke-cache"
pkg="$(mktemp -d "$KAPP_REPO/build/smoke.XXXXXX")"
# A random label distinguishes our resources even after partial startup or a name race.
owner="org.wpmcp.smoke=$(openssl rand -hex 16)"
owned() {
	case "$1" in
		container) docker container ls -aq --no-trunc --filter "label=$owner" ;;
		volume) docker volume ls -q --filter "label=$owner" ;;
		network) docker "$1" ls -q --no-trunc --filter "label=$owner" ;;
	esac
}
dispose() {
	local kind="$1" ids id remaining failed=0
	ids="$(owned "$kind")" || return 1
	for id in $ids; do
		if [[ "$kind" == container ]]; then
			docker container rm -fv "$id" >/dev/null || failed=1
		else
			docker "$kind" rm "$id" >/dev/null || failed=1
		fi
	done
	remaining="$(owned "$kind")" || return 1
	[[ -z "$remaining" && $failed == 0 ]]
}
cleanup() {
	local rc=$? kind
	trap - EXIT
	trap '' INT TERM HUP
	if [[ "${WPMCP_SMOKE_KEEP:-}" == "1" ]]; then
		echo "kept stack $project for debugging (label $owner); cleanup unverified"
		[[ $rc != 0 ]] || rc=3
	else
		for kind in container volume network; do
			if ! dispose "$kind"; then
				echo "FAIL: cannot confirm $kind cleanup for $project ($owner)"
				rc=1
			fi
		done
	fi
	rm -rf "$pkg" || rc=1
	case "$rc" in
		0) echo "RUNTIME SMOKE: PASS (cleanup verified)" ;;
		3) echo "RUNTIME SMOKE: BLOCKED" ;;
		*) echo "RUNTIME SMOKE: FAIL" ;;
	esac
	exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

# ---- 1. the release ZIP --------------------------------------------------------------------
echo
echo "-- release ZIP"
if [[ -n "${WPMCP_SMOKE_ZIP:-}" ]]; then
	[[ -f "$WPMCP_SMOKE_ZIP" ]] || { echo "FAIL: WPMCP_SMOKE_ZIP not found"; exit 1; }
	cp "$WPMCP_SMOKE_ZIP" "$pkg/wpmcp.zip"
else
	if [[ -z "${SOURCE_DATE_EPOCH:-}" ]] && ! git -C "$KAPP_REPO" log -1 --format=%ct -- kapp-mcp 2>/dev/null | grep -q .; then
		export SOURCE_DATE_EPOCH=1767225600 # no git history: any fixed epoch is fine for a smoke build
	fi
	"$KAPP_REPO/scripts/build-release.sh" "$pkg/dist" | tail -4
	cp "$pkg"/dist/guarded-mcp-*.zip "$pkg/wpmcp.zip"
fi
slug="$(python3 -I -c 'import sys, zipfile; print(zipfile.ZipFile(sys.argv[1]).namelist()[0].split("/")[0])' "$pkg/wpmcp.zip")"
[[ "$slug" == guarded-mcp || "$slug" == kapp-mcp ]] || { echo "FAIL: unexpected root folder in the ZIP"; exit 1; }
echo "plugin folder: $slug"
echo "zip sha256: $(shasum -a 256 "$pkg/wpmcp.zip" | cut -d' ' -f1)"

# ---- 2. the pinned WooCommerce ZIP ---------------------------------------------------------
echo
echo "-- WooCommerce $WC_VERSION"
wc_zip="$KAPP_REPO/build/smoke-cache/woocommerce.$WC_VERSION.zip"
if [[ ! -f "$wc_zip" ]]; then
	if ! curl -fsSL --retry 3 -o "$wc_zip.part" "$WC_URL"; then rm -f "$wc_zip.part"; echo "BLOCKED: could not download $WC_URL"; exit "$KAPP_EXIT_BLOCKED"; fi
	mv "$wc_zip.part" "$wc_zip"
fi
if [[ "$(shasum -a 256 "$wc_zip" | cut -d' ' -f1)" != "$WC_SHA256" ]]; then
	rm -f "$wc_zip"
	echo "FAIL: WooCommerce ZIP does not match the pinned SHA-256"
	exit 1
fi
cp "$wc_zip" "$pkg/woocommerce.zip"
# mktemp -d creates the directory 0700; the WP-CLI container runs as www-data (uid 33),
# so it must be able to read the package directory and the two ZIPs it installs.
chmod 0755 "$pkg"
chmod 0644 "$pkg/woocommerce.zip" "$pkg/wpmcp.zip"
echo "SHA-256 matches the pinned value"

# ---- 3. the stack --------------------------------------------------------------------------
echo
echo "-- stack"
rand() { openssl rand -hex 16; }
# Secrets are exported under the names the containers read and handed over with a bare
# "-e NAME", so no secret ever appears in a command line or in this script's output.
MARIADB_ROOT_PASSWORD="$(rand)"
MARIADB_PASSWORD="$(rand)"
WORDPRESS_DB_PASSWORD="$MARIADB_PASSWORD"
export MARIADB_ROOT_PASSWORD MARIADB_PASSWORD WORDPRESS_DB_PASSWORD

docker network create --label "$owner" --internal --opt com.docker.network.bridge.gateway_mode_ipv4=isolated "$net" >/dev/null
[[ "$(docker network inspect "$net" --format '{{.Internal}} {{index .Options "com.docker.network.bridge.gateway_mode_ipv4"}}')" == "true isolated" ]] || { echo "FAIL: smoke network is not isolated"; exit 1; }
docker volume create --label "$owner" "$vol" >/dev/null
# Docker may return an existing same-named volume without applying the new label.
[[ "$(owned volume)" == "$vol" ]] || { echo "FAIL: HTML volume ownership uncertain"; exit 1; }
docker run -d --label "$owner" --name "$db" --mount type=tmpfs,destination=/var/lib/mysql,tmpfs-size=1073741824 --network "$net" --dns 127.0.0.1 \
	-e MARIADB_ROOT_PASSWORD -e MARIADB_DATABASE=wordpress -e MARIADB_USER=wp -e MARIADB_PASSWORD \
	"$img_db" >/dev/null
# Override the image VOLUME so no anonymous database storage can outlive MariaDB.
[[ "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Type}}{{end}}{{end}}' "$db")" == tmpfs ]] || { echo "FAIL: MariaDB data mount is not tmpfs"; exit 1; }
echo "MariaDB data mount: tmpfs"
for i in $(seq 1 60); do
	if MYSQL_PWD="$MARIADB_ROOT_PASSWORD" docker exec -e MYSQL_PWD "$db" mariadb -uroot -e 'SELECT 1' >/dev/null 2>&1; then break; fi
	[[ $i -lt 60 ]] || { echo "FAIL: database did not become ready"; exit 1; }
	sleep 2
done
echo "database ready"

wp_extra="define( 'WP_ENVIRONMENT_TYPE', 'local' ); define( 'KAPP_MCP_ALLOW_INSECURE_LOCAL', true ); define( 'WP_DEBUG', true ); define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false ); define( 'DISABLE_WP_CRON', true );"
docker run -d --label "$owner" --name "$wp" --network "$net" --dns 127.0.0.1 -v "$vol:/var/www/html" \
	-e WORDPRESS_DB_HOST="$db" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD -e WORDPRESS_DB_NAME=wordpress \
	-e WORDPRESS_CONFIG_EXTRA="$wp_extra" \
	"$img_wp" >/dev/null
for i in $(seq 1 60); do
	if docker exec "$wp" test -f /var/www/html/wp-config.php >/dev/null 2>&1; then break; fi
	[[ $i -lt 60 ]] || { echo "FAIL: WordPress files were not created"; exit 1; }
	sleep 2
done
echo "WordPress container ready"

# WP-CLI against the same files and network. The image's wp-config.php reads the database
# settings from the environment at runtime, so the CLI containers get the same variables.
# WP-CLI against the same files and network. Output is shown; secrets only travel as environment.
cli() {
	docker run --label "$owner" --rm --network "$net" --dns 127.0.0.1 --volumes-from "$wp" --user 33:33 -e HOME=/tmp \
		-e WORDPRESS_DB_HOST="$db" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD -e WORDPRESS_DB_NAME=wordpress -e WORDPRESS_CONFIG_EXTRA="$wp_extra" \
		-v "$pkg:/pkg:ro" --entrypoint sh "$img_cli" -c 'wp --path=/var/www/html "$@"' wp "$@"
}

for i in $(seq 1 20); do
	if cli core install --url="http://127.0.0.1:$port" --title="Guarded MCP smoke" --admin_user=smokeadmin --admin_email=smokeadmin@example.invalid --skip-email >/dev/null 2>&1; then break; fi
	[[ $i -lt 20 ]] || { echo "FAIL: wp core install did not succeed"; exit 1; }
	sleep 3
done
echo "WordPress installed: $(cli core version)"
[[ "$(cli core version)" == "$WP_VERSION" ]] || { echo "FAIL: expected WordPress $WP_VERSION"; exit 1; }

echo
echo "-- install and activate plugins"
cli plugin install /pkg/woocommerce.zip --activate
cli plugin install /pkg/wpmcp.zip
if cli plugin activate "$slug"; then echo "ACTIVATION: PASS ($slug activated)"; else echo "ACTIVATION: FAIL"; exit 1; fi
cli plugin list --status=active --fields=name,version --format=table

# ---- 4. a temporary agent user and Application Password, never printed ---------------------
echo
echo "-- agent user (temporary, inside the stack)"
agent_id="$(cli eval '
$id=wp_insert_user(array("user_login"=>"smokeagent","user_email"=>"smokeagent@example.invalid","user_pass"=>wp_generate_password(40,true,true),"role"=>"editor"));
if(is_wp_error($id)){WP_CLI::error("Synthetic agent creation failed");} echo (int)$id;')"
AGENT_APP_PASSWORD="$(cli user application-password create smokeagent wpmcp-smoke --porcelain)"
[[ -n "$AGENT_APP_PASSWORD" ]] || { echo "FAIL: could not create an Application Password"; exit 1; }
export AGENT_APP_PASSWORD
cli option update kapp_mcp_agent_user "$agent_id" >/dev/null
echo "agent user created and designated (id $agent_id)"
auth="$(printf '%s' "smokeagent:$AGENT_APP_PASSWORD" | base64 | tr -d '\n')"

# Check loopback inside the isolated container, then run the MCP client there.
for i in $(seq 1 30); do
	if docker exec "$wp" php -r '$c=stream_context_create(array("http"=>array("timeout"=>2,"follow_location"=>0,"ignore_errors"=>true))); @file_get_contents("http://127.0.0.1/wp-login.php",false,$c); exit(isset($http_response_header[0]) && preg_match("~^HTTP/\\S+ (200|302)\\b~",$http_response_header[0])?0:1);' >/dev/null 2>&1; then break; fi
	[[ $i -lt 30 ]] || { echo "FAIL: WordPress did not answer on container loopback"; exit 1; }
	sleep 2
done
echo "WordPress answers on isolated container loopback"

echo
echo "-- MCP smoke"
set +e
WPMCP_SMOKE_AUTH="$auth" docker exec -i -e WPMCP_SMOKE_AUTH -e WPMCP_SMOKE_HOST="127.0.0.1:$port" \
	-e WPMCP_EXPECT_WP="$WP_VERSION" -e WPMCP_EXPECT_WC="$WC_VERSION" "$wp" php <"$KAPP_REPO/scripts/ci/mcp-smoke-client.php"
client_rc=$?
set -e

# Revoke this run's credential before removing the disposable database.
cli eval '$u=get_user_by("login","smokeagent"); if(!$u){WP_CLI::error("Synthetic agent missing");} WP_Application_Passwords::delete_all_application_passwords($u->ID); if(WP_Application_Passwords::get_user_application_passwords($u->ID)){WP_CLI::error("Synthetic credential was not revoked");} echo "owned Application Passwords remaining=0";'

# ---- 5. logs --------------------------------------------------------------------------------
echo
echo "-- error logs"
debug_fatals="$(docker exec "$wp" sh -c 'grep -c "PHP Fatal" /var/www/html/wp-content/debug.log 2>/dev/null || true' | tr -d '[:space:]')"
apache_fatals="$(docker logs "$wp" 2>&1 | grep -ci 'PHP Fatal' || true)"
echo "fatal lines: debug.log=${debug_fatals:-0} container-log=${apache_fatals:-0}"
rc=0
[[ $client_rc -eq 0 ]] || rc=1
[[ "${debug_fatals:-0}" == "0" && "${apache_fatals:-0}" == "0" ]] || { echo "FAIL: PHP fatal errors were logged"; rc=1; }

echo
exit "$rc"
