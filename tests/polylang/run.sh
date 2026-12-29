#!/usr/bin/env bash
# Run the connector against the real Polylang plugin, over HTTP, on a throwaway
# WordPress. Every PHPUnit test uses a stub, and only the real plugin shows
# whether a link this connector writes drops a translation somebody made by hand.
#
# Exits 0 only when every case ran and passed, and prints `polylang lane: N/N`.
# Polylang runs in the containers only: it is downloaded here by version and
# SHA-256, never unpacked here, and never committed.
set -euo pipefail
: "${PODMAN:=sudo -n podman}"
# Pinned by digest: these run under sudo. `mariadb:11.4`,
# `wordpress:6.8-php8.3-apache` as of 25/12/2026, and the WP-CLI image
# run-tests.sh names.
DB_IMAGE=docker.io/library/mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0
WP_IMAGE=docker.io/library/wordpress@sha256:30bff39330d1693b0ce13d32fc9b7bb67193064f040b7d60d3494e136fa599d4
CLI_IMAGE=docker.io/library/wordpress@sha256:a4fff017eb08c03187e90fe52d4bff8d3a4d4a5103de05829a6e747c4ca3056e
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
name="cadence-polylang-$$-$RANDOM"
work="$(mktemp -d)"

cleanup() {
  $PODMAN rm -f -v "$name-wp" "$name-db" >/dev/null 2>&1 || true
  $PODMAN network rm "$name" >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT

read -r POLYLANG_VERSION POLYLANG_SHA256 < "$HERE/polylang-zip"
curl -sSfL -o "$work/polylang.zip" "https://downloads.wordpress.org/plugin/polylang.${POLYLANG_VERSION}.zip"
if ! echo "${POLYLANG_SHA256}  $work/polylang.zip" | sha256sum -c --quiet -; then
  echo "polylang lane: the download is not Polylang ${POLYLANG_VERSION} as pinned; nothing was run" >&2
  exit 1
fi
# mktemp makes the directory private to this user; the containers read as another.
chmod 755 "$work"
chmod 644 "$work/polylang.zip"

# The database is on no published port and lives for one run, so its password is
# fixed and worthless. The connector answers only when is_ssl(), and this site
# serves plain HTTP inside its own network, so wp-config sets the HTTPS flag.
# shellcheck disable=SC2016 # PHP for wp-config, not a shell expansion
wp_env=(-e "WORDPRESS_DB_HOST=$name-db" -e WORDPRESS_DB_NAME=wordpress
        -e WORDPRESS_DB_USER=wordpress -e WORDPRESS_DB_PASSWORD=wordpress-dev-only
        -e WP_ENVIRONMENT_TYPE=local -e 'WORDPRESS_CONFIG_EXTRA=$_SERVER["HTTPS"] = "on";')
$PODMAN network create "$name" >/dev/null
$PODMAN run -d --network "$name" --name "$name-db" \
  -e MARIADB_DATABASE=wordpress -e MARIADB_USER=wordpress \
  -e MARIADB_PASSWORD=wordpress-dev-only -e MARIADB_ROOT_PASSWORD=root-dev-only \
  "$DB_IMAGE" >/dev/null
$PODMAN run -d --network "$name" --name "$name-wp" "${wp_env[@]}" \
  -v "$ROOT:/var/www/html/wp-content/plugins/cadence-connector:ro,z" \
  "$WP_IMAGE" >/dev/null

up=no
for _ in $(seq 120); do
  if $PODMAN exec "$name-wp" curl -fsS -o /dev/null --max-time 5 http://localhost/ 2>/dev/null; then
    up=yes; break
  fi
  sleep 1
done
if [ "$up" != yes ]; then
  echo "polylang lane: WordPress did not answer within 120 tries" >&2
  $PODMAN logs --tail 30 "$name-db" >&2 || true
  $PODMAN logs --tail 30 "$name-wp" >&2 || true
  exit 1
fi

# WP-CLI in its own container, as the web server's user, on the same files.
wp() {
  $PODMAN run --rm --init --network "$name" --volumes-from "$name-wp" --user 33:33 "${wp_env[@]}" \
    -v "$work:/lane:ro,z" "$CLI_IMAGE" wp "$@"
}

wp core install --url="http://$name-wp" --title="Polylang lane" --admin_user=admin \
  --admin_password="$(openssl rand -base64 24)" --admin_email=dev@example.invalid --skip-email
wp rewrite structure '/%postname%/'
# A type Polylang does not translate until somebody ticks it in its settings.
$PODMAN exec -i --user 33:33 "$name-wp" sh -c \
  'mkdir -p wp-content/mu-plugins && cat > wp-content/mu-plugins/lane.php' <<'PHP'
<?php
add_action('init', static function (): void {
    register_post_type('lane_note', ['public' => true, 'label' => 'Notes', 'supports' => ['title', 'editor']]);
});
PHP
wp plugin install /lane/polylang.zip --activate
wp plugin activate cadence-connector
# Through WP-CLI, which loads Polylang's admin class: that one alone creates each
# language's default category. The first language added is the default.
# shellcheck disable=SC2016 # PHP, not a shell expansion
wp eval '
foreach (["en_US", "it_IT", "de_DE"] as $locale) {
    $added = PLL()->model->languages->add(["locale" => $locale]);
    if (is_wp_error($added)) {
        WP_CLI::error($locale . ": " . $added->get_error_message());
    }
}
flush_rewrite_rules();'

status=0
wp eval 'require WP_PLUGIN_DIR . "/cadence-connector/tests/polylang/drive.php";' | tee "$work/out" || status=$?
# THE COUNT IS READ, not only the exit code: a driver WordPress ended early exits
# 0, and a run of no cases is not a pass.
if [ "$status" -ne 0 ] || ! tail -n 1 "$work/out" | grep -Eqx 'polylang lane: ([1-9][0-9]*)/\1'; then
  echo "polylang lane: FAILED" >&2
  exit 1
fi
