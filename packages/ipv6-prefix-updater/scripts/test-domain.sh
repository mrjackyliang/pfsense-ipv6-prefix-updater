#!/bin/sh

set -eu

workspace_directory=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

if command -v php >/dev/null 2>&1; then
	find "${workspace_directory}/port/files" "${workspace_directory}/tests" \
		-type f \( -name '*.php' -o -name '*.inc' -o -name 'ipv6-prefix-updater' \) \
		-exec php -l {} \;
	php "${workspace_directory}/tests/domain.php"
	php "${workspace_directory}/tests/runtime.php"
	php "${workspace_directory}/tests/pfsense-adapter.php"
	php "${workspace_directory}/tests/restore.php"
	php "${workspace_directory}/tests/translations.php"
	php "${workspace_directory}/tests/updates.php"
	php "${workspace_directory}/tests/webgui-localization.php"

	exit 0
fi

if command -v docker >/dev/null 2>&1; then
	if [ -n "${PHP_TEST_IMAGE:-}" ]; then
		php_test_image="${PHP_TEST_IMAGE}"
	else
		php_test_image='pfsense-ipv6-prefix-updater-php-test:8.3'

		if ! docker image inspect "${php_test_image}" >/dev/null 2>&1; then
			docker build --quiet --tag "${php_test_image}" - <<'EOF'
FROM php:8.3-cli-alpine
RUN apk add --no-cache openssh-keygen
EOF
		fi
	fi

	exec docker run --rm \
		--network none \
		--volume "${workspace_directory}:/workspace:ro" \
		--workdir /workspace \
		"${php_test_image}" \
		sh -c 'find ./port/files ./tests -type f \( -name "*.php" -o -name "*.inc" -o -name "ipv6-prefix-updater" \) -exec php -l {} \; && php ./tests/domain.php && php ./tests/runtime.php && php ./tests/pfsense-adapter.php && php ./tests/restore.php && php ./tests/translations.php && php ./tests/updates.php && php ./tests/webgui-localization.php'
fi

echo "PHP domain tests require either a local php executable or Docker." >&2

exit 1
