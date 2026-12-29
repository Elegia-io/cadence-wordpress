#!/usr/bin/env bash
# Run the test suite. There is no PHP on the host, so it runs in a container.
#
# The image is the WP-CLI one because it already carries the PHP extensions a
# WordPress plugin can assume, and PHPUnit is a phar rather than a composer
# dependency: this plugin has NO runtime dependencies and adding a vendor tree
# to acquire a test runner would be the largest thing in the repository.
set -euo pipefail
: "${PODMAN:=sudo -n podman}"
# Pinned by digest: this runs under sudo. `wordpress:cli-php8.3` as of 25/12/2026.
: "${PHP_IMAGE:=docker.io/library/wordpress@sha256:a4fff017eb08c03187e90fe52d4bff8d3a4d4a5103de05829a6e747c4ca3056e}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHPUNIT_PHAR="${HERE}/.phpunit.phar"

# PINNED AND VERIFIED: tests/phpunit-phar names one exact release and its
# SHA-256, the same file CI reads. A phar that does not match is refused, not
# run, whether it was just fetched or left over from an older checkout.
read -r PHPUNIT_VERSION PHPUNIT_SHA256 < "${HERE}/tests/phpunit-phar"
if [ ! -f "$PHPUNIT_PHAR" ]; then
  echo "run-tests: fetching PHPUnit ${PHPUNIT_VERSION} to $PHPUNIT_PHAR" >&2
  curl -sSfL -o "$PHPUNIT_PHAR" "https://phar.phpunit.de/phpunit-${PHPUNIT_VERSION}.phar"
fi
if ! echo "${PHPUNIT_SHA256}  ${PHPUNIT_PHAR}" | sha256sum -c --quiet -; then
  echo "run-tests: $PHPUNIT_PHAR is not PHPUnit ${PHPUNIT_VERSION} as pinned; delete it and re-run" >&2
  exit 1
fi

exec $PODMAN run --rm --init --entrypoint php \
  -v "${HERE}:/p:ro,z" -w /p "$PHP_IMAGE" \
  /p/.phpunit.phar --bootstrap tests/bootstrap.php --do-not-cache-result --colors=never \
  --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky "$@" tests
