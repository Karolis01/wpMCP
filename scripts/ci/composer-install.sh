#!/usr/bin/env bash
# Install the locked dev tooling (PHPCS, WPCS, PHPCompatibilityWP) into
# vendor/ with the pinned Composer image. Composer plugins and scripts are
# disabled, so no third-party code runs at install time. Needs network access.
set -euo pipefail
source "$(dirname "$0")/lib.sh"
kapp_self_log composer-install "$0" "$@"

kapp_header "Composer install (locked dev tooling)"
kapp_require_docker
cd "$KAPP_REPO"
img="$(kapp_image composer)"
echo "image: $img"

composer() {
	# Writable mount for vendor/ only; repo itself stays read-only.
	docker run --rm --network bridge --cap-drop ALL --security-opt no-new-privileges \
		--user "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
		-e COMPOSER_NO_INTERACTION=1 -e COMPOSER_ALLOW_SUPERUSER=0 \
		-v "$KAPP_REPO:/repo:ro" -v "$KAPP_REPO/vendor:/repo/vendor" -w /repo \
		"$img" composer "$@"
}

mkdir -p vendor
composer --version --no-plugins
composer validate --no-check-publish --no-plugins
# Fails if composer.lock is out of sync with composer.json.
composer install --no-plugins --no-scripts --no-progress --prefer-dist --no-autoloader
echo "installed packages:"
composer show --locked --no-plugins --format=text
echo
echo "composer audit (advisories database, network):"
if composer audit --locked --no-plugins --format=plain; then
	echo "AUDIT: no advisories"
else
	rc=$?
	echo "AUDIT: exit $rc (advisories found or audit unavailable)"
	exit 1
fi
